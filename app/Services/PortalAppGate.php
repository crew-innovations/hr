<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Employees must use the installed Crew app (PWA), not a normal browser tab.
 * HR / admin accounts (anyone who can open the admin panel) are never affected.
 */
final class PortalAppGate
{
    /** Whether the signed-in user must use the installed app. */
    public static function required(): bool
    {
        if (App::auth()->user() === null || App::auth()->can('dashboard.view')) {
            return false;
        }
        return App::get(SettingsService::class)->bool('require_installed_app');
    }

    /** Whether the signed-in employee must allow push notifications before using the app. */
    public static function pushRequired(): bool
    {
        if (App::auth()->user() === null || App::auth()->can('dashboard.view')) {
            return false;
        }
        if (!App::get(SettingsService::class)->bool('require_push')) {
            return false;
        }
        // not while the employee is still completing their profile (onboarding)
        if (App::get(SettingsService::class)->bool('push_after_onboarding')) {
            $employeeId = App::auth()->employeeId();
            $employee = $employeeId ? App::db()->fetch('SELECT profile_status, joining_date FROM employees WHERE id = :id', ['id' => $employeeId]) : null;
            if ($employee && OnboardingService::stage($employee) !== 'active') {
                return false;
            }
        }
        return true;
    }

    /** The page reports app_mode=1 only when it runs as the installed app (standalone display). */
    public static function allows(mixed $appMode): bool
    {
        return !self::required() || (string) $appMode === '1';
    }
}
