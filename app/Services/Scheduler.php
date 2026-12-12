<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Env;
use App\Core\Logger;
use App\Support\Period;

/**
 * Scheduled tasks. Run by cron (php bin/cron.php, every 5 minutes is enough),
 * by the /cron/run?token=... URL, or opportunistically after web requests on
 * hosts without cron. Each task has an interval and a DB lock so it never runs
 * twice concurrently.
 */
class Scheduler
{
    /** @return array<string,array{interval:int,web:bool,run:callable():string}> */
    private function tasks(): array
    {
        return [
            'email_queue' => ['interval' => 60, 'web' => true, 'run' => function (): string {
                $r = App::get(EmailQueueService::class)->process();
                return "sent {$r['sent']}, failed {$r['failed']}";
            }],
            'slack_queue' => ['interval' => 60, 'web' => true, 'run' => function (): string {
                $r = App::get(SlackService::class)->process();
                return "sent {$r['sent']}, failed {$r['failed']}";
            }],
            // sign-in photos are deleted permanently once everyone has signed out (storage)
            'push' => ['interval' => 60, 'web' => true, 'run' => function (): string {
                return App::get(PushService::class)->flush() . ' push notification(s) sent';
            }],
            // keeps the database small: temporary records are deleted as soon as they are no longer needed
            'housekeeping' => ['interval' => 900, 'web' => true, 'run' => function (): string {
                $db = App::db();
                $log = App::get(WebAttendanceService::class)->pruneSignInLog();
                $keepDays = App::settings()->int('notifications_keep_days', 7);
                $notes = $keepDays > 0
                    ? $db->query('DELETE FROM notifications WHERE created_at < :d', ['d' => date('Y-m-d H:i:s', strtotime("-$keepDays days"))])->rowCount()
                    : 0;
                $db->query("DELETE FROM push_messages WHERE status <> 'pending' AND created_at < :d", ['d' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
                $db->query("DELETE FROM push_messages WHERE created_at < :d", ['d' => date('Y-m-d H:i:s', strtotime('-3 days'))]);
                $db->query("DELETE FROM slack_messages WHERE status <> 'pending' AND created_at < :d", ['d' => date('Y-m-d H:i:s', strtotime('-2 days'))]);
                $db->query('DELETE FROM network_sightings WHERE seen_on < :d', ['d' => date('Y-m-d', strtotime('-7 days'))]);
                $db->query('DELETE FROM login_attempts WHERE attempted_at < :d', ['d' => date('Y-m-d H:i:s', strtotime('-7 days'))]);
                $db->query('DELETE FROM rate_limits WHERE window_start < :d', ['d' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
                $db->query("DELETE FROM email_logs WHERE status IN ('sent', 'failed') AND created_at < :d", ['d' => date('Y-m-d H:i:s', strtotime('-30 days'))]);
                $auditKeep = App::settings()->int('audit_log_keep_days', 30);
                if ($auditKeep > 0) {
                    $db->query('DELETE FROM audit_logs WHERE created_at < :d', ['d' => date('Y-m-d H:i:s', strtotime("-$auditKeep days"))]);
                }
                $this->warnLowDisk();
                return "$log sign-in log entr(ies), $notes notification(s) deleted";
            }],
            'recurring_invoices' => ['interval' => 3600, 'web' => true, 'run' => function (): string {
                if (!App::settings()->bool('invoicing_enabled')) {
                    return 'module off';
                }
                $r = App::get(RecurringInvoiceService::class)->generateDue();
                return $r['created'] . ' recurring invoice(s) created';
            }],
            'receipt_window' => ['interval' => 3600, 'web' => true, 'run' => function (): string {
                return App::get(AllowanceService::class)->remindReceiptWindow() . ' receipt reminder(s) sent';
            }],
            'apply_promotions' => ['interval' => 3600, 'web' => true, 'run' => function (): string {
                return App::get(SalaryService::class)->applyDue() . ' promotion(s) applied';
            }],
            'selfie_cleanup' => ['interval' => 900, 'web' => true, 'run' => function (): string {
                return App::get(WebAttendanceService::class)->pruneSelfies() . ' photo(s) deleted';
            }],
            'signout_check' => ['interval' => 60, 'web' => true, 'run' => function (): string {
                ['reminded' => $r, 'marked' => $m] = App::get(WebAttendanceService::class)->checkMissingSignOuts();
                return "$r reminder(s), $m day(s) marked for no sign-out";
            }],
            'remote_tracker' => ['interval' => 300, 'web' => true, 'run' => function (): string {
                $t = App::get(TimeTrackerService::class);
                $stale = $t->closeStale();
                $days = $t->finalize();
                $purged = $t->purgeScreenshots();
                $away = $t->warnAway();
                return "$stale lost session(s) closed, $days day(s) decided, $purged screenshot(s) deleted, $away away warning(s)";
            }],
            'auto_absent' => ['interval' => 900, 'web' => true, 'run' => function (): string {
                $n = App::get(WebAttendanceService::class)->markAbsentees();
                return "$n absence(s) marked";
            }],
            'auto_present' => ['interval' => 900, 'web' => true, 'run' => function (): string {
                $n = App::get(WebAttendanceService::class)->markAutoPresent();
                return "$n work-from-home (no tracker) day(s) marked present";
            }],
            'signin_reminder' => ['interval' => 300, 'web' => true, 'run' => function (): string {
                $n = App::get(WebAttendanceService::class)->remindUnmarked();
                return "$n attendance reminder(s) sent";
            }],
            'leave_allocation' => ['interval' => 3600, 'web' => true, 'run' => function (): string {
                $n = App::get(LeaveService::class)->allocateMonth(Period::current());
                return "$n allocation(s) checked";
            }],
            'biometric_sync' => ['interval' => 300, 'web' => false, 'run' => function (): string {
                $service = App::get(BiometricService::class);
                $pulled = $service->syncDueDevices();
                $processed = $service->process();
                return count($pulled) . " device(s) pulled, {$processed['imported']} day(s) processed";
            }],
            // Crew SRM: deliver queued login field-syncs (name/active) with backoff.
            'srm_sync' => ['interval' => 300, 'web' => false, 'run' => function (): string {
                $srm = App::get(\App\Services\Srm\SrmService::class);
                if (!$srm->enabled()) {
                    return 'module off';
                }
                $q = $srm->processQueue();
                return "{$q['sent']} login sync(s), {$q['failed']} failed";
            }],
            // Crew SRM: pull today + yesterday's attendance days (webhook backstop).
            'srm_pull' => ['interval' => 1800, 'web' => false, 'run' => function (): string {
                $srm = App::get(\App\Services\Srm\SrmService::class);
                if (!$srm->enabled()) {
                    return 'module off';
                }
                $n = $srm->pullRange(date('Y-m-d', strtotime('-1 day')), date('Y-m-d'));
                return "$n SRM day(s) pulled";
            }],
            // Crew SRM: nightly — pull the last 7 days and check the one-login readiness.
            'srm_nightly' => ['interval' => 86400, 'web' => false, 'run' => function (): string {
                $srm = App::get(\App\Services\Srm\SrmService::class);
                if (!$srm->enabled()) {
                    return 'module off';
                }
                $n = $srm->pullRange(date('Y-m-d', strtotime('-7 days')), date('Y-m-d'));
                $r = $srm->loginReadiness();
                if ($r['waiting'] !== [] || $r['problems'] !== []) {
                    App::get(\App\Services\NotifyService::class)->toPermission('srm.manage', 'SRM nightly check',
                        "{$r['sent']} of {$r['total']} passwords sent; " . count($r['waiting']) . ' waiting, ' . count($r['problems']) . ' problem(s).', '/settings/srm');
                }
                return "$n day(s) pulled; {$r['sent']}/{$r['total']} logins ready";
            }],
            'backup_email' => ['interval' => 3600, 'web' => true, 'run' => function (): string {
                $settings = App::settings();
                if (!$settings->bool('backup_email_enabled')) {
                    return 'off';
                }
                $today = date('Y-m-d');
                $weekly = $settings->get('backup_email_frequency', 'weekly') !== 'daily';
                if ($weekly && (int) date('N') !== 1 && $settings->get('backup_email_last') !== '') {
                    return 'not due';
                }
                if ($settings->get('backup_email_last') === $today) {
                    return 'already sent today';
                }
                $r = App::get(BackupService::class)->emailBackup();
                $settings->set('backup_email_last', $today);
                return $r['sent'] ? 'emailed to ' . count($r['recipients']) : 'not sent (' . $r['reason'] . ')';
            }],
            'backup' => ['interval' => 86400, 'web' => false, 'run' => function (): string {
                if (!Env::get('BACKUP_ENABLED', true)) {
                    return 'disabled';
                }
                return basename(App::get(BackupService::class)->run());
            }],
            // shrink documents / receipts uploaded before 1.3, a few per hour
            'compress_files' => ['interval' => 3600, 'web' => true, 'run' => function (): string {
                $r = App::get(FileCompressor::class)->compressExisting(20);
                return $r['files'] . ' file(s), ' . round($r['saved_bytes'] / 1024) . ' KB saved';
            }],
            'cleanup' => ['interval' => 86400, 'web' => true, 'run' => function (): string {
                $db = App::db();
                $db->query('DELETE FROM login_attempts WHERE attempted_at < :d', ['d' => date('Y-m-d H:i:s', strtotime('-90 days'))]);
                $db->query('DELETE FROM remember_tokens WHERE expires_at < NOW()');
                $db->query('DELETE FROM password_resets WHERE expires_at < :d', ['d' => date('Y-m-d H:i:s', strtotime('-7 days'))]);
                $db->query('DELETE FROM rate_limits WHERE window_start < :d', ['d' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
                App::get(WebAttendanceService::class)->pruneSelfies();
                foreach (glob(storage_path('uploads/imports/*')) ?: [] as $f) {
                    if (filemtime($f) < strtotime('-30 days')) {
                        @unlink($f);
                    }
                }
                return 'ok';
            }],
        ];
    }

    /** Runs one task now, whatever its schedule (console / tests). */
    public function runTask(string $name): string
    {
        $task = $this->tasks()[$name] ?? throw new \InvalidArgumentException("Unknown task [$name].");
        return ($task['run'])();
    }

    /** @return array<string,string> task => result */
    public function runDue(bool $webOnly = false, bool $force = false): array
    {
        // When triggered opportunistically after a web request (no real cron), do the full
        // sweep at most once a minute. Otherwise every single page load would run ~17 task
        // checks (two writes each), which is what made the site feel slow on shared hosting.
        // One cheap gated UPDATE decides it; the great majority of requests do no scheduler work.
        if ($webOnly && !$force && !$this->webGateDue(55)) {
            return [];
        }

        // Scheduler tasks run inside whatever web request triggered them, so attribute their audit
        // entries (auto-absent, no-sign-out penalties, …) to the system, not that logged-in employee.
        return App::audit()->asSystem(function () use ($webOnly, $force): array {
            $results = [];
            foreach ($this->tasks() as $name => $task) {
                if ($webOnly && !$task['web']) {
                    continue;
                }
                if (!$this->acquire($name, $task['interval'], $force)) {
                    continue;
                }
                try {
                    $status = ($task['run'])();
                } catch (\Throwable $e) {
                    Logger::exception($e, ['task' => $name]);
                    $status = 'error: ' . mb_substr($e->getMessage(), 0, 200);
                }
                App::db()->query(
                    'UPDATE scheduled_tasks SET last_status = :s, locked_until = NULL WHERE task_name = :n',
                    ['s' => mb_substr($status, 0, 255), 'n' => $name]
                );
                $results[$name] = $status;
            }
            return $results;
        });
    }

    /**
     * Cheap once-per-interval gate for the opportunistic web sweep. Returns true (and claims the
     * slot) at most once every $seconds across all web requests, so page loads are not slowed.
     */
    private function webGateDue(int $seconds): bool
    {
        $db = App::db();
        $db->query('INSERT IGNORE INTO scheduled_tasks (task_name) VALUES (:n)', ['n' => '_web_gate']);
        $due = date('Y-m-d H:i:s', time() - $seconds);
        return $db->query(
            'UPDATE scheduled_tasks SET last_run_at = :now WHERE task_name = :n AND (last_run_at IS NULL OR last_run_at <= :due)',
            ['now' => date('Y-m-d H:i:s'), 'n' => '_web_gate', 'due' => $due]
        )->rowCount() === 1;
    }

    private function acquire(string $name, int $interval, bool $force): bool
    {
        $db = App::db();
        $db->query('INSERT IGNORE INTO scheduled_tasks (task_name) VALUES (:n)', ['n' => $name]);
        $now = date('Y-m-d H:i:s');
        $due = date('Y-m-d H:i:s', time() - $interval + 5);
        $sql = 'UPDATE scheduled_tasks SET last_run_at = :now, locked_until = :lock
                WHERE task_name = :n AND (locked_until IS NULL OR locked_until < :now2)';
        $params = ['now' => $now, 'lock' => date('Y-m-d H:i:s', time() + 600), 'n' => $name, 'now2' => $now];
        if (!$force) {
            $sql .= ' AND (last_run_at IS NULL OR last_run_at <= :due)';
            $params['due'] = $due;
        }
        return $db->query($sql, $params)->rowCount() === 1;
    }

    /** @return list<array<string,mixed>> */
    public function status(): array
    {
        return App::db()->fetchAll("SELECT * FROM scheduled_tasks WHERE task_name <> '_web_gate' ORDER BY task_name");
    }

    /** Warn HR once a day when free storage runs low, before writes start failing. */
    private function warnLowDisk(): void
    {
        $free = @disk_free_space(storage_path());
        if ($free === false || $free > 300 * 1024 * 1024) {
            return;
        }
        $settings = App::get(SettingsService::class);
        if ((string) $settings->get('low_disk_warned_on', '') === date('Y-m-d')) {
            return;
        }
        $settings->set('low_disk_warned_on', date('Y-m-d'));
        App::get(NotifyService::class)->toPermission('settings.manage', 'Server storage is running low',
            'Only ' . round($free / 1048576) . ' MB of storage is free. Old screenshots, photos and logs are deleted automatically, but please check Settings → Backups and remove old full-backup files, or ask the host to increase storage.', '/settings/system', true);
    }

    /** Minutes since any scheduled task last ran, or null if none has ever run. */
    public function minutesSinceLastRun(): ?int
    {
        $last = App::db()->fetchValue("SELECT MAX(last_run_at) FROM scheduled_tasks WHERE task_name <> '_web_gate'");
        return $last === null ? null : max(0, (int) round((time() - strtotime((string) $last)) / 60));
    }

    /**
     * True when background jobs look stopped (cron down). Checked cheaply on admin page loads,
     * and once per stale stretch an alert is sent to admins (notification + queued email).
     */
    public function cronStale(): bool
    {
        $settings = App::settings();
        if (!$settings->bool('cron_alert_enabled')) {
            return false;
        }
        $mins = $this->minutesSinceLastRun();
        $threshold = max(5, $settings->int('cron_alert_minutes', 30));
        if ($mins === null || $mins < $threshold) {
            return false;
        }
        $lastAlert = (string) $settings->get('cron_alert_sent_at', '');
        if ($lastAlert === '' || strtotime($lastAlert) < time() - 3 * 3600) {
            $settings->set('cron_alert_sent_at', date('Y-m-d H:i:s'));
            App::get(NotifyService::class)->toPermission('settings.manage', 'Background jobs are not running',
                "No scheduled job has run for about $mins minutes. Reminders, absence marking, the remote tracker and emails depend on the cron job. Please check Advanced > Cron Jobs in hPanel.", '/settings/maintenance', true);
        }
        return true;
    }
}
