<?php

declare(strict_types=1);

namespace App\Services\Srm;

use App\Core\App;
use App\Support\Crypto;

/**
 * The ONLY place that talks to the Crew SRM HR API (https://crew.egbegroup.com/api/hr/v1).
 *
 *  - One request per call, 10-second timeout, HTTPS only.
 *  - Bearer key read (decrypted) from settings; the key and any password are NEVER logged.
 *  - Errors are mapped to SrmException with the SRM error code + HTTP status. 5xx / timeouts /
 *    network problems become a retryable "UNAVAILABLE" — the caller (queue / cron / sign-in)
 *    decides when to retry with backoff.
 *
 * The four public methods are overridable so tests can inject a mock SRM
 * (App::set(SrmClient::class, $fake)) without any real network calls.
 */
class SrmClient
{
    public const DEFAULT_BASE_URL = 'https://crew.egbegroup.com/api/hr/v1';
    private const TIMEOUT = 10;

    public function baseUrl(): string
    {
        $url = trim((string) App::settings()->get('srm_base_url', self::DEFAULT_BASE_URL));
        return rtrim($url !== '' ? $url : self::DEFAULT_BASE_URL, '/');
    }

    /** The decrypted API key (starts with srmhr_), or '' when none is configured. */
    public function apiKey(): string
    {
        $stored = (string) App::settings()->get('srm_api_key', '');
        if ($stored === '') {
            return '';
        }
        if (str_starts_with($stored, 'v1:')) {
            try {
                return Crypto::decrypt($stored) ?? '';
            } catch (\Throwable) {
                return '';
            }
        }
        return $stored; // legacy plaintext (should not happen; stored encrypted)
    }

    public function configured(): bool
    {
        return $this->apiKey() !== '';
    }

    /** @return list<array{email:string,name:string,role:string,active:bool,protected:bool}> */
    public function getEmployees(): array
    {
        $res = $this->request('GET', '/employees');
        $items = $res['items'] ?? [];
        return is_array($items) ? array_values($items) : [];
    }

    /**
     * Create or update one SRM login. Send `password` only when it is set/changed (never otherwise).
     * @param array{email:string,name?:string,password?:string,active?:bool} $fields
     * @return array{created:bool,email:string,role:string,active:bool,changed?:list<string>}
     */
    public function putEmployee(array $fields): array
    {
        if (trim((string) ($fields['email'] ?? '')) === '') {
            throw new SrmException('An email is required.', 'VALIDATION_FAILED', 400);
        }
        return $this->request('PUT', '/employees', $fields);
    }

    /** Tell the SRM the company office hours. @return array<string,mixed> */
    public function putOfficeHours(string $start, string $end): array
    {
        return $this->request('PUT', '/office-hours', ['start' => $start, 'end' => $end]);
    }

    /** @return list<array<string,mixed>> the Day rows */
    public function getAttendance(string $from, string $to, ?string $email = null): array
    {
        $q = ['from' => $from, 'to' => $to] + ($email !== null ? ['email' => $email] : []);
        $res = $this->request('GET', '/attendance?' . http_build_query($q));
        $items = $res['items'] ?? [];
        return is_array($items) ? array_values($items) : [];
    }

    /** @return array<string,mixed> the sign-out-check answer */
    public function signOutCheck(string $email): array
    {
        return $this->request('GET', '/sign-out-check?' . http_build_query(['email' => $email]));
    }

    // ------------------------------------------------------------------ transport
    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    protected function request(string $method, string $path, ?array $body = null): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            throw new SrmException('No SRM API key is configured.', 'BAD_HR_KEY', 401);
        }
        if (!function_exists('curl_init')) {
            throw SrmException::unavailable('PHP curl extension is required for the SRM integration.');
        }
        $ch = curl_init($this->baseUrl() . $path);
        $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json; charset=utf-8';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $status === 0) {
            // timeout / DNS / TLS / connection — retryable, and never leak the key via the message
            throw SrmException::unavailable('Could not reach the SRM' . ($error !== '' ? ' (' . $error . ')' : '') . '.');
        }
        $data = json_decode((string) $raw, true);
        $data = is_array($data) ? $data : [];

        if ($status >= 200 && $status < 300) {
            return $data;
        }
        $code = (string) ($data['code'] ?? '');
        $message = (string) ($data['message'] ?? 'SRM request failed (HTTP ' . $status . ').');
        if ($status >= 500) {
            throw SrmException::unavailable('SRM is unavailable (HTTP ' . $status . ').');
        }
        // 4xx are definite answers; only RATE_LIMITED is worth retrying later
        throw new SrmException($message, $code !== '' ? $code : 'HTTP_' . $status, $status, $status === 429);
    }
}
