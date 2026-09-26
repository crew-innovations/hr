<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Env;

/**
 * Pure-PHP MySQL dump (no exec/mysqldump required, works on shared hosting).
 * Files are written gzip-compressed to storage/backups, outside the web root.
 */
class BackupService
{
    public function run(): string
    {
        $db = App::db();
        $dir = storage_path('backups');
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $file = $dir . '/backup-' . date('Ymd-His') . '.sql.gz';
        $gz = gzopen($file, 'wb6');
        if ($gz === false) {
            throw new \RuntimeException('Cannot write backup file.');
        }
        gzwrite($gz, "-- Crew HR database backup " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        $pdo = $db->pdo();
        foreach ($db->fetchColumn('SHOW TABLES') as $table) {
            $create = $db->fetch("SHOW CREATE TABLE `$table`");
            gzwrite($gz, "DROP TABLE IF EXISTS `$table`;\n" . ($create['Create Table'] ?? '') . ";\n\n");
            $stmt = $pdo->query("SELECT * FROM `$table`", \PDO::FETCH_ASSOC);
            $batch = [];
            $columns = null;
            foreach ($stmt as $row) {
                $columns ??= '(`' . implode('`,`', array_keys($row)) . '`)';
                $batch[] = '(' . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)) . ')';
                if (count($batch) >= 200) {
                    gzwrite($gz, "INSERT INTO `$table` $columns VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                gzwrite($gz, "INSERT INTO `$table` $columns VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
        @chmod($file, 0640);
        $this->prune((int) Env::get('BACKUP_KEEP', 14));
        App::audit()->log('backup.created', 'backup', basename($file), 'Database backup created');
        return $file;
    }

    /** @return list<array{name:string,size:int,time:int}> */
    public function list(): array
    {
        $files = glob(storage_path('backups/backup-*.sql.gz')) ?: [];
        rsort($files);
        return array_map(fn ($f) => ['name' => basename($f), 'size' => (int) filesize($f), 'time' => (int) filemtime($f)], $files);
    }

    public function path(string $name): ?string
    {
        if (!preg_match('/^backup-\d{8}-\d{6}\.sql\.gz$/', $name)) {
            return null;
        }
        $path = storage_path('backups/' . $name);
        return is_file($path) ? $path : null;
    }

    private function prune(int $keep): void
    {
        $files = glob(storage_path('backups/backup-*.sql.gz')) ?: [];
        rsort($files);
        foreach (array_slice($files, max(1, $keep)) as $old) {
            @unlink($old);
        }
    }
}
