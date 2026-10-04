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

    /**
     * Full backup: a fresh database dump plus every stored file (documents,
     * photos, receipts, payslip PDFs, company logo and — optionally — the
     * attendance sign-in selfies) in one zip under storage/backups.
     * .env is NOT included: keep a copy of it (APP_KEY) somewhere safe.
     */
    public function runFull(bool $includeSignInSelfies = true): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required for full backups.');
        }
        @set_time_limit(600);
        $sql = $this->run();
        $file = storage_path('backups/full-' . date('Ymd-His') . '.zip');
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create the backup archive.');
        }
        $zip->addFile($sql, 'database/' . basename($sql));
        $zip->setCompressionName('database/' . basename($sql), \ZipArchive::CM_STORE);

        $keepSelfies = [];
        if (!$includeSignInSelfies) {
            foreach (App::db()->fetchAll('SELECT face_selfie_path, pending_face_selfie_path FROM employees') as $row) {
                foreach ($row as $v) {
                    if ($v) {
                        $keepSelfies['uploads/selfies/' . $v] = true;
                    }
                }
            }
        }
        $count = 0;
        foreach (['uploads', 'payslips'] as $folder) {
            $root = storage_path($folder);
            if (!is_dir($root)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || $f->getFilename()[0] === '.') {
                    continue;
                }
                $relative = $folder . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
                if (str_starts_with($relative, 'uploads/imports/')) {
                    continue;
                }
                if (!$includeSignInSelfies && str_starts_with($relative, 'uploads/selfies/') && !isset($keepSelfies[$relative])) {
                    continue;
                }
                $zip->addFile($f->getPathname(), 'storage/' . $relative);
                // images, PDFs and archives are already compressed
                if (preg_match('/\.(jpe?g|png|webp|pdf|gz|zip)$/i', $relative)) {
                    $zip->setCompressionName('storage/' . $relative, \ZipArchive::CM_STORE);
                }
                $count++;
            }
        }
        $zip->addFromString('README.txt', "Crew HR full backup " . date('c') . "\n\n"
            . "database/  SQL dump — import with phpMyAdmin (Import) or: gunzip -c backup-*.sql.gz | mysql -u USER -p DBNAME\n"
            . "storage/   copy into the app's storage/ folder (documents, photos, receipts, payslips, selfies)\n\n"
            . "Keep your .env file (APP_KEY) as well: encrypted settings such as the SMTP password and Slack token need it.\n");
        if (!$zip->close()) {
            throw new \RuntimeException('Writing the backup archive failed (disk full?).');
        }
        @chmod($file, 0640);
        // full archives are large: keep the 3 most recent
        $archives = glob(storage_path('backups/full-*.zip')) ?: [];
        rsort($archives);
        foreach (array_slice($archives, 3) as $old) {
            @unlink($old);
        }
        App::audit()->log('backup.full_created', 'backup', basename($file), 'Full backup created (database + ' . $count . ' files)');
        return $file;
    }

    /**
     * Emails a fresh database backup off the server (so a Hostinger failure does not take the
     * backups with it). The DB dump (.sql.gz) is small and fits email; stored files are not attached.
     * @return array{sent:bool,reason:string,recipients:list<string>,size:int}
     */
    public function emailBackup(): array
    {
        $settings = App::settings();
        $recipients = [];
        foreach (preg_split('/[,;\s]+/', (string) $settings->get('backup_email_to', '')) as $addr) {
            if (filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $recipients[] = $addr;
            }
        }
        if (!$recipients) {
            foreach (App::db()->fetchAll("SELECT u.email FROM users u JOIN roles r ON r.id = u.role_id WHERE u.status = 'active' AND r.slug IN ('super_admin','admin')") as $u) {
                if (filter_var($u['email'], FILTER_VALIDATE_EMAIL)) {
                    $recipients[] = $u['email'];
                }
            }
        }
        $recipients = array_values(array_unique($recipients));
        if (!$recipients) {
            return ['sent' => false, 'reason' => 'no recipient', 'recipients' => [], 'size' => 0];
        }
        $file = $this->run();
        $size = (int) filesize($file);
        $limitMb = max(1, $settings->int('backup_email_max_mb', 20));
        $company = (string) $settings->get('company_name', 'Crew HR');
        $mail = App::get(MailService::class);
        $date = date('D, d M Y');
        if ($size > $limitMb * 1024 * 1024) {
            // too big to email: tell them to download it from Settings > Backups instead
            $body = "The $company database backup for $date is " . round($size / 1048576, 1) . " MB, larger than the $limitMb MB email limit,
"
                . "so it was not attached. Please download it from the HR system: Settings > Backups.

The backup was still created on the server.";
            foreach ($recipients as $to) {
                $mail->send($to, null, "[$company] Backup too large to email ($date)", $body, [], false);
            }
            App::audit()->log('backup.email_skipped', 'backup', basename($file), 'Backup too large to email (' . round($size / 1048576, 1) . ' MB)');
            return ['sent' => false, 'reason' => 'too large', 'recipients' => $recipients, 'size' => $size];
        }
        $body = "Attached is the $company database backup for $date (" . round($size / 1024) . " KB, gzip-compressed SQL).

"
            . "Keep it somewhere safe off the server. To restore: import it with phpMyAdmin, or
"
            . "gunzip -c " . basename($file) . " | mysql -u USER -p DBNAME

"
            . "Note: this is the database only. For the full backup with documents and photos, use Settings > Backups.
"
            . "Your .env file (APP_KEY) is needed to read encrypted settings — keep a copy of it too.";
        $attachment = [['path' => $file, 'name' => basename($file), 'type' => 'application/gzip']];
        foreach ($recipients as $to) {
            $mail->send($to, null, "[$company] Database backup — $date", $body, $attachment, false);
        }
        App::audit()->log('backup.emailed', 'backup', basename($file), 'Database backup emailed to ' . implode(', ', $recipients));
        return ['sent' => true, 'reason' => 'ok', 'recipients' => $recipients, 'size' => $size];
    }

    /** @return list<array{name:string,size:int,time:int,full:bool}> */
    public function list(): array
    {
        $files = array_merge(glob(storage_path('backups/backup-*.sql.gz')) ?: [], glob(storage_path('backups/full-*.zip')) ?: []);
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
        return array_map(fn ($f) => ['name' => basename($f), 'size' => (int) filesize($f), 'time' => (int) filemtime($f), 'full' => str_ends_with($f, '.zip')], $files);
    }

    public function path(string $name): ?string
    {
        if (!preg_match('/^(backup-\d{8}-\d{6}\.sql\.gz|full-\d{8}-\d{6}\.zip)$/', $name)) {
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
