<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\BusinessRuleException;
use App\Core\ValidationException;
use App\Services\ReimbursementService;

/**
 * Out-of-pocket reimbursements: an allowed employee logs a spend, HR approves it
 * (it becomes owed), HR marks it paid (owed clears).
 */
final class ReimbursementTest extends DatabaseTestCase
{
    private function svc(): ReimbursementService
    {
        return App::get(ReimbursementService::class);
    }

    private function allowedEmployee(string $name = 'Tea Buyer'): int
    {
        return $this->createEmployee($name, '40000', '2025-01-01', ['reimbursement_access' => 1]);
    }

    public function testOnlyAllowedEmployeesCanSubmit(): void
    {
        $this->createAdmin();
        $notAllowed = $this->createEmployee('Regular Staff');
        $this->assertFalse($this->svc()->hasAccess($notAllowed));
        $this->expectException(BusinessRuleException::class);
        $this->svc()->submit($notAllowed, ['spent_on' => date('Y-m-d'), 'amount' => '500', 'category' => 'tea'], null);
    }

    public function testSubmitCreatesPendingAndOwesNothingYet(): void
    {
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $claim = $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '500', 'category' => 'tea', 'note' => 'Team tea'], null);
        $this->assertSame('pending', $claim['status']);
        $this->assertSame('tea', $claim['category']);
        $this->assertSame('Team tea', $claim['note']);
        $this->assertEqualsWithDelta(500.0, (float) $claim['amount'], 0.001);
        $this->assertSame(0.0, $this->svc()->owedForEmployee($emp));
        $this->assertSame(1, $this->svc()->pendingCount());
    }

    public function testApproveMakesItOwedOnBothTotals(): void
    {
        $admin = $this->createAdmin();
        $emp = $this->allowedEmployee();
        $id = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '750', 'category' => 'food'], null)['id'];
        $this->svc()->approve($id, $admin);
        $this->assertSame('approved', $this->svc()->claim($id)['status']);
        $this->assertEqualsWithDelta(750.0, $this->svc()->owedForEmployee($emp), 0.001);
        $this->assertEqualsWithDelta(750.0, $this->svc()->owedTotal(), 0.001);
        $byEmp = $this->svc()->owedByEmployee();
        $this->assertCount(1, $byEmp);
        $this->assertSame($emp, (int) $byEmp[0]['employee_id']);
        $this->assertEqualsWithDelta(750.0, (float) $byEmp[0]['owed'], 0.001);
    }

    public function testMarkPaidClearsWhatIsOwed(): void
    {
        $admin = $this->createAdmin();
        $emp = $this->allowedEmployee();
        $id = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '300', 'category' => 'tea'], null)['id'];
        $this->svc()->approve($id, $admin);
        $this->svc()->markPaid($id, $admin);
        $claim = $this->svc()->claim($id);
        $this->assertSame('paid', $claim['status']);
        $this->assertNotNull($claim['paid_at']);
        $this->assertSame(0.0, $this->svc()->owedForEmployee($emp));
        $this->assertSame(0.0, $this->svc()->owedTotal());
        $this->assertSame([], $this->svc()->owedByEmployee());
    }

    public function testCannotPayBeforeApproval(): void
    {
        $admin = $this->createAdmin();
        $emp = $this->allowedEmployee();
        $id = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '300', 'category' => 'tea'], null)['id'];
        $this->expectException(BusinessRuleException::class);
        $this->svc()->markPaid($id, $admin);
    }

    public function testRejectDoesNotCountAsOwed(): void
    {
        $admin = $this->createAdmin();
        $emp = $this->allowedEmployee();
        $id = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '900', 'category' => 'other'], null)['id'];
        $this->svc()->reject($id, $admin, 'No receipt and not approved');
        $claim = $this->svc()->claim($id);
        $this->assertSame('rejected', $claim['status']);
        $this->assertSame('No receipt and not approved', $claim['review_note']);
        $this->assertSame(0.0, $this->svc()->owedForEmployee($emp));
    }

    public function testCannotApproveTwice(): void
    {
        $admin = $this->createAdmin();
        $emp = $this->allowedEmployee();
        $id = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '120', 'category' => 'tea'], null)['id'];
        $this->svc()->approve($id, $admin);
        $this->expectException(BusinessRuleException::class);
        $this->svc()->approve($id, $admin);
    }

    public function testEmployeeCancelsOwnPendingOnly(): void
    {
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $other = $this->allowedEmployee('Other BD');
        $id = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '200', 'category' => 'tea'], null)['id'];

        // someone else cannot cancel it
        try {
            $this->svc()->cancel($id, $other);
            $this->fail('Expected a BusinessRuleException cancelling another employee\'s claim.');
        } catch (BusinessRuleException) {
        }

        $this->svc()->cancel($id, $emp);
        $this->assertSame('cancelled', $this->svc()->claim($id)['status']);
    }

    public function testCannotCancelAfterApproval(): void
    {
        $admin = $this->createAdmin();
        $emp = $this->allowedEmployee();
        $id = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '200', 'category' => 'tea'], null)['id'];
        $this->svc()->approve($id, $admin);
        $this->expectException(BusinessRuleException::class);
        $this->svc()->cancel($id, $emp);
    }

    public function testFutureDateRejected(): void
    {
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $this->expectException(ValidationException::class);
        $this->svc()->submit($emp, ['spent_on' => date('Y-m-d', strtotime('+2 days')), 'amount' => '100', 'category' => 'tea'], null);
    }

    public function testVeryOldExpenseRejected(): void
    {
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $this->expectException(ValidationException::class);
        $this->svc()->submit($emp, ['spent_on' => date('Y-m-d', strtotime('-200 days')), 'amount' => '100', 'category' => 'tea'], null);
    }

    public function testUnknownCategoryFallsBackToOther(): void
    {
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $claim = $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '100', 'category' => 'bananas'], null);
        $this->assertSame('other', $claim['category']);
    }

    public function testOptionalReceiptIsStoredAndServable(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD not available.');
        }
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $tmp = tempnam(sys_get_temp_dir(), 'rcpt') . '.png';
        $img = imagecreatetruecolor(12, 12);
        imagepng($img, $tmp);
        imagedestroy($img);
        $file = ['name' => 'bill.png', 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];

        $claim = $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '450', 'category' => 'food'], null, $file);
        $this->assertNotEmpty($claim['receipt_path']);
        $this->assertSame('bill.png', $claim['receipt_name']);
        $this->assertMatchesRegularExpression('#^\d+/[a-f0-9]{32}\.(png|jpg|webp)$#', (string) $claim['receipt_path']);
        $this->assertNotNull($this->svc()->receiptPath($claim));
    }

    public function testReceiptIsOptional(): void
    {
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $claim = $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '80', 'category' => 'tea'], null, null);
        $this->assertNull($claim['receipt_path']);
        $this->assertNull($this->svc()->receiptPath($claim));
    }

    public function testNonImageNonPdfReceiptRejected(): void
    {
        $this->createAdmin();
        $emp = $this->allowedEmployee();
        $tmp = tempnam(sys_get_temp_dir(), 'rcpt') . '.txt';
        file_put_contents($tmp, 'not a receipt');
        $file = ['name' => 'notes.txt', 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
        try {
            $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '80', 'category' => 'tea'], null, $file);
            $this->fail('Expected a ValidationException for a non-image/PDF receipt.');
        } catch (ValidationException) {
        }
        // the bad upload must not have created a row
        $this->assertSame(0, $this->svc()->pendingCount());
        @unlink($tmp);
    }

    public function testQueueAndCountsByStatus(): void
    {
        $admin = $this->createAdmin();
        $emp = $this->allowedEmployee();
        $a = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '100', 'category' => 'tea'], null)['id'];
        $b = (int) $this->svc()->submit($emp, ['spent_on' => date('Y-m-d'), 'amount' => '200', 'category' => 'food'], null)['id'];
        $this->svc()->approve($a, $admin);
        $this->assertCount(1, $this->svc()->queue('pending'));
        $this->assertCount(1, $this->svc()->queue('approved'));
        $this->assertCount(2, $this->svc()->queue('all'));
        $counts = $this->svc()->counts();
        $this->assertSame(1, $counts['pending'] ?? 0);
        $this->assertSame(1, $counts['approved'] ?? 0);
        $this->assertSame($b, (int) $this->svc()->queue('pending')[0]['id']);
    }
}
