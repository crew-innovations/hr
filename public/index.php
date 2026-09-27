<?php

declare(strict_types=1);

/*
 * Front controller. The web server document root should point to /public.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Kernel;
use App\Core\Request;
use App\Core\Router;
use App\Core\View;
use App\Services\AutoUpdater;
use App\Services\Scheduler;

$request = Request::capture();

// Base URL for links. Supports sub-directory installs, and the fallback layout where
// the project root is the document root and .htaccess rewrites into /public invisibly.
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
$requestPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$baseUrl = ($scriptDir !== '' && $scriptDir !== '/' && str_starts_with($requestPath, $scriptDir)) ? $scriptDir : '';
if ($baseUrl === '' && str_ends_with($scriptDir, '/public')) {
    $parent = substr($scriptDir, 0, -7);
    $baseUrl = ($parent !== '' && str_starts_with($requestPath, $parent)) ? $parent : '';
}
View::share('baseUrl', $baseUrl);

// Apply database changes shipped with a newly uploaded version (no SSH needed)
if (App::isInstalled()) {
    AutoUpdater::runIfNeeded();
}

// Company timezone from settings (falls back to APP_TIMEZONE)
if (App::isInstalled()) {
    try {
        $tz = (string) App::settings()->get('timezone', Config::get('app.timezone'));
        if ($tz !== date_default_timezone_get() && in_array($tz, timezone_identifiers_list(), true)) {
            date_default_timezone_set($tz);
            App::db()->pdo()->exec("SET time_zone = '" . (new DateTimeImmutable())->format('P') . "'");
        }
    } catch (Throwable) {
        // database unavailable: the kernel renders a friendly error
    }
}

$router = new Router();
require BASE_PATH . '/routes/web.php';
require BASE_PATH . '/routes/api.php';

$response = (new Kernel($router))->handle($request);
$response->send();

// Poor man's cron: after the response is flushed, run light scheduled tasks.
if (Config::get('app.web_scheduler') && App::isInstalled() && PHP_SAPI !== 'cli-server') {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    try {
        (new Scheduler())->runDue(webOnly: true);
    } catch (Throwable $e) {
        \App\Core\Logger::exception($e);
    }
}
