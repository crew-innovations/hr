<?php

declare(strict_types=1);

use App\Core\App;
use App\Services\PermissionService;

/**
 * Reference data required by the application. Safe to run repeatedly.
 */
return static function (): void {
    $db = App::db();
    (new PermissionService())->sync();

    // [name, code, uses balance, order, min notice hours (null = any time), backdate days]
    $leaveTypes = [
        ['Casual Leave', 'CL', 1, 1, 12, 0],
        ['Sick Leave', 'SL', 1, 2, null, 7],
        ['Other Paid Leave', 'OPL', 1, 3, 12, 0],
        ['Unpaid Leave', 'UL', 0, 4, 12, 0],
    ];
    $hasNotice = (bool) $db->fetchValue("SHOW COLUMNS FROM leave_types LIKE 'min_notice_hours'");
    foreach ($leaveTypes as [$name, $code, $usesBalance, $order, $notice, $backdate]) {
        if ($hasNotice) {
            $db->query(
                'INSERT IGNORE INTO leave_types (name, code, uses_balance, sort_order, min_notice_hours, backdate_days) VALUES (:n, :c, :u, :o, :h, :b)',
                ['n' => $name, 'c' => $code, 'u' => $usesBalance, 'o' => $order, 'h' => $notice, 'b' => $backdate]
            );
        } else {
            $db->query(
                'INSERT IGNORE INTO leave_types (name, code, uses_balance, sort_order) VALUES (:n, :c, :u, :o)',
                ['n' => $name, 'c' => $code, 'u' => $usesBalance, 'o' => $order]
            );
        }
    }

    if ((int) $db->fetchValue('SELECT COUNT(*) FROM departments') === 0) {
        foreach (['Development' => 'DEV', 'SEO' => 'SEO', 'Organic Growth Development' => 'OGD', 'Design' => 'DSN', 'Sales' => 'SAL',
            'HR' => 'HR', 'Administration' => 'ADM', 'Finance' => 'FIN'] as $name => $code) {
            $db->insert('departments', ['name' => $name, 'code' => $code]);
        }
    }
};
