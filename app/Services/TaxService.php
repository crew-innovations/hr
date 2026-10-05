<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Pakistan-style salaried income tax (progressive annual slabs). Tax is worked out on the
 * yearly salary and divided across 12 months for the payslip. Slabs are editable in Settings,
 * so when the rates change in the budget each July you just update the numbers. All amounts in
 * minor units (paisa) where noted.
 */
final class TaxService
{
    public function enabled(): bool
    {
        return App::get(SettingsService::class)->bool('income_tax_enabled');
    }

    /** 'gross' = taxed on gross earnings; 'basic' = on basic + fixed allowances. */
    public function base(): string
    {
        return App::get(SettingsService::class)->get('income_tax_base', 'gross') === 'basic' ? 'basic' : 'gross';
    }

    /**
     * Parses the slab text into marginal bands. Each line: "<yearly upper limit> <rate %>",
     * with 0 (or "max"/"above") as the limit for the top, open-ended band. Lines are sorted by limit.
     * @return list<array{upto:?float,rate:float}> upto in rupees (null for the open-ended top band)
     */
    public function slabs(?string $text = null): array
    {
        $text ??= (string) App::get(SettingsService::class)->get('income_tax_slabs', self::DEFAULT_SLABS);
        $bands = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = preg_split('/[\s,]+/', $line) ?: [];
            if (count($parts) < 2) {
                continue;
            }
            $limitRaw = strtolower($parts[0]);
            $upto = in_array($limitRaw, ['0', 'max', 'above', 'inf', 'infinity'], true) ? null : (float) preg_replace('/[^0-9.]/', '', $parts[0]);
            $rate = (float) preg_replace('/[^0-9.]/', '', $parts[1]);
            if ($upto !== null && $upto <= 0) {
                continue;
            }
            $bands[] = ['upto' => $upto, 'rate' => $rate];
        }
        // open-ended band (null) always sorts last
        usort($bands, fn ($a, $b) => ($a['upto'] ?? INF) <=> ($b['upto'] ?? INF));
        return $bands;
    }

    /** Annual tax (rupees) for a yearly taxable income (rupees), by progressive bands. */
    public function annualTax(float $annualIncome, ?array $slabs = null): float
    {
        $slabs ??= $this->slabs();
        $tax = 0.0;
        $lower = 0.0;
        foreach ($slabs as $band) {
            if ($annualIncome <= $lower) {
                break;
            }
            $bandTop = $band['upto'] === null ? $annualIncome : min($annualIncome, $band['upto']);
            $tax += max(0.0, $bandTop - $lower) * $band['rate'] / 100;
            if ($band['upto'] === null) { break; }
            $lower = $band['upto'];
        }
        return round($tax, 2);
    }

    /** Monthly tax (minor units) for a monthly taxable salary (minor units). */
    public function monthlyTaxMinor(int $monthlySalaryMinor): int
    {
        if (!$this->enabled() || $monthlySalaryMinor <= 0) {
            return 0;
        }
        $annual = ($monthlySalaryMinor / 100) * 12;
        $monthly = $this->annualTax($annual) / 12;
        return (int) round($monthly * 100);
    }

    /** The yearly salary at which tax begins (rupees), for display. */
    public function exemptAnnual(): float
    {
        foreach ($this->slabs() as $band) {
            if ($band['rate'] > 0) {
                return 0.0; // first band already taxed
            }
            if ($band['upto'] !== null) {
                return $band['upto'];
            }
        }
        return 0.0;
    }

    public const DEFAULT_SLABS = "# Yearly limit (PKR)   Rate %   —  Pakistan salaried slabs, tax year 2026\n"
        . "600000 0\n1200000 1\n2200000 11\n3200000 23\n4100000 30\nmax 35";
}
