<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * "Clear data" for the end of a testing phase (Super Admin only).
 *
 *  activity   - clears attendance, sign-ins, leave, leave requests, payroll, payslips, advances,
 *               allowance claims, notifications and email/Slack logs; KEEPS employees and their profiles.
 *  everything - also removes all employees (documents, photos, selfies, salaries, allowances) and their
 *               logins; KEEPS admin/HR logins, roles, settings, departments, leave types, holidays,
 *               allowance types, biometric devices and API keys.
 *
 * A full backup (database + files) is always taken first, so a mistake can be undone.
 */
class DataResetService
{
    public const ACTIVITY_TABLES = [
        'advance_settlements', 'salary_advances', 'allowance_claim_receipts', 'allowance_claims',
        'attendance_imports', 'attendance_punches', 'attendance_records', 'biometric_logs',
        'email_logs', 'email_batches', 'leave_allocations', 'leave_requests', 'notifications',
        'payroll_item_lines', 'payroll_items', 'payroll_adjustments', 'payroll_runs',
        'slack_messages', 'login_attempts', 'rate_limits', 'network_sightings', 'push_messages',
    ];

    public const EMPLOYEE_TABLES = ['employee_allowances', 'employee_documents', 'salary_structure_allowances', 'salary_structures', 'employees'];

    /** @return array<string,int> row counts shown before clearing */
    public function counts(): array
    {
        $db = App::db();
        $q = fn (string $sql) => (int) $db->fetchValue($sql);
        return [
            'Employees' => $q('SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL'),
            'Employee logins' => $q('SELECT COUNT(*) FROM users WHERE employee_id IS NOT NULL AND deleted_at IS NULL'),
            'Attendance records' => $q('SELECT COUNT(*) FROM attendance_records'),
            'Sign-in log entries' => $q('SELECT COUNT(*) FROM attendance_punches'),
            'Leave requests' => $q('SELECT COUNT(*) FROM leave_requests'),
            'Payroll months' => $q('SELECT COUNT(*) FROM payroll_runs'),
            'Salary advances' => $q('SELECT COUNT(*) FROM salary_advances'),
            'Allowance claims' => $q('SELECT COUNT(*) FROM allowance_claims'),
            'Documents' => $q('SELECT COUNT(*) FROM employee_documents'),
        ];
    }

    /**
     * @return array{backup:string,tables:int,files:int}
     */
    public function clear(string $mode, bool $clearAudit, int $userId): array
    {
        if (!in_array($mode, ['activity', 'everything'], true)) {
            throw new \InvalidArgumentException('Unknown mode.');
        }
        @set_time_limit(900);
        // 1. safety copy
        $backup = App::get(BackupService::class)->runFull(true);

        $db = App::db();
        $tables = self::ACTIVITY_TABLES;
        if ($mode === 'everything') {
            $tables = array_merge($tables, self::EMPLOYEE_TABLES);
        }
        $existing = $db->fetchColumn('SHOW TABLES');
        $keepSelfies = [];
        $pdo = $db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            if ($mode === 'everything') {
                // employee logins go; the person clearing keeps their own login (unlinked from the employee)
                $db->query('UPDATE users SET employee_id = NULL WHERE id = :me', ['me' => $userId]);
                $gone = $db->fetchColumn('SELECT id FROM users WHERE employee_id IS NOT NULL');
                foreach (['remember_tokens', 'password_resets'] as $t) {
                    foreach ($gone as $id) {
                        $db->query("DELETE FROM $t WHERE user_id = :u", ['u' => $id]);
                    }
                }
                $db->query('DELETE FROM users WHERE employee_id IS NOT NULL');
            } else {
                // keep the face references employees enrolled during onboarding
                foreach ($db->fetchAll('SELECT face_selfie_path, pending_face_selfie_path FROM employees') as $row) {
                    foreach ($row as $v) {
                        if ($v) {
                            $keepSelfies[(string) $v] = true;
                        }
                    }
                }
            }
            foreach ($tables as $table) {
                if (in_array($table, $existing, true)) {
                    $pdo->exec("DELETE FROM `$table`");
                    $pdo->exec("ALTER TABLE `$table` AUTO_INCREMENT = 1");
                }
            }
            if ($clearAudit) {
                $pdo->exec('DELETE FROM audit_logs');
            }
            $db->query("UPDATE scheduled_tasks SET locked_until = NULL");
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        // 2. files
        $dirs = ['payslips', 'uploads/receipts', 'uploads/imports', 'exports'];
        if ($mode === 'everything') {
            $dirs = array_merge($dirs, ['uploads/documents', 'uploads/photos']);
        }
        $files = 0;
        foreach ($dirs as $dir) {
            $files += $this->emptyDir(storage_path($dir));
        }
        $files += $this->emptyDir(storage_path('uploads/selfies'), fn (string $rel) => !isset($keepSelfies[$rel]));

        App::audit()->log('system.data_cleared', 'system', null,
            'Data cleared (' . ($mode === 'everything' ? 'everything: employees and all activity' : 'activity only; employees kept') . ')'
            . ($clearAudit ? ', audit log reset' : '') . '. Backup: ' . basename($backup), null, ['mode' => $mode], $userId);
        return ['backup' => basename($backup), 'tables' => count($tables), 'files' => $files];
    }

    /** Deletes files below $root (keeping .htaccess/.gitignore); $filter gets the path relative to $root. */
    private function emptyDir(string $root, ?\Closure $filter = null): int
    {
        if (!is_dir($root)) {
            return 0;
        }
        $n = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
            if ($f->isDir()) {
                @rmdir($f->getPathname()); // only succeeds when empty
                continue;
            }
            if (in_array($f->getFilename(), ['.htaccess', '.gitignore'], true) || ($filter && !$filter($rel))) {
                continue;
            }
            if (@unlink($f->getPathname())) {
                $n++;
            }
        }
        return $n;
    }
}
