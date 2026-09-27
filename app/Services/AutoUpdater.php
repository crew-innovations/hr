<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Logger;

/**
 * Applies pending database migrations automatically after a new version is
 * uploaded (shared hosting often has no SSH). A cheap stamp file makes the
 * normal request path free; when an update is needed it runs once, under a
 * file lock, after taking a database backup.
 */
final class AutoUpdater
{
    public static function runIfNeeded(): void
    {
        $files = glob(base_path('database/migrations/*.sql')) ?: [];
        if (!$files) {
            return;
        }
        sort($files);
        $latest = basename(end($files), '.sql');
        $stamp = storage_path('cache/schema-version');
        if (is_file($stamp) && trim((string) file_get_contents($stamp)) === $latest) {
            return;
        }
        $lock = fopen(storage_path('cache/update.lock'), 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return;
        }
        try {
            $db = App::db();
            $done = $db->fetchColumn('SELECT migration FROM migrations');
            $pending = array_diff(array_map(fn ($f) => basename($f, '.sql'), $files), $done);
            if ($pending) {
                App::get(BackupService::class)->run();
                $applied = (new Migrator($db, base_path('database/migrations')))->migrate();
                (require base_path('database/seeds/DefaultSeeder.php'))();
                App::settings()->flush();
                App::audit()->log('system.updated', 'system', null, 'Automatic database update: ' . implode(', ', $applied));
                Logger::info('Automatic database update applied', ['migrations' => $applied]);
            }
            @file_put_contents($stamp, $latest);
        } catch (\Throwable $e) {
            Logger::exception($e, ['context' => 'auto update']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
