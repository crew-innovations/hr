<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Minimal S3-compatible storage (AWS S3, Cloudflare R2, Backblaze B2, Wasabi, …)
 * using AWS Signature Version 4. No SDK required.
 *
 * It is used to keep remote-tracker screenshots OFF this server: the desktop
 * app uploads each screenshot straight to the bucket with a short-lived
 * presigned PUT URL, and HR views them through a presigned GET URL. The only
 * time bytes pass through this server is an on-demand ZIP export.
 *
 * Path-style URLs ({endpoint}/{bucket}/{key}) are used for broad compatibility.
 */
final class S3Storage
{
    private function settings(): SettingsService
    {
        return App::get(SettingsService::class);
    }

    public function enabled(): bool
    {
        $s = $this->settings();
        return $s->get('remote_storage_driver') === 's3'
            && (string) $s->get('s3_endpoint') !== ''
            && (string) $s->get('s3_bucket') !== ''
            && (string) $s->get('s3_access_key') !== ''
            && (string) $s->get('s3_secret_key') !== '';
    }

    /** @return array{endpoint:string,region:string,bucket:string,key:string,secret:string} */
    private function config(): array
    {
        $s = $this->settings();
        return [
            'endpoint' => rtrim((string) $s->get('s3_endpoint'), '/'),
            'region' => (string) ($s->get('s3_region') ?: 'auto'),
            'bucket' => trim((string) $s->get('s3_bucket'), '/'),
            'key' => (string) $s->get('s3_access_key'),
            'secret' => (string) $s->get('s3_secret_key'),
        ];
    }

    /** A short-lived URL the desktop app PUTs the screenshot bytes to. */
    public function presignPut(string $objectKey, int $expires = 900): string
    {
        return $this->presign('PUT', $objectKey, $expires);
    }

    /** A short-lived URL to view/download one object. */
    public function presignGet(string $objectKey, int $expires = 900): string
    {
        return $this->presign('GET', $objectKey, $expires);
    }

    private function presign(string $method, string $objectKey, int $expires): string
    {
        $c = $this->config();
        $host = parse_url($c['endpoint'], PHP_URL_HOST) ?: $c['endpoint'];
        $scheme = parse_url($c['endpoint'], PHP_URL_SCHEME) ?: 'https';
        $basePath = (string) (parse_url($c['endpoint'], PHP_URL_PATH) ?? '');
        $path = rtrim($basePath, '/') . '/' . $c['bucket'] . '/' . ltrim($objectKey, '/');
        return self::buildPresignedUrl($method, $scheme, $host, $path, $c['key'], $c['secret'], $c['region'], $expires, gmdate('Ymd\THis\Z'));
    }

    /**
     * Builds an AWS SigV4 presigned URL (query-parameter auth, UNSIGNED-PAYLOAD,
     * host the only signed header). Pure function — the $amzDate argument makes it
     * testable against AWS's published example vectors.
     */
    public static function buildPresignedUrl(string $method, string $scheme, string $host, string $path, string $accessKey, string $secretKey, string $region, int $expires, string $amzDate): string
    {
        $dateStamp = substr($amzDate, 0, 8);
        $scope = "$dateStamp/$region/s3/aws4_request";
        $canonicalUri = self::encodePath($path);

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $accessKey . '/' . $scope,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expires,
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($query);
        $canonicalQuery = implode('&', array_map(
            static fn ($k, $v) => rawurlencode($k) . '=' . rawurlencode($v),
            array_keys($query),
            array_values($query)
        ));

        $canonicalHeaders = 'host:' . $host . "\n";
        $canonicalRequest = implode("\n", [$method, $canonicalUri, $canonicalQuery, $canonicalHeaders, 'host', 'UNSIGNED-PAYLOAD']);
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $signingKey = self::signingKey($secretKey, $dateStamp, $region, 's3');
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        return $scheme . '://' . $host . $canonicalUri . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private static function signingKey(string $secret, string $dateStamp, string $region, string $service): string
    {
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }

    /** Fetches one object's bytes (used only for the on-demand ZIP export), or null. */
    public function fetch(string $objectKey): ?string
    {
        $url = $this->presignGet($objectKey, 120);
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 20, 'ignore_errors' => true]]);
        $data = @file_get_contents($url, false, $ctx);
        return is_string($data) && $data !== '' && $this->lastStatus($http_response_header ?? []) < 300 ? $data : null;
    }

    /** Best-effort delete of one object. Returns true on success (or when already gone). */
    public function delete(string $objectKey): bool
    {
        $url = $this->presign('DELETE', $objectKey, 120);
        $ctx = stream_context_create(['http' => ['method' => 'DELETE', 'timeout' => 15, 'ignore_errors' => true]]);
        @file_get_contents($url, false, $ctx);
        $status = $this->lastStatus($http_response_header ?? []);
        return $status < 300 || $status === 404;
    }

    /** @param list<string> $headers */
    private function lastStatus(array $headers): int
    {
        foreach (array_reverse($headers) as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                return (int) $m[1];
            }
        }
        return 0;
    }
}
