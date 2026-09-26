<?php

declare(strict_types=1);

use App\Core\App;
use App\Models\AttendanceStatus as S;
use App\Services\AttendanceService;
use App\Services\CalendarService;
use App\Services\EmployeeService;
use App\Support\Period;

/**
 * Development / demo data. Includes the reference payslip test case:
 * Usama Asghar, SEO Expert, Rs. 40,000, 26 working days, 2 paid + 2 unpaid
 * leave in August 2026 -> deduction Rs. 3,076.92, net Rs. 36,923.08.
 *
 * NEVER run on the production database: php bin/console seed:demo
 */
return static function (): void {
    $db = App::db();
    if ($db->fetchValue("SELECT id FROM employees WHERE employee_code = 'CI-0001'")) {
        echo "Demo data already present.\n";
        return;
    }
    $dept = fn (string $name) => (int) $db->fetchValue('SELECT id FROM departments WHERE name = :n', ['n' => $name]);
    $employees = App::get(EmployeeService::class);
    $base = [
        'gender' => 'male', 'employment_type' => 'full_time', 'status' => 'active', 'payment_method' => 'bank_transfer',
        'attendance_provider' => 'manual', 'joining_date' => '2025-01-01',
    ];
    $people = [
        ['CI-0001', 'Usama Asghar', 'usama.asghar@crewinnovations.tech', 'Organic Growth Development', 'SEO Expert', '40000', 'UBL', 'PK36UNIL0109000212348741', '102'],
        ['CI-0002', 'Ayesha Khan', 'ayesha.khan@crewinnovations.tech', 'Development', 'Senior PHP Developer', '120000', 'Meezan Bank', 'PK24MEZN0001230104567892', '103'],
        ['CI-0003', 'Hamza Ali', 'hamza.ali@crewinnovations.tech', 'Design', 'UI/UX Designer', '75000', 'HBL', 'PK11HABB0012345678901234', '104'],
        ['CI-0004', 'Fatima Noor', 'fatima.noor@crewinnovations.tech', 'HR', 'HR Executive', '65000', 'Allied Bank', 'PK55ABPA0010012345670019', '105'],
        ['CI-0005', 'Bilal Ahmed', 'bilal.ahmed@crewinnovations.tech', 'Sales', 'Business Developer', '55000', null, null, '106'],
    ];
    $ids = [];
    foreach ($people as [$code, $name, $email, $department, $designation, $salary, $bank, $iban, $bio]) {
        $ids[$code] = $employees->create($base + [
            'employee_code' => $code, 'full_name' => $name, 'email' => $email, 'department_id' => $dept($department),
            'designation' => $designation, 'bank_name' => $bank, 'iban' => $iban, 'biometric_id' => $bio,
            'payment_method' => $bank ? 'bank_transfer' : 'cash', 'phone' => '0300-1234567',
        ], ['basic_salary' => $salary, 'allowances' => '0', 'bonus' => '0', 'commission' => '0', 'other_earnings' => '0', 'effective_from' => '2025-01-01'], null);
    }

    // August 2026: everyone present on working days, with the reference leave pattern for Usama.
    $attendance = App::get(AttendanceService::class);
    $calendar = App::get(CalendarService::class);
    $period = Period::fromString('2026-08');
    $attendance->bulkMark(array_values($ids), $period->dates(), S::PRESENT, null, false, null);
    // Usama: 4 full-day leaves (2 paid from balance, 2 unpaid)
    $leaveDays = array_slice($calendar->workingDates($period), 5, 4);
    foreach ($leaveDays as $day) {
        $attendance->mark($ids['CI-0001'], $day, S::LEAVE, null, ['remarks' => 'Demo leave']);
    }
    // Ayesha: one half-day leave, Hamza: one half-day absent
    $attendance->mark($ids['CI-0002'], $calendar->workingDates($period)[10], S::HALF_DAY_LEAVE);
    $attendance->mark($ids['CI-0003'], $calendar->workingDates($period)[12], S::HALF_DAY_ABSENT);

    // September 2026 (current month) up to yesterday
    $sept = Period::fromString('2026-09');
    $dates = array_values(array_filter($sept->dates(), fn ($d) => $d < date('Y-m-d')));
    if ($dates) {
        $attendance->bulkMark(array_values($ids), $dates, S::PRESENT, null, false, null);
    }

    // A salary advance for Bilal settled in two installments from September
    App::get(\App\Services\AdvanceService::class)->create([
        'employee_id' => $ids['CI-0005'], 'amount' => '20000', 'advance_date' => '2026-08-20', 'reason' => 'Medical expense',
        'payment_method' => 'cash', 'settlement_start' => '2026-09', 'installment_amount' => '10000',
    ], null);
    echo "Demo data created.\n";
};
