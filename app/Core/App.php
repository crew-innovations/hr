<?php

declare(strict_types=1);

namespace App\Core;

use App\Services\AuditService;
use App\Services\SettingsService;

/**
 * Minimal service registry. Services are created lazily and can be swapped
 * in tests with App::set().
 */
final class App
{
    /** @var array<string,object> */
    private static array $instances = [];
    /** @var array<string,callable():object> */
    private static array $factories = [];
    private static ?Request $request = null;

    public static function bind(string $name, callable $factory): void
    {
        self::$factories[$name] = $factory;
        unset(self::$instances[$name]);
    }

    public static function set(string $name, object $instance): void
    {
        self::$instances[$name] = $instance;
    }

    public static function get(string $name): object
    {
        if (!isset(self::$instances[$name])) {
            if (!isset(self::$factories[$name])) {
                if (class_exists($name)) {
                    self::$instances[$name] = new $name();
                    return self::$instances[$name];
                }
                throw new \RuntimeException("Service [$name] is not registered.");
            }
            self::$instances[$name] = (self::$factories[$name])();
        }
        return self::$instances[$name];
    }

    public static function has(string $name): bool
    {
        return isset(self::$instances[$name]) || isset(self::$factories[$name]);
    }

    public static function reset(): void
    {
        self::$instances = [];
    }

    public static function db(): Database
    {
        /** @var Database */
        return self::get('db');
    }

    public static function settings(): SettingsService
    {
        /** @var SettingsService */
        return self::get(SettingsService::class);
    }

    public static function auth(): Auth
    {
        /** @var Auth */
        return self::get(Auth::class);
    }

    public static function audit(): AuditService
    {
        /** @var AuditService */
        return self::get(AuditService::class);
    }

    public static function setRequest(Request $request): void
    {
        self::$request = $request;
    }

    public static function request(): ?Request
    {
        return self::$request;
    }

    public static function isInstalled(): bool
    {
        return is_file(storage_path('installed.lock'));
    }

    public static function debug(): bool
    {
        return (bool) Config::get('app.debug', false) && Config::get('app.env') !== 'production';
    }
}
