<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\TaxService;
use App\Support\Period;

/** Pakistan salaried income tax on payslips (v1.13). */
final class IncomeTaxTest extends DatabaseTestCase
{
    private function tax(): TaxService
    {
        return App::get(TaxService::class);
    }

    public function testAnnualTaxFollowsTheSlabs(): void
    {
        $t = $this->tax();
        // default TY2026 slabs
        $this->assertSame(0.0, $t->annualTax(600000), 'up to 600k = 0');
        $this->assertSame(3600.0, $t->annualTax(960000), '1% of 360k over 600k');
        $this->assertSame(6000.0, $t->annualTax(1200000), 'top of the 1% band');
        $this->assertSame(72000.0, $t->annualTax(1800000), '6000 + 11% of 600k');
        $this->assertSame(116000.0, $t->annualTax(2200000));
        // top band: 616000 + 35% over 4.1m
        $this->assertSame(616000.0 + 0.35 * 900000, $t->annualTax(5000000));
        $this->assertSame(50000.0 * 12.0, $this->exemptMonthly(), 'tax starts above 50k/month');
    }

    private function exemptMonthly(): float
    {
        return $this->tax()->exemptAnnual();
    }

    public function testMonthlyTaxAndEnableToggle(): void
    {
        $t = $this->tax();
        App::settings()->set('income_tax_enabled', '0');
        $this->assertSame(0, $t->monthlyTaxMinor(8000000), 'off = no tax');
        App::settings()->set('income_tax_enabled', '1');
        // 80,000/month -> 960,000/yr -> 3,600/yr -> 300/month = 30000 paisa
        $this->assertSame(30000, $t->monthlyTaxMinor(8000000));
        // 50,000/month -> no tax
        $this->assertSame(0, $t->monthlyTaxMinor(5000000));
    }

    public function testPayslipGetsAnIncomeTaxLineWhenEnabled(): void
    {
        $this->createAdmin();
        App::settings()->set('income_tax_enabled', '1');
        App::settings()->set('weekend_days', '7');
        $id = $this->createEmployee('Taxed Person', '150000', '2025-01-01'); // 150k/month
        $this->allPresent([$id], '2026-03');
        $run = App::get(\App\Services\PayrollService::class)->calculate(Period::fromString('2026-03'), 1)['run'];
        $item = $this->db->fetch('SELECT * FROM payroll_items WHERE employee_id = :e AND payroll_run_id = :r', ['e' => $id, 'r' => $run['id']]);
        // 150k/month -> 1.8m/yr -> 72,000/yr -> 6,000/month
        $this->assertSame('6000.00', $item['income_tax']);
        $line = $this->db->fetch("SELECT * FROM payroll_item_lines WHERE payroll_item_id = :i AND type = 'income_tax'", ['i' => $item['id']]);
        $this->assertNotNull($line);
        $this->assertSame('Income Tax', $line['label']);
        $this->assertSame('auto', $line['source_type']);

        // a low earner (40k) pays none
        $low = $this->createEmployee('Low Earner', '40000', '2025-01-01');
        $this->allPresent([$low], '2026-03');
        App::get(\App\Services\PayrollService::class)->calculate(Period::fromString('2026-03'), 1);
        $lowItem = $this->db->fetch("SELECT income_tax FROM payroll_items WHERE employee_id = :e ORDER BY id DESC LIMIT 1", ['e' => $low]);
        $this->assertSame('0.00', $lowItem['income_tax']);
    }

    public function testEditedSlabsChangeTheTax(): void
    {
        $t = $this->tax();
        App::settings()->set('income_tax_enabled', '1');
        // flat 10% over 500k/year
        App::settings()->set('income_tax_slabs', "500000 0\nmax 10");
        $this->assertSame(50000.0, $t->annualTax(1000000), '10% of 500k over 500k');
        $this->assertSame(0, $t->monthlyTaxMinor(4000000), '480k/yr below 500k = 0');
    }
}
