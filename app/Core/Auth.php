<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Session authentication, "remember me" tokens (selector/validator pattern),
 * brute-force protection and permission checks.
 */
class Auth
{
    public const REMEMBER_COOKIE = 'crew_hr_remember';

    /** @var array<string,mixed>|null */
    private ?array $user = null;
    private bool $resolved = false;
    /** @var array<string,true> */
    private array $permissions = [];

    /** @return array<string,mixed>|null */
    public function user(): ?array
    {
        if (!$this->resolved) {
            $this->resolved = true;
            $id = Session::get('_user_id');
            if ($id) {
                $this->setUser($this->loadUser((int) $id));
                if ($this->user === null) {
                    Session::forget('_user_id');
                }
            } elseif (($request = App::request()) && ($cookie = $request->cookie(self::REMEMBER_COOKIE))) {
                $this->loginFromRememberCookie($cookie);
            }
        }
        return $this->user;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function id(): ?int
    {
        return isset($this->user()['id']) ? (int) $this->user()['id'] : null;
    }

    public function employeeId(): ?int
    {
        $user = $this->user();
        return isset($user['employee_id']) ? (int) $user['employee_id'] : null;
    }

    public function isSuperAdmin(): bool
    {
        return ($this->user()['role_slug'] ?? null) === 'super_admin';
    }

    public function can(string $permission): bool
    {
        if ($this->user() === null) {
            return false;
        }
        return $this->isSuperAdmin() || isset($this->permissions[$permission]);
    }

    /** @return array<string,mixed>|null */
    private function loadUser(int $id): ?array
    {
        $user = App::db()->fetch(
            'SELECT u.id, u.name, u.email, u.role_id, u.employee_id, u.status, u.last_login_at, u.must_change_password, r.slug AS role_slug, r.name AS role_name
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.id = :id AND u.deleted_at IS NULL AND u.status = \'active\'',
            ['id' => $id]
        );
        return $user;
    }

    /** @param array<string,mixed>|null $user */
    private function setUser(?array $user): void
    {
        $this->user = $user;
        $this->permissions = [];
        if ($user !== null) {
            $slugs = App::db()->fetchColumn(
                'SELECT p.slug FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = :r',
                ['r' => $user['role_id']]
            );
            $this->permissions = array_fill_keys($slugs, true);
        }
    }

    /**
     * @return array{ok:bool,message?:string}
     */
    public function attempt(string $email, string $password, bool $remember, Request $request): array
    {
        $email = strtolower(trim($email));
        $ip = $request->ip();
        $maxAttempts = (int) Config::get('app.login_max_attempts', 5);
        $lockMinutes = (int) Config::get('app.login_lockout_minutes', 15);
        $since = date('Y-m-d H:i:s', time() - $lockMinutes * 60);

        $failuresForEmail = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM login_attempts WHERE email = :e AND success = 0 AND attempted_at >= :s',
            ['e' => $email, 's' => $since]
        );
        $failuresForIp = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_address = :ip AND success = 0 AND attempted_at >= :s',
            ['ip' => $ip, 's' => $since]
        );
        if ($failuresForEmail >= $maxAttempts || $failuresForIp >= $maxAttempts * 4) {
            return ['ok' => false, 'message' => "Too many failed sign-in attempts. Please try again in $lockMinutes minutes."];
        }

