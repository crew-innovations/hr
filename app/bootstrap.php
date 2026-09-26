<?php

declare(strict_types=1);

/*
 * Application bootstrap shared by the web front controller, CLI scripts and cron.
 */

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\View;

define('BASE_PATH', dirname(__DIR__));

$autoload = BASE_PATH . '/vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(500);
    exit('Dependencies are missing. Upload the "vendor" folder or run "composer install --no-dev".');
}
require $autoload;

Env::load(BASE_PATH . '/.env');
Config::init(BASE_PATH . '/config');
View::init(BASE_PATH . '/views');

date_default_timezone_set((string) Config::get('app.timezone', 'Asia/Karachi'));
mb_internal_encoding('UTF-8');

// Errors: never displayed in production, always logged.
error_reporting(E_ALL);
ini_set('display_errors', App::debug() ? '1' : '0');
ini_set('log_errors', '1');
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        Logger::error('Fatal: ' . $error['message'], ['file' => $error['file'] . ':' . $error['line']]);
    }
});

App::bind('db', static fn () => Database::connect(Config::get('database')));

// Runtime directories (outside the web root)
foreach (['logs', 'sessions', 'cache', 'payslips', 'backups', 'uploads/photos', 'uploads/company', 'uploads/imports'] as $dir) {
    $path = storage_path($dir);
    if (!is_dir($path)) {
        @mkdir($path, 0750, true);
    }
}
