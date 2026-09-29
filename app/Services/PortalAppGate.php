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
        return App::get(SettingsService::class)->bool('require_push');
    }

    /** The page reports app_mode=1 only when it runs as the installed app (standalone display). */
    public static function allows(mixed $appMode): bool
    {
        return !self::required() || (string) $appMode === '1';
    }
}
