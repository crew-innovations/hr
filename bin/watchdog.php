<?php

declare(strict_types=1);

/*
 * Self-healing watchdog. Runs from Hostinger cron every 5 minutes:
 *   /usr/bin/php /home/<user>/domains/hr.crewinnovations.tech/public_html/bin/watchdog.php
 *
 * Each run it checks the database, storage, disk space, the public site (through the CDN) and
 * whether every Crew Tracker dropped off at the same moment (employees cannot reach the server).
 * When something is wrong it first tries to repair it on its own:
 *   - reconnects to MySQL (with retries),
 *   - stops PHP web processes that have hung for more than 5 minutes,
 *   - clears scheduler locks left behind by a crashed run,
 *   - deletes expired session files (they use up the inode limit),
 *   - runs the scheduler.
 * Only if the problem is still there does it email the admins. It emails again once an hour while
 * the problem lasts, and once more when everything is back to normal.
 *
 * Options: --heal  always run the repair steps (used by the GitHub watchdog over SSH)
 *          --quiet print nothing unless something is wrong
 *          --test-email  send a test email and exit
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$started = microtime(true);
$opts = array_flip(array_slice($argv, 1));
$forceHeal = isset($opts['--heal']);
$quiet = isset($opts['--quiet']);

// Bootstrapping can itself fail (missing vendor, broken .env). Report that too.
$bootError = null;
try {
    require dirname(__DIR__) . '/app/bootstrap.php';
} catch (Throwable $e) {
    $bootError = $e->getMessage();
}

$base = dirname(__DIR__);
$stateFile = $base . '/storage/cache/watchdog-state.json';
$logFile = $base . '/storage/logs/watchdog.log';

$log = static function (string $line) use ($logFile, $quiet): void {
    $entry = date('Y-m-d H:i:s') . ' ' . $line;
    @file_put_contents($logFile, $entry . PHP_EOL, FILE_APPEND);
    if (!$quiet) {
        echo $entry . PHP_EOL;
    }
};

/** @return array<string,mixed> */
$loadState = static function () use ($stateFile): array {
    $raw = @file_get_contents($stateFile);
    $data = $raw === false ? null : json_decode($raw, true);
    return is_array($data) ? $data : ['status' => 'ok', 'fail_count' => 0, 'down_since' => null, 'last_alert' => 0];
};
$saveState = static function (array $state) use ($stateFile): void {
    @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
};

$appUrl = rtrim((string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? '')), '/');
if ($appUrl === '' && class_exists(\App\Core\Config::class)) {
    try {
        $appUrl = (string) \App\Core\Config::get('app.url', '');
    } catch (Throwable) {
    }
}
$appUrl = $appUrl !== '' ? $appUrl : 'https://hr.crewinnovations.tech';

// ---------------------------------------------------------------- checks

/** @return array{ok:bool,detail:string} */
$checkDatabase = static function (): array {
    for ($try = 1; $try <= 3; $try++) {
        try {
            \App\Core\App::set('db', \App\Core\Database::connect(\App\Core\Config::get('database')));
            $one = (int) \App\Core\App::db()->fetchValue('SELECT 1');
            return ['ok' => $one === 1, 'detail' => $try > 1 ? "connected on attempt $try" : 'ok'];
        } catch (Throwable $e) {
            $last = $e->getMessage();
            sleep(5 * $try);
        }
    }
    return ['ok' => false, 'detail' => 'cannot connect: ' . mb_substr($last ?? 'unknown error', 0, 200)];
};

/** @return array{ok:bool,detail:string} */
$checkStorage = static function () use ($base): array {
    $probe = $base . '/storage/cache/.watchdog-probe';
    if (@file_put_contents($probe, (string) time()) === false) {
        return ['ok' => false, 'detail' => 'storage folder is not writable (disk or inode limit full?)'];
    }
    @unlink($probe);
    $free = @disk_free_space($base . '/storage');
    if ($free !== false && $free < 200 * 1024 * 1024) {
        return ['ok' => false, 'detail' => 'only ' . round($free / 1048576) . ' MB of disk space left'];
    }
    return ['ok' => true, 'detail' => 'ok'];
};

