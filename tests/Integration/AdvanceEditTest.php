<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\AdvanceService;
use App\Support\Money;

/** Fixing mistakes: edit an advance, correct or delete a manual repayment. */
final class AdvanceEditTest extends DatabaseTestCase
{
    public function testCorrectRepaymentAndEditAdvance(): void
    {
        $this->createAdmin();
        $emp = $this->createEmployee('Advance Fix', '50000', '2026-08-01');
        $svc = App::get(AdvanceService::class);
        $id = $svc->create(['employee_id' => $emp, 'amount' => '6000', 'advance_date' => '2026-10-05', 'payment_method' => 'cash', 'settlement_start' => '2026-11'], null);
        $svc->settle($id, Money::toMinor('5000'), '2026-10', 'manual', null, null, 'Received');
        $sid = (int) $this->db->fetchValue('SELECT id FROM advance_settlements WHERE advance_id = :a', ['a' => $id]);

        $svc->updateSettlement($sid, Money::toMinor('1000'), 'Received', null);
        $a = $svc->find($id);
        $this->assertSame('5000.00', $a['remaining']);

        // full repayment closes it, editing it down re-opens
        $svc->updateSettlement($sid, Money::toMinor('6000'), 'All', null);
        $this->assertSame('settled', $svc->find($id)['status']);
        $svc->updateSettlement($sid, Money::toMinor('1000'), 'Received', null);
        $this->assertSame('active', $svc->find($id)['status']);

        $svc->update($id, ['amount' => '8000', 'advance_date' => '2026-10-05', 'payment_method' => 'cash', 'settlement_start' => '2026-11', 'reason' => 'For Bike'], null);
        $this->assertSame('7000.00', $svc->find($id)['remaining']);
        try {
            $svc->update($id, ['amount' => '500', 'advance_date' => '2026-10-05', 'payment_method' => 'cash', 'settlement_start' => '2026-11'], null);
            $this->fail('amount below what is repaid');
        } catch (\App\Exceptions\BusinessRuleException) {
        }

        $svc->deleteSettlement($sid, null);
        $this->assertSame('8000.00', $svc->find($id)['remaining']);
    }
}
