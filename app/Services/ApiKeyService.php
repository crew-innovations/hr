<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * API keys for machine clients. Only a SHA-256 hash is stored; the plain key
 * is shown once at creation.
 */
class ApiKeyService
{
    public const SCOPES = [
        'attendance:write' => 'Push biometric punches & attendance records',
        'attendance:sync' => 'Trigger processing of biometric punches',
    ];

    /** @return array{id:int,key:string} */
    public function create(string $name, array $scopes, ?int $deviceId, ?int $userId): array
    {
        $scopes = array_values(array_intersect($scopes, array_keys(self::SCOPES)));
        if ($scopes === []) {
            $scopes = ['attendance:write'];
        }
        $key = 'chr_' . bin2hex(random_bytes(24));
        $id = App::db()->insert('api_keys', [
            'name' => $name,
            'key_prefix' => substr($key, 0, 8),
            'key_hash' => hash('sha256', $key),
            'scopes' => implode(',', $scopes),
            'device_id' => $deviceId,
            'created_by' => $userId,
        ]);
        App::audit()->log('api_key.created', 'api_key', $id, "API key \"$name\" created", null, ['scopes' => $scopes]);
        return ['id' => $id, 'key' => $key];
    }

    /** @return array<string,mixed>|null */
    public function verify(string $key, string $ip): ?array
    {
        $row = App::db()->fetch('SELECT * FROM api_keys WHERE key_hash = :h AND revoked_at IS NULL', ['h' => hash('sha256', $key)]);
        if ($row === null) {
            return null;
        }
        App::db()->update('api_keys', ['last_used_at' => date('Y-m-d H:i:s'), 'last_used_ip' => $ip], ['id' => $row['id']]);
        $row['scopes_list'] = explode(',', (string) $row['scopes']);
        return $row;
    }

    public function revoke(int $id): void
    {
        App::db()->update('api_keys', ['revoked_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        App::audit()->log('api_key.revoked', 'api_key', $id, 'API key revoked');
    }
}