/** Fetches the public health URL (goes out through the CDN, like a visitor). @return array{ok:bool,detail:string} */
$checkPublic = static function () use ($appUrl): array {
    if (!function_exists('curl_init')) {
        return ['ok' => true, 'detail' => 'skipped (no curl)'];
    }
    $last = '';
    for ($try = 1; $try <= 3; $try++) {
        $ch = curl_init($appUrl . '/api/health?watchdog=' . time());
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'CrewHR-Watchdog/1.0',
            CURLOPT_HTTPHEADER => ['Cache-Control: no-cache'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code === 200) {
            return ['ok' => true, 'detail' => 'HTTP 200' . ($try > 1 ? " on attempt $try" : '')];
        }
        $last = $code > 0 ? "HTTP $code " . mb_substr((string) $body, 0, 150) : ($err ?: 'no response');
        sleep(10);
    }
    return ['ok' => false, 'detail' => $last];
};

/**
 * Every Crew Tracker that was running dropped off within the same few minutes and nobody has
 * reached the server since: the employees' network cannot reach the server (tonight's outage).
 *
 * @return array{ok:bool,detail:string}
 */
$checkTrackers = static function (): array {
    try {
        $db = \App\Core\App::db();
        // sessions that stopped beating 6-30 minutes ago without the employee stopping them
        // (still open, or already closed by the scheduler as "lost")
        $lost = $db->fetchAll(
            "SELECT employee_id, last_beat_at FROM time_sessions
             WHERE last_beat_at >= :since AND last_beat_at < :stale AND (ended_at IS NULL OR end_reason = 'lost')",
            ['since' => date('Y-m-d H:i:s', time() - 30 * 60), 'stale' => date('Y-m-d H:i:s', time() - 6 * 60)]
        );
        if (count($lost) < 3) {
            return ['ok' => true, 'detail' => 'ok'];
        }
        $beats = array_map(static fn ($r) => strtotime((string) $r['last_beat_at']), $lost);
        $spread = max($beats) - min($beats);
        $anyAlive = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM time_sessions WHERE ended_at IS NULL AND last_beat_at >= :t',
            ['t' => date('Y-m-d H:i:s', time() - 5 * 60)]
        );
        if ($spread <= 4 * 60 && $anyAlive === 0) {
            return ['ok' => false, 'detail' => count($lost) . ' Crew Trackers went offline together at ' . date('h:i A', min($beats))
                . ' and none have reconnected. Employees probably cannot reach the server from their internet connection.'];
        }
    } catch (Throwable $e) {
        return ['ok' => true, 'detail' => 'skipped: ' . mb_substr($e->getMessage(), 0, 100)];
    }
    return ['ok' => true, 'detail' => 'ok'];
};

// ---------------------------------------------------------------- repairs

