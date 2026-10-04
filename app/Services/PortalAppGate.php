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
        if (!App::get(SettingsService::class)->bool('require_installed_app')) {
            return false;
        }
        // remote workers use Crew on their computer (time tracker in the browser)
        $employeeId = App::auth()->employeeId();
        if ($employeeId && App::db()->fetchValue('SELECT attendance_provider FROM employees WHERE id = :id', ['id' => $employeeId]) === 'remote') {
            return false;
        }
        return !($employeeId && App::get(LeaveRequestService::class)->remoteDay($employeeId, date('Y-m-d')) !== null);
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
