<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Hardened native PHP session: private save path, strict mode, HttpOnly +
 * SameSite cookies, Secure on HTTPS, idle timeout and periodic ID rotation.
 */
final class Session
{
    private static bool $started = false;
    private static bool $testing = false;

    public static function start(Request $request): void
    {
        if (self::$started) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            self::$testing = true;
            self::$started = true;
            $_SESSION ??= [];
            return;
        }
        $savePath = storage_path('sessions');
        if (is_dir($savePath) && is_writable($savePath)) {
            session_save_path($savePath);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) (self::lifetimeMinutes() * 60));
        session_name((string) Env::get('SESSION_NAME', 'crew_hr_session'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $request->isSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        self::$started = true;

        $now = time();
        $last = (int) ($_SESSION['_last_activity'] ?? $now);
        if (isset($_SESSION['_user_id']) && ($now - $last) > self::lifetimeMinutes() * 60) {
            // Idle timeout: wipe authenticated state but keep a flash for the login page
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['_flash']['warning'] = 'Your session expired due to inactivity. Please sign in again.';
        }
        $_SESSION['_last_activity'] = $now;
        if (!isset($_SESSION['_created'])) {
            $_SESSION['_created'] = $now;
        } elseif ($now - (int) $_SESSION['_created'] > 900) {
            session_regenerate_id(true);
            $_SESSION['_created'] = $now;
        }
    }

    public static function lifetimeMinutes(): int
    {
        return max(5, (int) Env::get('SESSION_LIFETIME', 60));
    }

    public static function regenerate(): void
    {
        if (!self::$testing && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['_created'] = time();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (!self::$testing && session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_destroy();
            session_start();
            session_regenerate_id(true);
        }
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flash'][$type] = $message;
    }

    /** @return array<string,string> */
    public static function pullFlash(): array
    {
        $flash = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $flash;
    }

    /** @param array<string,mixed> $input */
    public static function flashInput(array $input, array $errors = []): void
    {
        foreach (['password', 'password_confirmation', 'current_password', '_token', 'smtp_password', 'api_key'] as $secret) {
            unset($input[$secret]);
        }
        $_SESSION['_old'] = $input;
        $_SESSION['_errors'] = $errors;
    }

    /** @return array{0:array<string,mixed>,1:array<string,string>} */
    public static function pullOldInput(): array
    {
        $old = $_SESSION['_old'] ?? [];
        $errors = $_SESSION['_errors'] ?? [];
        unset($_SESSION['_old'], $_SESSION['_errors']);
        return [$old, $errors];
    }
}