/** @return list<string> what was done */
$heal = static function () use ($base, $log): array {
    $done = [];

    // 1. PHP web processes stuck for more than 5 minutes (they block new visitors once the
    //    plan's process limit is reached). CLI jobs (cron, backups, this script) are left alone.
    if (function_exists('shell_exec') && function_exists('posix_kill')) {
        $out = (string) @shell_exec('ps -u "$(id -un)" -o pid=,etimes=,args= 2>/dev/null');
        $killed = 0;
        foreach (preg_split('/\R/', trim($out)) ?: [] as $line) {
            if (!preg_match('/^\s*(\d+)\s+(\d+)\s+(.*)$/', $line, $m)) {
                continue;
            }
            [$pid, $age, $cmd] = [(int) $m[1], (int) $m[2], $m[3]];
            $isWebPhp = preg_match('/\b(lsphp|php-fpm|php-cgi)\b/', $cmd) === 1;
            if ($isWebPhp && $age > 300 && $pid !== getmypid() && !str_contains($cmd, 'bin/')) {
                @posix_kill($pid, 15);
                $killed++;
            }
        }
        if ($killed > 0) {
            $done[] = "stopped $killed PHP process(es) hung for over 5 minutes";
        }
    }

    // 2. Scheduler locks left behind by a crashed run.
    try {
        $n = \App\Core\App::db()->query(
            "UPDATE scheduled_tasks SET locked_until = NULL WHERE locked_until IS NOT NULL AND locked_until < :t",
            ['t' => date('Y-m-d H:i:s')]
        )->rowCount();
        if ($n > 0) {
            $done[] = "cleared $n stale scheduler lock(s)";
        }
    } catch (Throwable) {
    }

    // 3. Expired session files (each one uses an inode; the plan is close to its inode limit).
    $removed = 0;
    foreach (glob($base . '/storage/sessions/*') ?: [] as $file) {
        if (is_file($file) && filemtime($file) < time() - 3 * 86400) {
            @unlink($file) && $removed++;
        }
    }
    foreach (glob($base . '/storage/logs/*.log') ?: [] as $file) {
        if (is_file($file) && filemtime($file) < time() - 90 * 86400) {
            @unlink($file) && $removed++;
        }
    }
    if ($removed > 0) {
        $done[] = "deleted $removed expired session/log file(s)";
    }

    // 4. Run due scheduled tasks (email queue etc.).
    try {
        (new \App\Services\Scheduler())->runDue();
        $done[] = 'ran the scheduler';
    } catch (Throwable $e) {
        $log('scheduler failed during repair: ' . $e->getMessage());
    }
    return $done;
};

// ---------------------------------------------------------------- email

