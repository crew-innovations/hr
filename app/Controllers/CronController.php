<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Scheduler;

/**
 * URL trigger for hosts that can only schedule HTTP requests:
 *   https://hr.crewinnovations.tech/cron/run?token=<CRON_TOKEN>
 */
final class CronController extends Controller
{
    public function run(Request $request): Response
    {
        $token = (string) Config::get('app.cron_token', '');
        if ($token === '' || strlen($token) < 24 || !hash_equals($token, (string) $request->query('token', ''))) {
            throw new HttpException(404);
        }
        return $this->json(['ok' => true, 'tasks' => (new Scheduler())->runDue()]);
    }
}
