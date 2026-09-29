<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Logger;

/**
 * Append-only audit trail. Never throws: an audit failure is logged but must
 * not break the business operation (which is already committed or rolled back
 * in its own transaction; audit writes inside a transaction join it).
 */
class AuditService
{
    private const SENSITIVE = ['password', 'password_hash', 'smtp_password', 'api_key', 'api_key_encrypted', 'token', 'validator_hash'];

    /**
     * @param array<string,mixed>|null $old
     * @param array<string,mixed>|null $new
     */
    public function log(string $action, ?string $entityType = null, int|string|null $entityId = null, ?string $description = null, ?array $old = null, ?array $new = null, ?int $userId = null): void
    {
        try {
            $user = null;
            try {
                $user = App::auth()->user();
            } catch (\Throwable) {
            }
            $request = App::request();
            if ($old !== null && $new !== null) {
                [$old, $new] = $this->diff($old, $new);
            }
            App::db()->insert('audit_logs', [
                'user_id' => $userId ?? ($user['id'] ?? null),
                'user_name' => $user['name'] ?? (PHP_SAPI === 'cli' ? 'system' : null),
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId === null ? null : (string) $entityId,
                'description' => $description === null ? null : mb_substr($description, 0, 500),
                'old_values' => $old === null ? null : json_encode($this->redact($old), JSON_UNESCAPED_UNICODE),
                'new_values' => $new === null ? null : json_encode($this->redact($new), JSON_UNESCAPED_UNICODE),
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
            ]);
        } catch (\Throwable $e) {
            Logger::exception($e, ['audit_action' => $action]);
        }
    }

    /**
     * Keeps only changed keys.
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private function diff(array $old, array $new): array
    {
        $o = [];
        $n = [];
        foreach ($new as $key => $value) {
            $before = $old[$key] ?? null;
            $changed = is_array($before) || is_array($value)
                ? json_encode($before) !== json_encode($value)
                : (string) json_encode($before) !== (string) json_encode($value) && (string) $before !== (string) $value;
            if ($changed) {
                $o[$key] = $before;
                $n[$key] = $value;
            }
        }
        return [$o, $n];
    }

    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, self::SENSITIVE, true)) {
                $data[$key] = '[redacted]';
            }
        }
        return $data;
    }
}