/** @return list<string> */
$recipients = static function (): array {
    $list = array_filter(array_map('trim', explode(',', (string) (\App\Core\Env::get('ALERT_EMAIL', '') ?? ''))));
    try {
        $rows = \App\Core\App::db()->fetchColumn(
            "SELECT DISTINCT u.email FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.status = 'active' AND u.deleted_at IS NULL AND r.slug = 'super_admin'"
        );
        $list = array_merge($list, $rows);
    } catch (Throwable) {
        // database down: only ALERT_EMAIL can be used
    }
    return array_values(array_unique(array_filter($list, static fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
};

$sendEmail = static function (string $subject, string $body) use ($recipients, $log): void {
    $to = $recipients();
    if ($to === []) {
        $log('no alert recipients (set ALERT_EMAIL in .env)');
        return;
    }
    foreach ($to as $email) {
        try {
            \App\Core\App::get(\App\Services\MailService::class)->send($email, null, $subject, $body);
            $log("alert emailed to $email");
            continue;
        } catch (Throwable $e) {
            $log("app mailer failed for $email: " . $e->getMessage() . ' - trying PHP mail()');
        }
        $host = parse_url((string) \App\Core\Config::get('app.url', ''), PHP_URL_HOST) ?: 'localhost';
        $headers = "From: Crew HR Watchdog <watchdog@$host>\r\nContent-Type: text/plain; charset=UTF-8";
        $ok = @mail($email, $subject, $body, $headers);
        $log(($ok ? 'alert sent with PHP mail() to ' : 'PHP mail() failed for ') . $email);
    }
};

if (isset($opts['--test-email'])) {
    $sendEmail('Crew HR watchdog: test email', "This is a test from the Crew HR watchdog on " . date('d M Y h:i A') . ".\nIf you got this, outage alerts will reach you.");
    exit(0);
}

// ---------------------------------------------------------------- run

$state = $loadState();
$problems = [];

if ($bootError !== null) {
    $problems['app'] = 'the app cannot start: ' . $bootError;
} else {
    $results = ['database' => $checkDatabase(), 'storage' => $checkStorage()];
    if ($results['database']['ok']) {
        $results['trackers'] = $checkTrackers();
    }
    $results['public site'] = $checkPublic();
    foreach ($results as $name => $r) {
        if (!$r['ok']) {
            $problems[$name] = $r['detail'];
        }
    }
}

$repairs = [];
if (($problems !== [] || $forceHeal) && $bootError === null) {
    $log('problems: ' . ($problems ? json_encode($problems) : 'none (forced repair)') . ' - repairing');
    $repairs = $heal();
    // check again after the repair
    sleep(10);
    $after = [];
    $db = $checkDatabase();
    if (!$db['ok']) {
        $after['database'] = $db['detail'];
    }
    $st = $checkStorage();
    if (!$st['ok']) {
        $after['storage'] = $st['detail'];
    }
    if (isset($problems['public site'])) {
        $pub = $checkPublic();
        if (!$pub['ok']) {
            $after['public site'] = $pub['detail'];
        }
    }
    if (isset($problems['trackers'])) {
        // repairs cannot fix the employees' network; keep reporting it until trackers reconnect
        $after['trackers'] = $problems['trackers'];
    }
    $log('repairs: ' . ($repairs ? implode('; ', $repairs) : 'nothing needed') . ' - still wrong: ' . ($after ? json_encode($after) : 'nothing'));
    $fixedNow = array_diff_key($problems, $after);
    $problems = $after;
} else {
    $fixedNow = [];
}

$now = time();
$siteUrl = $appUrl;
if ($problems === []) {
    if ($state['status'] === 'down') {
        $mins = (int) round(($now - (int) $state['down_since']) / 60);
        $sendEmail(
            'RESOLVED: Crew HR is working again',
            "Crew HR ($siteUrl) is working normally again.\n\nIt was having problems for about $mins minute(s), since "
            . date('d M Y h:i A', (int) $state['down_since']) . ".\n"
            . ($repairs ? "\nWhat the watchdog did: " . implode('; ', $repairs) . "\n" : '')
            . "\nNo action is needed."
        );
        $log("recovered after $mins min");
    } elseif ($fixedNow !== []) {
        $log('fixed automatically: ' . json_encode($fixedNow));
    } elseif (!$quiet) {
        $log('all checks ok (' . round(microtime(true) - $started, 1) . ' s)');
    }
    $saveState(['status' => 'ok', 'fail_count' => 0, 'down_since' => null, 'last_alert' => 0]);
    exit(0);
}

// still broken after repairs
$state['fail_count'] = (int) $state['fail_count'] + 1;
$state['down_since'] ??= $now;
$lines = [];
foreach ($problems as $name => $detail) {
    $lines[] = "- $name: $detail";
}
$body = "Crew HR ($siteUrl) has a problem the watchdog could not fix by itself.\n\n"
    . implode("\n", $lines) . "\n\n"
    . 'First noticed: ' . date('d M Y h:i A', (int) $state['down_since']) . "\n"
    . ($repairs ? 'Repairs tried: ' . implode('; ', $repairs) . "\n" : '')
    . "\nWhat to check:\n"
    . "- Database or storage problem: hPanel > Websites > hr.crewinnovations.tech (Databases, File Manager, Plan resources).\n"
    . "- Public site / trackers offline: the server may be unreachable from your network. Test on mobile data or with the Cloudflare 1.1.1.1 (WARP) app, and contact Hostinger support.\n"
    . "\nThe watchdog keeps trying every 5 minutes and will email again when it is fixed.";

// Alert after two failed runs in a row (filters out a single blip), then at most hourly.
$shouldAlert = $state['fail_count'] >= 2 && ($now - (int) $state['last_alert']) >= 3600;
if ($shouldAlert) {
    $sendEmail('ALERT: Crew HR has a problem - ' . implode(', ', array_keys($problems)), $body);
    $state['last_alert'] = $now;
}
$state['status'] = $state['fail_count'] >= 2 ? 'down' : 'ok';
$saveState($state);
$log('still failing (' . $state['fail_count'] . ' run(s)): ' . json_encode($problems));
exit(1);
