<?php

/*
 * Setting definitions and defaults. Values are stored in the `settings`
 * table; anything not stored falls back to the default below, so business
 * rules (working days, paid leave, currency...) are never hard-coded.
 *
 * type: string | text | int | decimal | bool | select | time | email | url | password | days
 */
return [
    'company' => [
        'company_name' => ['label' => 'Company name', 'type' => 'string', 'default' => 'CREW INNOVATIONS'],
        'company_address' => ['label' => 'Address', 'type' => 'text', 'default' => 'Faisalabad, Pakistan'],
        'company_phone' => ['label' => 'Phone', 'type' => 'string', 'default' => ''],
        'company_email' => ['label' => 'Email', 'type' => 'email', 'default' => ''],
        'company_website' => ['label' => 'Website', 'type' => 'string', 'default' => 'https://crewinnovations.tech'],
        'company_logo' => ['label' => 'Logo', 'type' => 'file', 'default' => ''],
        'currency' => ['label' => 'Currency code', 'type' => 'string', 'default' => 'PKR'],
        'currency_symbol' => ['label' => 'Currency symbol', 'type' => 'string', 'default' => 'Rs.'],
        'currency_major_name' => ['label' => 'Currency name (words)', 'type' => 'string', 'default' => 'Rupees'],
        'currency_minor_name' => ['label' => 'Minor unit name (words)', 'type' => 'string', 'default' => 'Paisa'],
        'amount_words_system' => ['label' => 'Amount-in-words numbering', 'type' => 'select', 'default' => 'international',
            'options' => ['international' => 'International (thousand / million)', 'south_asian' => 'South Asian (thousand / lakh / crore)']],
        'timezone' => ['label' => 'Timezone', 'type' => 'string', 'default' => 'Asia/Karachi'],
    ],
    'payroll' => [
        'working_days' => ['label' => 'Default working days per month', 'type' => 'days', 'default' => '26',
            'help' => 'Used by the "Fixed working days" method: daily salary = base / working days.'],
        'salary_calculation_method' => ['label' => 'Salary calculation method', 'type' => 'select', 'default' => 'fixed_days',
            'options' => [
                'fixed_days' => 'Fixed working days (setting above)',
                'actual_working_days' => 'Actual working days in month (excl. weekends & holidays)',
                'calendar_days' => 'Calendar days in month',
            ]],
        'deduction_base' => ['label' => 'Daily salary based on', 'type' => 'select', 'default' => 'basic',
            'options' => ['basic' => 'Basic salary', 'basic_allowances' => 'Basic salary + fixed allowances']],
        'net_rounding' => ['label' => 'Net salary rounding', 'type' => 'select', 'default' => 'none',
            'options' => ['none' => 'Exact (to the paisa)', 'rupee' => 'Round to nearest whole unit', 'ten' => 'Round to nearest 10']],
        'unmarked_attendance' => ['label' => 'Working days with no attendance record', 'type' => 'select', 'default' => 'present',
            'options' => ['present' => 'Treat as present (warn in review)', 'absent' => 'Treat as absent (deduct)']],
        'prorate_joining' => ['label' => 'Deduct working days before joining / after exit', 'type' => 'bool', 'default' => '1'],
    ],
    'attendance' => [
        'work_start_time' => ['label' => 'Work start time', 'type' => 'time', 'default' => '09:00'],
        'work_end_time' => ['label' => 'Work end time', 'type' => 'time', 'default' => '18:00'],
        'grace_minutes' => ['label' => 'Late grace period (minutes)', 'type' => 'int', 'default' => '15'],
        'weekend_days' => ['label' => 'Weekly off days', 'type' => 'weekdays', 'default' => '7',
            'help' => 'ISO weekday numbers: 1 = Monday … 7 = Sunday.'],
        'half_day_min_minutes' => ['label' => 'Minimum minutes for a full day (biometric)', 'type' => 'int', 'default' => '360',
            'help' => 'Worked time below this is recorded as Half Day Absent; below half of it as Absent.'],
        'late_deduction_enabled' => ['label' => 'Deduct for repeated late arrivals', 'type' => 'bool', 'default' => '0'],
        'lates_per_half_day' => ['label' => 'Late arrivals that equal a half-day deduction', 'type' => 'int', 'default' => '3'],
        'biometric_overrides_manual' => ['label' => 'Biometric data may overwrite manual entries', 'type' => 'bool', 'default' => '0'],
    ],
    'leave' => [
        'monthly_paid_leave' => ['label' => 'Monthly paid leave allocation (days)', 'type' => 'days', 'default' => '2'],
        'leave_carry_forward' => ['label' => 'Carry forward unused leave', 'type' => 'bool', 'default' => '0'],
        'max_carry_forward' => ['label' => 'Maximum days carried forward (0 = unlimited)', 'type' => 'days', 'default' => '0'],
    ],
    'email' => [
        'mail_driver' => ['label' => 'Mail transport', 'type' => 'select', 'default' => 'smtp',
            'options' => ['smtp' => 'SMTP (recommended)', 'mail' => 'PHP mail()', 'log' => 'Log only (testing — nothing is delivered)']],
        'smtp_host' => ['label' => 'SMTP host', 'type' => 'string', 'default' => '', 'env' => 'MAIL_HOST'],
        'smtp_port' => ['label' => 'SMTP port', 'type' => 'int', 'default' => '587', 'env' => 'MAIL_PORT'],
        'smtp_username' => ['label' => 'SMTP username', 'type' => 'string', 'default' => '', 'env' => 'MAIL_USERNAME'],
        'smtp_password' => ['label' => 'SMTP password', 'type' => 'password', 'default' => '', 'env' => 'MAIL_PASSWORD', 'encrypted' => true],
        'smtp_encryption' => ['label' => 'Encryption', 'type' => 'select', 'default' => 'tls', 'env' => 'MAIL_ENCRYPTION',
            'options' => ['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'None']],
        'mail_from_address' => ['label' => 'From email', 'type' => 'email', 'default' => '', 'env' => 'MAIL_FROM_ADDRESS'],
        'mail_from_name' => ['label' => 'From name', 'type' => 'string', 'default' => 'Crew Innovations HR', 'env' => 'MAIL_FROM_NAME'],
        'email_batch_size' => ['label' => 'Emails per batch', 'type' => 'int', 'default' => '5'],
        'payslip_email_subject' => ['label' => 'Payslip email subject', 'type' => 'string',
            'default' => 'Salary Slip - {{employee_name}} - {{payroll_month}}'],
        'payslip_email_body' => ['label' => 'Payslip email body', 'type' => 'text',
            'default' => "Dear {{employee_name}},\n\nPlease find attached your salary slip for {{payroll_month}}.\n\nThe attached document contains your salary, attendance, leave and deduction details for the payroll period.\n\nIf you have any questions regarding your salary or attendance, please contact HR.\n\nRegards,\nHR Department\n{{company_name}}"],
    ],
    'portal' => [
        'employee_portal_enabled' => ['label' => 'Enable employee self-service portal', 'type' => 'bool', 'default' => '0'],
        'invite_new_employees' => ['label' => 'Create a portal login and email an invitation when an employee is added', 'type' => 'bool', 'default' => '1'],
        'leave_requests_enabled' => ['label' => 'Employees can request leave from the portal', 'type' => 'bool', 'default' => '1'],
    ],
    'sign_in' => [
        'web_attendance_enabled' => ['label' => 'Employees sign in for attendance from the portal', 'type' => 'bool', 'default' => '1'],
        'office_ips' => ['label' => 'Office network IP addresses (one per line)', 'type' => 'iplist', 'default' => '',
            'help' => 'Sign-in is only accepted from these public IP addresses (your office Wi-Fi). Ranges like 203.0.113.0/24 are allowed. Leave empty to allow any network (not recommended).'],
        'face_verification_enabled' => ['label' => 'Require a live selfie that matches the employee\'s enrolled face', 'type' => 'bool', 'default' => '1'],
        'face_match_threshold' => ['label' => 'Face match strictness (distance)', 'type' => 'select', 'default' => '0.50',
            'options' => ['0.40' => 'Strict (0.40)', '0.45' => 'High (0.45)', '0.50' => 'Balanced (0.50, recommended)', '0.55' => 'Relaxed (0.55)']],
        'late_notice_leave_type' => ['label' => 'Leave type used when a late arrival was notified in advance', 'type' => 'string', 'default' => 'CL',
            'help' => 'Leave type code. A notified late arrival becomes a paid Half Day Leave from this type (uses 0.5 of the balance).'],
        'auto_absent_enabled' => ['label' => 'Automatically mark Absent when an employee does not sign in', 'type' => 'bool', 'default' => '1',
            'help' => 'Runs after the work end time for employees whose attendance source is "Portal sign-in". Days with a pending leave request are skipped until HR decides.'],
    ],
];
