<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Config;
use App\Core\Env;
use App\Support\Crypto;

/**
 * Reads/writes the `settings` table with defaults from config/settings.php.
 * Precedence: database value > .env value (for mail settings) > default.
 */
class SettingsService
{
    /** @var array<string,array{value:?string,encrypted:bool}>|null */
    private ?array $cache = null;

    /** @return array<string,array<string,array<string,mixed>>> */
    public function definitions(): array
    {
        return Config::get('settings', []);
    }

    /** @return array<string,mixed>|null */
    public function definition(string $key): ?array
    {
        foreach ($this->definitions() as $group => $items) {
            if (isset($items[$key])) {
                return $items[$key] + ['group' => $group];
            }
        }
        return null;
    }

    private function load(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            try {
                foreach (App::db()->fetchAll('SELECT setting_key, setting_value, is_encrypted FROM settings') as $row) {
                    $this->cache[$row['setting_key']] = ['value' => $row['setting_value'], 'encrypted' => (bool) $row['is_encrypted']];
                }
            } catch (\Throwable) {
                // database not configured yet (installer) -> defaults only
            }
        }
        return $this->cache;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $stored = $this->load()[$key] ?? null;
        if ($stored !== null && $stored['value'] !== null) {
            if ($stored['encrypted']) {
                try {
                    return Crypto::decrypt($stored['value']);
                } catch (\Throwable) {
                    return $default;
                }
            }
            return $stored['value'];
        }
        $definition = $this->definition($key);
        if ($definition !== null) {
            if (!empty($definition['env'])) {
                $env = Env::get($definition['env']);
                if ($env !== null && $env !== '') {
                    return (string) $env;
                }
            }
            return $definition['default'] ?? $default;
        }
        return $default;
    }

    public function bool(string $key): bool
    {
        return in_array((string) $this->get($key, '0'), ['1', 'true', 'on', 'yes'], true);
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);
        return is_numeric($value) ? (int) $value : $default;
    }

    public function set(string $key, ?string $value, ?int $userId = null): void
    {
        $definition = $this->definition($key);
        $encrypted = !empty($definition['encrypted']);
        $stored = ($encrypted && $value !== null && $value !== '') ? Crypto::encrypt($value) : $value;
        App::db()->query(
            'INSERT INTO settings (setting_key, setting_value, setting_group, is_encrypted, updated_by)
             VALUES (:k, :v, :g, :e, :u)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = VALUES(setting_group),
                 is_encrypted = VALUES(is_encrypted), updated_by = VALUES(updated_by)',
            ['k' => $key, 'v' => $stored, 'g' => $definition['group'] ?? 'custom', 'e' => $encrypted ? 1 : 0, 'u' => $userId]
        );
        $this->cache = null;
    }

    /** Stored (not default) value exists? */
    public function isStored(string $key): bool
    {
        return isset($this->load()[$key]) && $this->load()[$key]['value'] !== null && $this->load()[$key]['value'] !== '';
    }

    public function flush(): void
    {
        $this->cache = null;
    }

    /** @return list<int> ISO weekday numbers (1 = Monday ... 7 = Sunday) */
    public function weekendDays(): array
    {
        $raw = (string) $this->get('weekend_days', '7');
        $days = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), fn ($d) => $d >= 1 && $d <= 7)));
        sort($days);
        return $days;
    }
}
