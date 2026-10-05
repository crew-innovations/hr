<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\AllowanceService;
use App\Services\PayrollService;
use App\Services\SalaryService;
use App\Services\TaxService;
use App\Support\Period;

/** Medical allowance tax exemption: exempt up to 10% of basic (v1.13.2). */
final class MedicalTaxTest extends DatabaseTestCase
{
    private function giveAllowance(int $employeeId, int $typeId, string $amount): void
    {
        $salaries = App::get(SalaryService::class);
        $latest = $salaries->latest($employeeId);
        $lines = [['allowance_type_id' => $typeId, 'amount' => $amount, 'requires_receipt' => 0]];
        $salaries->change($employeeId, ['basic_salary' => $latest['basic_salary']], '2025-01-01', 'Medical', 1, $lines, ['change_type' => 'revision']);
    }

    public function testMedicalAllowanceIsExemptUpToTenPercentOfBasic(): void
    {
        $this->createAdmin();
        App::settings()->set('weekend_days', '7');
        App::settings()->set('income_tax_enabled', '1');
        App::settings()->set('income_tax_base', 'gross');
        App::settings()->set('income_tax_medical_percent', '10');
        // flat 1% over 500k/year so the numbers are easy to read
        App::settings()->set('income_tax_slabs', "500000 0\nmax 1");

        $allow = App::get(AllowanceService::class);
        $medId = $allow->saveType(['name' => 'Medical Allowance', 'code' => 'MED', 'tax_exempt_medical' => '1'], null, 1);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT tax_exempt_medical FROM allowance_types WHERE id = :id', ['id' => $medId]));

        // Basic 45,000 + Medical 5,000. Exempt = 10% of 45,000 = 4,500. Taxable medical = 500.
        $id = $this->createEmployee('Medical Person', '45000', '2025-01-01');
        $this->giveAllowance($id, $medId, '5000');

        // taxable monthly = 45,000 + 500 = 45,500 -> yearly 546,000 -> 1% of 46,000 = 460/yr -> ~38.33/month
        $monthlyTaxMinor = App::get(TaxService::class)->monthlyTaxMinor(4550000);
        $this->assertSame((int) round(460.0 / 12 * 100), $monthlyTaxMinor);

        $this->allPresent([$id], '2026-03');
        App::get(PayrollService::class)->calculate(Period::fromString('2026-03'), 1);
        $item = $this->db->fetch("SELECT income_tax FROM payroll_items WHERE employee_id = :e ORDER BY id DESC LIMIT 1", ['e' => $id]);
        // gross = 50,000; exempt medical 4,500 -> taxable 45,500 -> same as above
        $this->assertSame(number_format(460.0 / 12, 2, '.', ''), $item['income_tax']);

        // without the medical allowance, full gross is taxed
        $plain = $this->createEmployee('No Medical', '45000', '2025-01-01');
        $this->giveAllowance($plain, $medId, '0'); // no medical
        $this->allPresent([$plain], '2026-03');
        App::get(PayrollService::class)->calculate(Period::fromString('2026-03'), 1);
        $plainItem = $this->db->fetch("SELECT income_tax FROM payroll_items WHERE employee_id = :e ORDER BY id DESC LIMIT 1", ['e' => $plain]);
        // 45,000/month -> 540,000/yr -> 1% of 40,000 = 400/yr
        $this->assertSame(number_format(400.0 / 12, 2, '.', ''), $plainItem['income_tax']);
    }

    public function testFullyExemptWhenMedicalWithinTenPercent(): void
    {
        $this->createAdmin();
        App::settings()->set('weekend_days', '7');
        App::settings()->set('income_tax_enabled', '1');
        App::settings()->set('income_tax_slabs', "0 5"); // flat 5% on everything
        App::settings()->set('income_tax_medical_percent', '10');
        $medId = App::get(AllowanceService::class)->saveType(['name' => 'Medical', 'code' => 'MED2', 'tax_exempt_medical' => '1'], null, 1);
        // Basic 100k, medical 8k (< 10% = 10k) -> all medical exempt, tax only on 100k
        $id = $this->createEmployee('Within Limit', '100000', '2025-01-01');
        $this->giveAllowance($id, $medId, '8000');
        $this->assertSame(App::get(TaxService::class)->monthlyTaxMinor(10000000), App::get(TaxService::class)->monthlyTaxMinor(10000000));
        $this->allPresent([$id], '2026-03');
        App::get(PayrollService::class)->calculate(Period::fromString('2026-03'), 1);
        $item = $this->db->fetch("SELECT income_tax FROM payroll_items WHERE employee_id = :e ORDER BY id DESC LIMIT 1", ['e' => $id]);
        // taxable = 108,000 gross - 8,000 exempt = 100,000 -> 5% = 5,000/month
        $this->assertSame('5000.00', $item['income_tax']);
    }
}
