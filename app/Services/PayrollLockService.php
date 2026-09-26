<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Exceptions\PayrollLockedException;
use App\Support\Period;

/**
 * Guards finalized payroll periods: attendance, leave, adjustments and advance
 * changes for a locked month are refused until the payroll is reopened by an
 * authorised user (payroll.reopen), which is audited.
 */
class PayrollLockService
{
    public const LOCKED_STATUSES = ['finalized', 'paid', 'emailed'];

    public function isLocked(Period|string $period): bool
    {
        $status = App::db()->fetchValue('SELECT status FROM payroll_runs WHERE period = :p', ['p' => (string) $period]);
        return in_array($status, self::LOCKED_STATUSES, true);
    }

    public function assertUnlocked(Period|string $period, ?string $message = null): void
    {
        if ($this->isLocked($period)) {
            throw new PayrollLockedException((string) $period, $message ?? '');
        }
    }

    /**
     * Inputs of an open (not finalized) payroll changed: flag it for
     * recalculation and send reviewed/approved runs back to "calculated".
     * $period = one month; $fromPeriod = that month and every later one.
     */
    public function markDirty(?string $period = null, ?string $fromPeriod = null): void
    {
        $where = "status IN ('draft','calculated','reviewed','approved')";
        $params = [];
        if ($period !== null) {
            $where .= ' AND period = :p';
            $params['p'] = $period;
        } elseif ($fromPeriod !== null) {
            $where .= ' AND period >= :p';
            $params['p'] = $fromPeriod;
        }
        App::db()->query(
            "UPDATE payroll_runs SET needs_recalculation = 1,
                status = IF(status IN ('reviewed','approved'), 'calculated', status),
                reviewed_at = NULL, reviewed_by = NULL, approved_at = NULL, approved_by = NULL
             WHERE $where",
            $params
        );
    }

    public function assertDateUnlocked(string $date): void
    {
        $this->assertUnlocked(Period::fromDate($date));
    }
}
