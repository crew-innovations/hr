<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Csrf;
use App\Core\Env;
use App\Core\View;
use App\Support\Days;
use App\Support\Money;

if (!function_exists('base_path')) {
    function base_path(string $path = ''): string
    {
        $base = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 2);
        return $path === '' ? $base : $base . '/' . ltrim($path, '/');
    }

    function storage_path(string $path = ''): string
    {
        $storage = (string) Env::get('STORAGE_PATH', '') ?: base_path('storage');
        return $path === '' ? $storage : rtrim($storage, '/') . '/' . ltrim($path, '/');
    }

    /** HTML-escape for output. */
    function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function url(string $path = '', array $query = []): string
    {
        $base = rtrim((string) View::shared('baseUrl', ''), '/');
        $url = $base . '/' . ltrim($path, '/');
        if ($query) {
            $query = array_filter($query, fn ($v) => $v !== null && $v !== '');
            if ($query) {
                $url .= '?' . http_build_query($query);
            }
        }
        return $url;
    }

    function asset(string $path): string
    {
        $file = base_path('public/assets/' . ltrim($path, '/'));
        $version = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '1';
        return url('assets/' . ltrim($path, '/')) . '?v=' . $version;
    }

    function csrf_field(): string
    {
        return Csrf::field();
    }

    function csrf_token(): string
    {
        return Csrf::token();
    }

    function old(string $key, mixed $default = ''): mixed
    {
        $old = View::shared('old', []);
        return array_key_exists($key, $old) ? $old[$key] : $default;
    }

    function error_for(string $key): string
    {
        $errors = View::shared('errors', []);
        return isset($errors[$key]) ? '<div class="field-error">' . e($errors[$key]) . '</div>' : '';
    }

    function has_error(string $key): string
    {
        $errors = View::shared('errors', []);
        return isset($errors[$key]) ? ' is-invalid' : '';
    }

    function setting(string $key, mixed $default = null): mixed
    {
        return App::settings()->get($key, $default);
    }

    function currency_symbol(): string
    {
        try {
            return (string) setting('currency_symbol', 'Rs.');
        } catch (Throwable) {
            return 'Rs.';
        }
    }

    /** Formats a DECIMAL string/int minor for display. */
    function money(string|int|float|null $amount, bool $symbol = true): string
    {
        return Money::format(Money::toMinor($amount), $symbol ? currency_symbol() : '');
    }

    function days(string|int|float|null $value): string
    {
        return Days::format($value);
    }

    function can(string $permission): bool
    {
        return App::auth()->can($permission);
    }

    function auth_user(): ?array
    {
        return App::auth()->user();
    }

    function format_date(?string $date, string $format = 'd M Y'): string
    {
        if ($date === null || $date === '' || str_starts_with($date, '0000')) {
            return '—';
        }
        try {
            return (new DateTimeImmutable($date))->format($format);
        } catch (Throwable) {
            return e($date);
        }
    }

    function format_datetime(?string $date): string
    {
        return format_date($date, 'd M Y, h:i A');
    }

    function period_label(?string $period): string
    {
        if ($period === null || !preg_match('/^\d{4}-\d{2}$/', $period)) {
            return '—';
        }
        return (new DateTimeImmutable($period . '-01'))->format('F Y');
    }

    function selected(mixed $a, mixed $b): string
    {
        return (string) $a === (string) $b ? ' selected' : '';
    }

    function checked(mixed $value): string
    {
        return $value ? ' checked' : '';
    }

    function icon(string $name, string $class = 'icon'): string
    {
        return '<svg class="' . e($class) . '" aria-hidden="true"><use href="#i-' . e($name) . '"></use></svg>';
    }

    function status_badge(string $status, ?string $label = null): string
    {
        $tones = [
            'active' => 'green', 'inactive' => 'gray', 'resigned' => 'amber', 'terminated' => 'red',
            'draft' => 'gray', 'calculated' => 'blue', 'reviewed' => 'teal', 'approved' => 'purple',
            'finalized' => 'green', 'paid' => 'green', 'emailed' => 'green',
            'pending' => 'amber', 'sending' => 'blue', 'sent' => 'green', 'failed' => 'red',
            'settled' => 'green', 'cancelled' => 'gray', 'disabled' => 'gray', 'queued' => 'amber',
            'processing' => 'blue', 'completed' => 'green',
        ];
        $tone = $tones[$status] ?? 'gray';
        return '<span class="badge badge-' . $tone . '">' . e($label ?? ucwords(str_replace('_', ' ', $status))) . '</span>';
    }

    function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        return $letters ?: '?';
    }

    function human_label(string $value): string
    {
        return ['intern' => 'Paid Intern', 'intern_unpaid' => 'Unpaid Intern'][$value] ?? ucwords(str_replace('_', ' ', $value));
    }
}

if (!function_exists('is_unpaid_intern')) {
    /** Unpaid interns have no salary slips; the portal shows "My Internship" instead. */
    function is_unpaid_intern(?int $employeeId): bool
    {
        static $cache = [];
        if (!$employeeId) {
            return false;
        }
        return $cache[$employeeId] ??= \App\Core\App::db()->fetchValue('SELECT employment_type FROM employees WHERE id = :id', ['id' => $employeeId]) === 'intern_unpaid';
    }
}