        $row = App::db()->fetch(
            'SELECT id, password_hash, status FROM users WHERE email = :e AND deleted_at IS NULL',
            ['e' => $email]
        );
        // Always run password_verify to keep timing similar for unknown emails
        $hash = $row['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        $valid = password_verify($password, $hash) && $row !== null;

        App::db()->insert('login_attempts', ['email' => $email, 'ip_address' => $ip, 'success' => $valid && $row['status'] === 'active' ? 1 : 0]);

        if (!$valid) {
            App::audit()->log('auth.login_failed', 'user', $row['id'] ?? null, "Failed sign-in for $email");
            return ['ok' => false, 'message' => 'These credentials do not match our records.'];
        }
        if ($row['status'] !== 'active') {
            return ['ok' => false, 'message' => 'This account has been disabled. Please contact the administrator.'];
        }
        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            App::db()->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], ['id' => $row['id']]);
        }
        $this->login((int) $row['id'], $request);
        if ($remember) {
            $this->issueRememberToken((int) $row['id'], $request);
        }
        // One login for HR + SRM: send this password to the SRM once if it has not had it since the
        // last change. Best-effort — it must never block or fail the sign-in.
        try {
            App::get(\App\Services\Srm\SrmService::class)->syncPasswordOnSignIn((int) $row['id'], $password);
        } catch (\Throwable $e) {
            \App\Core\Logger::warning('SRM sync-on-sign-in failed', ['error' => $e->getMessage()]);
        }
        return ['ok' => true];
    }

    public function login(int $userId, ?Request $request = null): void
    {
        Session::regenerate();
        Csrf::rotate();
        Session::put('_user_id', $userId);
        $this->resolved = true;
        $this->setUser($this->loadUser($userId));
        App::db()->update('users', [
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => $request?->ip(),
        ], ['id' => $userId]);
        App::audit()->log('auth.login', 'user', $userId, 'Signed in');
    }

    public function logout(): void
    {
        $userId = $this->id();
        if ($userId !== null) {
            App::audit()->log('auth.logout', 'user', $userId, 'Signed out');
            $cookie = App::request()?->cookie(self::REMEMBER_COOKIE);
            if ($cookie && str_contains($cookie, ':')) {
                App::db()->query('DELETE FROM remember_tokens WHERE selector = :s', ['s' => explode(':', $cookie, 2)[0]]);
            }
        }
        $this->forgetRememberCookie();
        Session::destroy();
        $this->user = null;
        $this->permissions = [];
    }

    private function issueRememberToken(int $userId, Request $request): void
    {
        $selector = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        $days = (int) Config::get('app.remember_days', 14);
        App::db()->insert('remember_tokens', [
            'user_id' => $userId,
            'selector' => $selector,
            'validator_hash' => hash('sha256', $validator),
            'expires_at' => date('Y-m-d H:i:s', time() + $days * 86400),
        ]);
        if (PHP_SAPI !== 'cli') {
            setcookie(self::REMEMBER_COOKIE, $selector . ':' . $validator, [
                'expires' => time() + $days * 86400,
                'path' => '/',
                'secure' => $request->isSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    private function loginFromRememberCookie(string $cookie): void
    {
        if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cookie, $m)) {
            $this->forgetRememberCookie();
            return;
        }
        $token = App::db()->fetch('SELECT * FROM remember_tokens WHERE selector = :s AND expires_at > NOW()', ['s' => $m[1]]);
        if ($token === null || !hash_equals($token['validator_hash'], hash('sha256', $m[2]))) {
            if ($token !== null) {
                // validator mismatch -> possible theft: revoke all tokens of the user
                App::db()->query('DELETE FROM remember_tokens WHERE user_id = :u', ['u' => $token['user_id']]);
            }
            $this->forgetRememberCookie();
            return;
        }
        // rotate the token on every use
        App::db()->delete('remember_tokens', ['id' => $token['id']]);
        $user = $this->loadUser((int) $token['user_id']);
        if ($user === null) {
            $this->forgetRememberCookie();
            return;
        }
        $this->login((int) $token['user_id'], App::request());
        $this->issueRememberToken((int) $token['user_id'], App::request());
    }

    private function forgetRememberCookie(): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie(self::REMEMBER_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        }
    }

    /** Test helper / CLI: act as a given user without a session round-trip. */
    public function actingAs(int $userId): void
    {
        $this->resolved = true;
        $this->setUser($this->loadUser($userId));
    }
}
