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

    $leaveTypes = [
        ['Casual Leave', 'CL', 1, 1],
        ['Sick Leave', 'SL', 1, 2],
        ['Other Paid Leave', 'OPL', 1, 3],
        ['Unpaid Leave', 'UL', 0, 4],
    ];
    foreach ($leaveTypes as [$name, $code, $usesBalance, $order]) {
        $db->query(
            'INSERT IGNORE INTO leave_types (name, code, uses_balance, sort_order) VALUES (:n, :c, :u, :o)',
            ['n' => $name, 'c' => $code, 'u' => $usesBalance, 'o' => $order]
        );
    }

    if ((int) $db->fetchValue('SELECT COUNT(*) FROM departments') === 0) {
        foreach (['Development' => 'DEV', 'SEO' => 'SEO', 'Organic Growth Development' => 'OGD', 'Design' => 'DSN', 'Sales' => 'SAL',
            'HR' => 'HR', 'Administration' => 'ADM', 'Finance' => 'FIN'] as $name => $code) {
            $db->insert('departments', ['name' => $name, 'code' => $code]);
        }
    }
};
