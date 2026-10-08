<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use RuntimeException;

/**
 * Stores remote-tracker screenshots in the user's own Google Drive (personal
 * Gmail, 15 GB free) using OAuth 2.0 and the Drive API, scope `drive.file`
 * (the app can only ever touch files it creates).
 *
 * Like the S3 driver, screenshots do NOT pass through this server: the server
 * opens a *resumable upload session* (a tiny authenticated call, no image
 * bytes) and hands the Crew Tracker app only the session URL; the app PUTs the
 * JPEG straight to Google. HR views screenshots proxied through this server
 * (only when someone looks), so files stay private. Old files are deleted by
 * the purge job after the keep time.
 */
final class GoogleDriveStorage
{
    private const SCOPE = 'https://www.googleapis.com/auth/drive.file';
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const UPLOAD_INIT = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id';
    private const FILES = 'https://www.googleapis.com/drive/v3/files';

    private function settings(): SettingsService
    {
        return App::get(SettingsService::class);
    }

    public function clientId(): string
    {
        return trim((string) $this->settings()->get('gdrive_client_id'));
    }

    private function clientSecret(): string
    {
        return (string) $this->settings()->get('gdrive_client_secret');
    }

    /** OAuth connected (a refresh token is stored)? */
    public function connected(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '' && (string) $this->settings()->get('gdrive_refresh_token') !== '';
    }

    public function configured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    public function enabled(): bool
    {
        return $this->settings()->get('remote_storage_driver') === 'gdrive' && $this->connected();
    }

    /** Where Google sends the user back after they approve. Must be whitelisted in the OAuth client. */
    public function redirectUri(): string
    {
        return rtrim((string) \App\Core\Config::get('app.url'), '/') . '/settings/gdrive/callback';
    }

    public function authUrl(): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
        ]);
    }

    /** Exchanges the one-time code for a refresh token and stores it (encrypted). */
    public function connect(string $code): void
    {
        $data = $this->tokenRequest([
            'code' => $code,
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
        if (empty($data['refresh_token'])) {
            throw new RuntimeException('Google did not return a refresh token. Remove the app at myaccount.google.com/permissions, then connect again.');
        }
        $s = $this->settings();
        $s->set('gdrive_refresh_token', (string) $data['refresh_token']);
        $s->set('gdrive_folder_id', '');
        $this->storeAccessToken($data);
    }

    public function disconnect(): void
    {
        foreach (['gdrive_refresh_token', 'gdrive_token', 'gdrive_token_expires', 'gdrive_folder_id'] as $k) {
            $this->settings()->set($k, '');
        }
    }

    private function storeAccessToken(array $data): void
    {
        if (!empty($data['access_token'])) {
            $this->settings()->set('gdrive_token', (string) $data['access_token']);
            $this->settings()->set('gdrive_token_expires', (string) (time() + (int) ($data['expires_in'] ?? 3000) - 60));
        }
    }

    private function accessToken(): string
    {
        $s = $this->settings();
        $token = (string) $s->get('gdrive_token');
        if ($token !== '' && time() < (int) $s->get('gdrive_token_expires', '0')) {
            return $token;
        }
        $data = $this->tokenRequest([
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'refresh_token' => (string) $s->get('gdrive_refresh_token'),
            'grant_type' => 'refresh_token',
        ]);
        if (empty($data['access_token'])) {
            throw new RuntimeException('Could not refresh Google Drive access. Reconnect Google Drive in Settings → Remote work.');
        }
        $this->storeAccessToken($data);
        return (string) $data['access_token'];
    }

    /** The folder all screenshots go in; created once and remembered. */
    private function folderId(): string
    {
        $s = $this->settings();
        $id = (string) $s->get('gdrive_folder_id');
        if ($id !== '') {
            return $id;
        }
        $res = $this->api('POST', self::FILES . '?fields=id', ['name' => 'Crew Screenshots', 'mimeType' => 'application/vnd.google-apps.folder']);
        $id = (string) (json_decode($res, true)['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Could not create the Google Drive folder.');
        }
        $s->set('gdrive_folder_id', $id);
        return $id;
    }

    /**
     * Opens a resumable upload session and returns the URL the app PUTs the bytes to.
     * No image data passes through this server.
     */
    public function initResumableUpload(string $filename): string
    {
        $token = $this->accessToken();
        $meta = (string) json_encode(['name' => $filename, 'parents' => [$this->folderId()], 'mimeType' => 'image/jpeg']);
        $ch = curl_init(self::UPLOAD_INIT);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $meta,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json; charset=UTF-8', 'X-Upload-Content-Type: image/jpeg'],
            CURLOPT_HEADER => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $resp = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false || $status >= 400) {
            throw new RuntimeException('Google Drive upload could not start' . ($err ? ": $err" : " (HTTP $status)") . '.');
        }
        $headers = substr((string) $resp, 0, $headerSize);
        if (preg_match('/^location:\s*(\S+)/im', $headers, $m)) {
            return trim($m[1]);
        }
        throw new RuntimeException('Google Drive did not return an upload URL.');
    }

    /** Fetches one screenshot's bytes (dashboard view / ZIP), or null. */
    public function fetch(string $fileId): ?string
    {
        try {
            $token = $this->accessToken();
        } catch (\Throwable) {
            return null;
        }
        $ch = curl_init(self::FILES . '/' . rawurlencode($fileId) . '?alt=media');
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $body !== false && $status < 300 ? (string) $body : null;
    }

    /** Best-effort delete of one screenshot. */
    public function delete(string $fileId): bool
    {
        try {
            $token = $this->accessToken();
        } catch (\Throwable) {
            return false;
        }
        $ch = curl_init(self::FILES . '/' . rawurlencode($fileId));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $status < 300 || $status === 404;
    }

    /** A small authenticated JSON API call (folder create, etc.). */
    private function api(string $method, string $url, array $body): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => (string) json_encode($body),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->accessToken(), 'Content-Type: application/json; charset=UTF-8'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false || $status >= 400) {
            throw new RuntimeException('Google Drive request failed' . ($err ? ": $err" : " (HTTP $status)") . '.');
        }
        return (string) $res;
    }

    /** @return array<string,mixed> */
    private function tokenRequest(array $params): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP curl extension is required for Google Drive.');
        }
        $ch = curl_init(self::TOKEN_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new RuntimeException('Could not reach Google' . ($err ? ": $err" : '') . '.');
        }
        $data = json_decode((string) $res, true);
        if (!is_array($data) || $status >= 400) {
            throw new RuntimeException('Google rejected the request: ' . mb_substr((string) ($data['error_description'] ?? $data['error'] ?? $res), 0, 160));
        }
        return $data;
    }
}
