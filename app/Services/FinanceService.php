<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Support\Period;

/**
 * The money dashboard: incoming vs outgoing for a month (in the base currency), a per-currency
 * breakdown of what came in, outstanding receivables, and the payroll cost for the month so the
 * finance picture is connected to payroll.
 */
class FinanceService
{
    private function currency(): CurrencyService
    {
        return App::get(CurrencyService::class);
    }

    /** @return array<string,mixed> */
    public function monthlySummary(Period $period): array
    {
        $db = App::db();
        $start = $period->start()->format('Y-m-d');
        $end = $period->end()->format('Y-m-d');
        $base = $this->currency()->base();

        $incoming = (float) $db->fetchValue("SELECT COALESCE(SUM(base_amount),0) FROM payments WHERE direction = 'in' AND paid_on BETWEEN :s AND :e", ['s' => $start, 'e' => $end]);
        $outgoing = (float) $db->fetchValue("SELECT COALESCE(SUM(base_amount),0) FROM payments WHERE direction = 'out' AND paid_on BETWEEN :s AND :e", ['s' => $start, 'e' => $end]);
        $payroll = $this->payrollCost($period);

        $byCurrencyIn = $db->fetchAll(
            "SELECT currency, COALESCE(SUM(amount),0) AS amount, COALESCE(SUM(base_amount),0) AS base_amount, COUNT(*) AS n
             FROM payments WHERE direction = 'in' AND paid_on BETWEEN :s AND :e GROUP BY currency ORDER BY base_amount DESC",
            ['s' => $start, 'e' => $end]
        );
        $byCounter = $db->fetchAll(
            "SELECT COALESCE(NULLIF(counter,''),'—') AS counter, COALESCE(SUM(base_amount),0) AS base_amount, COUNT(*) AS n
             FROM payments WHERE direction = 'in' AND paid_on BETWEEN :s AND :e GROUP BY counter ORDER BY base_amount DESC",
            ['s' => $start, 'e' => $end]
        );

        return [
            'base' => $base,
            'period' => $period->key(),
            'incoming' => round($incoming, 2),
            'outgoing' => round($outgoing, 2),
            'payroll' => round($payroll, 2),
            'net' => round($incoming - $outgoing - $payroll, 2),
            'by_currency_in' => $byCurrencyIn,
            'by_counter' => $byCounter,
            'outstanding' => $this->outstandingReceivables(),
        ];
    }

    /** Finalised payroll net for the month (in the base currency), 0 if none. */
    public function payrollCost(Period $period): float
    {
        $runId = App::db()->fetchValue('SELECT id FROM payroll_runs WHERE period = :p ORDER BY id DESC LIMIT 1', ['p' => $period->key()]);
        if ($runId === null) {
            return 0.0;
        }
        return (float) App::db()->fetchValue('SELECT COALESCE(SUM(net_salary),0) FROM payroll_items WHERE payroll_run_id = :r', ['r' => (int) $runId]);
    }

    /** Sum of unpaid invoice balances, converted to the base currency. */
    public function outstandingReceivables(): float
    {
        $rows = App::db()->fetchAll(
            "SELECT currency, COALESCE(SUM(total - amount_paid),0) AS due FROM invoices
             WHERE deleted_at IS NULL AND status IN ('sent','partial') GROUP BY currency"
        );
        $total = 0.0;
        foreach ($rows as $r) {
            $rate = $this->currency()->rateToBase((string) $r['currency']) ?? 1.0;
            $total += (float) $r['due'] * $rate;
        }
        return round($total, 2);
    }

    /** Last N months of incoming vs outgoing (base currency), oldest first, for a mini trend. */
    public function trend(int $months = 6): array
    {
        $out = [];
        $p = Period::current();
        $list = [];
        for ($i = 0; $i < $months; $i++) {
            $list[] = $p;
            $p = $p->previous();
        }
        foreach (array_reverse($list) as $period) {
            $s = $period->start()->format('Y-m-d');
            $e = $period->end()->format('Y-m-d');
            $out[] = [
                'period' => $period->key(),
                'incoming' => (float) App::db()->fetchValue("SELECT COALESCE(SUM(base_amount),0) FROM payments WHERE direction='in' AND paid_on BETWEEN :s AND :e", ['s' => $s, 'e' => $e]),
                'outgoing' => (float) App::db()->fetchValue("SELECT COALESCE(SUM(base_amount),0) FROM payments WHERE direction='out' AND paid_on BETWEEN :s AND :e", ['s' => $s, 'e' => $e]),
            ];
        }
        return $out;
    }
}
