<?php

declare(strict_types=1);

/*
 * Cron entry point. Hostinger hPanel > Advanced > Cron Jobs, every 5 minutes:
 *   /usr/bin/php /home/<user>/domains/hr.crewinnovations.tech/public_html/bin/cron.php
 * (adjust the path to where the application is uploaded)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Services\Scheduler;

if (!App::isInstalled()) {
    exit(0);
}
foreach ((new Scheduler())->runDue() as $task => $result) {
    echo date('Y-m-d H:i:s') . ' ' . str_pad($task, 18) . $result . PHP_EOL;
}
