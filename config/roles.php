<?php

/*
 * Default roles created by the installer / seeder. Additional roles can be
 * created from Settings > Users & Roles.
 */
return [
    'super_admin' => [
        'name' => 'Super Admin',
        'description' => 'Full access to every module and setting.',
        'permissions' => ['*'],
    ],
    'hr_manager' => [
        'name' => 'HR / Payroll Manager',
        'description' => 'Employees, departments, attendance, leaves, payroll, advances, payslips and reports.',
        'permissions' => [
            'dashboard.view',
            'employees.view', 'employees.create', 'employees.edit', 'employees.deactivate', 'employees.salary', 'employees.review',
            'departments.view', 'departments.manage',
            'attendance.view', 'attendance.edit', 'attendance.import', 'holidays.manage',
            'leaves.view', 'leaves.manage', 'leave_requests.manage',
            'payroll.view', 'payroll.calculate', 'payroll.review', 'payroll.approve', 'payroll.finalize', 'payroll.mark_paid',
            'advances.view', 'advances.manage', 'allowances.manage', 'reimbursements.manage',
            'payslips.view', 'payslips.generate', 'payslips.email',
            'reports.view', 'reports.export',
            'email_logs.view', 'announcements.manage',
            'srm.manage',
        ],
    ],
    'invoice_staff' => [
        'name' => 'Invoice Staff',
        'description' => 'Create invoices & record incoming payments for assigned clients only (no dashboard, turnover or other clients).',
        'permissions' => ['portal.access', 'finance.invoices'],
    ],
    'employee' => [
        'name' => 'Employee',
        'description' => 'Employee self-service portal (own records only).',
        'permissions' => ['portal.access'],
    ],
];
