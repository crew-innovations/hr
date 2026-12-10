<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Services\CurrencyService;
use App\Services\FinanceService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\TotpService;
use App\Support\Period;

final class FinanceModuleTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('base_currency', 'PKR');
        App::settings()->set('fx_auto', '0'); // never hit the network in tests
    }

    private function client(string $name = 'Acme Ltd', string $currency = 'USD'): int
    {
        return (int) $this->db->insert('clients', ['name' => $name, 'currency' => $currency]);
    }

    public function testCurrencyConversionUsesCachedOrManualRate(): void
    {
        $cur = App::get(CurrencyService::class);
        $this->assertSame(1.0, $cur->rateToBase('PKR'), 'base currency is 1:1');
        // a cached rate is used
        $this->db->insert('currency_rates', ['base' => 'PKR', 'quote' => 'USD', 'rate' => '280.00000000', 'as_of' => date('Y-m-d'), 'fetched_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(280.0, $cur->rateToBase('USD'));
        $this->assertSame(28000.0, $cur->toBase(100, 'USD'));
        // a hand-supplied rate wins
        $this->assertSame(30000.0, $cur->toBase(100, 'USD', 300.0));
        // with auto off and no cache, the rate is unknown
        $this->assertNull($cur->rateToBase('EUR'));
    }

    public function testInvoiceTotalsNumberingAndStatus(): void
    {
        $c = $this->client();
        $svc = App::get(InvoiceService::class);
        $inv = $svc->save(
            ['client_id' => $c, 'currency' => 'USD', 'issue_date' => '2026-11-01', 'tax_percent' => '10'],
            [['description' => 'Design', 'quantity' => 2, 'unit_price' => 100], ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 50]],
            null, 1
        );
        $this->assertSame('250.00', $inv['subtotal']);
        $this->assertSame('25.00', $inv['tax_amount']);
        $this->assertSame('275.00', $inv['total']);
        $this->assertSame('draft', $inv['status']);
        $this->assertStringContainsString('INV-', $inv['invoice_number']);

        // part payment -> partial, full -> paid
        $pay = App::get(PaymentService::class);
        $pay->record(['direction' => 'in', 'invoice_id' => $inv['id'], 'currency' => 'USD', 'amount' => '75', 'rate' => '280', 'paid_on' => '2026-11-05'], 1);
        $this->assertSame('partial', $this->db->fetchValue('SELECT status FROM invoices WHERE id = :id', ['id' => $inv['id']]));
        $pay->record(['direction' => 'in', 'invoice_id' => $inv['id'], 'currency' => 'USD', 'amount' => '200', 'rate' => '280', 'paid_on' => '2026-11-06'], 1);
        $row = $this->db->fetch('SELECT status, amount_paid FROM invoices WHERE id = :id', ['id' => $inv['id']]);
        $this->assertSame('paid', $row['status']);
        $this->assertSame('275.00', $row['amount_paid']);
    }

    public function testPartiallyPaidInvoiceStaysInOpenListForMorePayments(): void
    {
        $c = $this->client('Partial Co', 'AED');
        $svc = App::get(InvoiceService::class);
        $inv = $svc->save(
            ['client_id' => $c, 'currency' => 'AED', 'issue_date' => '2026-12-01'],
            [['description' => 'Work', 'quantity' => 1, 'unit_price' => 500]],
            null, 1
        );
        $svc->markSent($inv['id'], 1);
        // a part payment makes it 'partial'; it must remain selectable so the rest can be recorded
        App::get(PaymentService::class)->record(['direction' => 'in', 'invoice_id' => $inv['id'], 'currency' => 'AED', 'amount' => '200', 'paid_on' => '2026-12-02'], 1);
        $this->assertSame('partial', $this->db->fetchValue('SELECT status FROM invoices WHERE id = :id', ['id' => $inv['id']]));
        $open = $svc->list(['status' => 'open']);
        $ids = array_column($open, 'id');
        $this->assertContains((int) $inv['id'], array_map('intval', $ids), 'partial invoice stays in the open list');
        $row = null;
        foreach ($open as $o) {
            if ((int) $o['id'] === (int) $inv['id']) {
                $row = $o;
            }
        }
        $this->assertNotNull($row);
        $this->assertSame('300.00', number_format((float) $row['total'] - (float) $row['amount_paid'], 2, '.', ''), 'remaining balance is 300');
    }

    public function testInvoiceDiscountAppliesBeforeTax(): void
    {
        $c = $this->client('Disc Co', 'AED');
        $inv = App::get(InvoiceService::class)->save(
            ['client_id' => $c, 'currency' => 'AED', 'issue_date' => '2026-12-01', 'discount_amount' => '50', 'tax_percent' => '10'],
            [['description' => 'x', 'quantity' => 1, 'unit_price' => 1000]], null, 1
        );
        // subtotal 1000, less 50 discount = 950 taxable, +10% tax = 95, total 1045
        $this->assertSame('1000.00', $inv['subtotal']);
        $this->assertSame('50.00', $inv['discount_amount']);
        $this->assertSame('95.00', $inv['tax_amount']);
        $this->assertSame('1045.00', $inv['total']);
    }

    public function testInvoiceBillToAndBankDetailsAreEditablePerInvoice(): void
    {
        $c = $this->client('Acme', 'USD');
        $inv = App::get(InvoiceService::class)->save([
            'client_id' => $c, 'currency' => 'USD', 'issue_date' => '2026-11-01',
            'bill_to' => "Custom Client Name\n123 Some Street, Dubai",
            'bank_details' => "Account No: 999\nIBAN: XX00",
        ], [['description' => 'Work', 'quantity' => 1, 'unit_price' => 100]], null, 1);
        $found = App::get(InvoiceService::class)->find((int) $inv['id']);
        $this->assertStringContainsString('Custom Client Name', (string) $found['bill_to']);
        $this->assertStringContainsString('IBAN: XX00', (string) $found['bank_details']);
        // the PDF shows the overrides, not the client name
        $html = \App\Core\View::render('finance/invoice_pdf', ['invoice' => $found, 'company' => 'X', 'logo' => null,
            'bank' => (string) $found['bank_details'], 'base' => 'USD'], null);
        $this->assertStringContainsString('Custom Client Name', $html);
        $this->assertStringContainsString('Account No: 999', $html);
    }

    public function testPaymentCurrencyMustMatchInvoice(): void
    {
        $c = $this->client('Euro Co', 'EUR');
        $inv = App::get(InvoiceService::class)->save(['client_id' => $c, 'currency' => 'EUR', 'issue_date' => '2026-11-01'],
            [['description' => 'Work', 'quantity' => 1, 'unit_price' => 500]], null, 1);
        $this->expectException(ValidationException::class);
        App::get(PaymentService::class)->record(['direction' => 'in', 'invoice_id' => $inv['id'], 'currency' => 'USD', 'amount' => '500', 'rate' => '1', 'paid_on' => '2026-11-02'], 1);
    }

    public function testBaseAmountAndMonthlySummary(): void
    {
        $pay = App::get(PaymentService::class);
        // incoming is measured in AED: USD 100 @ 3.67 = AED 367; outgoing is PKR: 5000
        $pay->record(['direction' => 'in', 'currency' => 'USD', 'amount' => '100', 'rate' => '3.67', 'paid_on' => '2026-11-10', 'counter' => 'Lahore'], 1);
        $pay->record(['direction' => 'out', 'currency' => 'PKR', 'amount' => '5000', 'paid_on' => '2026-11-12', 'category' => 'rent'], 1);

        $summary = App::get(FinanceService::class)->monthlySummary(Period::fromString('2026-11'));
        $this->assertSame(367.0, $summary['incoming'], 'incoming totalled in AED');
        $this->assertSame('AED', $summary['incoming_currency']);
        $this->assertSame(5000.0, $summary['outgoing'], 'outgoing totalled in PKR');
        $this->assertSame('PKR', $summary['base']);
        $this->assertSame(0.0, $summary['payroll'], 'no payroll run this month');
        $this->assertArrayNotHasKey('net', $summary, 'incoming and outgoing are never netted');
        $this->assertSame('USD', $summary['by_currency_in'][0]['currency']);
    }

    public function testInvoicePdfRendersSample(): void
    {
        App::settings()->set('company_name', 'CREW INNOVATIONS');
        App::settings()->set('invoice_bank_details', "Account No: 019102225705\nIBAN: AE630330000019102225705\nAccount Holder: CREW INNOVATION TECHNOLOGIES DWC LLC\nBank: Mashreq Bank PSC");
        $c = (int) $this->db->insert('clients', ['name' => 'Abdul Rehman', 'currency' => 'AED']);
        $inv = App::get(InvoiceService::class)->save(
            ['client_id' => $c, 'currency' => 'AED', 'issue_date' => '2026-11-03', 'due_date' => '2026-11-07', 'payment_terms' => 'ACCOUNT'],
            [['description' => 'Old Pending', 'quantity' => 1, 'unit_price' => 950]], null, 1
        );
        $invoice = App::get(InvoiceService::class)->find((int) $inv['id']);
        $uri = static function (string $f): ?string {
            return is_file($f) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($f)) : null;
        };
        $html = \App\Core\View::render('finance/invoice_pdf', ['invoice' => $invoice, 'company' => 'CREW INNOVATIONS',
            'logo' => $uri(base_path('public/assets/img/logo.png')),
            'signature' => $uri(base_path('public/assets/img/invoice-stamp.png')),
            'bank' => (string) App::settings()->get('invoice_bank_details'), 'base' => 'AED'], null);
        $opt = new \Dompdf\Options();
        $opt->set('chroot', base_path());
        $opt->set('fontDir', storage_path('cache'));
        $opt->set('fontCache', storage_path('cache'));
        $opt->set('tempDir', storage_path('cache'));
        $dompdf = new \Dompdf\Dompdf($opt);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();
        $pdf = (string) $dompdf->output();
        $this->assertStringStartsWith('%PDF', $pdf);
        $out = getenv('PDF_OUT');
        if ($out) {
            file_put_contents($out, $pdf);
        }
        $this->assertStringContainsString('Old Pending', $html);
        $this->assertStringContainsString('Balance Due', $html);
    }

    public function testInvoiceListRestrictedToAssignedClients(): void
    {
        $a = $this->client('Client A', 'USD');
        $b = $this->client('Client B', 'USD');
        $svc = App::get(InvoiceService::class);
        $svc->save(['client_id' => $a, 'currency' => 'USD', 'issue_date' => '2026-11-01'], [['description' => 'x', 'quantity' => 1, 'unit_price' => 10]], null, 1);
        $svc->save(['client_id' => $b, 'currency' => 'USD', 'issue_date' => '2026-11-01'], [['description' => 'y', 'quantity' => 1, 'unit_price' => 10]], null, 1);

        $this->assertCount(2, $svc->list([]), 'full access sees all');
        $this->assertCount(1, $svc->list(['client_ids' => [$a]]), 'restricted to client A');
        $this->assertSame((int) $a, (int) $svc->list(['client_ids' => [$a]])[0]['client_id']);
        $this->assertCount(0, $svc->list(['client_ids' => []]), 'no assigned clients -> sees nothing');
    }

    public function testClientFieldsAreEncryptedAtRest(): void
    {
        $svc = App::get(\App\Services\ClientService::class);
        $row = $svc->encryptRow(['name' => 'Secret Client', 'company' => 'Secret Co', 'email' => 'x@y.com']) + ['currency' => 'USD'];
        $id = (int) $this->db->insert('clients', $row);
        // raw DB value is ciphertext, not readable
        $raw = $this->db->fetch('SELECT name, company, email FROM clients WHERE id = :id', ['id' => $id]);
        $this->assertStringStartsWith('v1:', (string) $raw['name']);
        $this->assertStringNotContainsString('Secret Client', (string) $raw['name']);
        // reading through the service gives it back
        $all = $svc->all();
        $mine = array_values(array_filter($all, fn ($c) => (int) $c['id'] === $id))[0];
        $this->assertSame('Secret Client', $mine['name']);
        $this->assertSame('Secret Co', $mine['company']);
        // a plaintext (legacy) value still passes through unharmed
        $this->assertSame('Plain Co', $svc->dec('Plain Co'));
    }

    public function testPaymentListExposesCompanyAndPayeeForLabel(): void
    {
        // invoice payment -> list carries the client's company (and name), not just the invoice number
        $cid = (int) $this->db->insert('clients', App::get(\App\Services\ClientService::class)->encryptRow([
            'name' => 'Mr Shahzad', 'company' => 'Shahzad Trading',
        ]) + ['currency' => 'AED']);
        $this->db->insert('currency_rates', ['base' => 'PKR', 'quote' => 'AED', 'rate' => '75', 'as_of' => date('Y-m-d'), 'fetched_at' => date('Y-m-d H:i:s')]);
        $inv = App::get(InvoiceService::class)->save(['client_id' => $cid, 'currency' => 'AED', 'issue_date' => '2026-12-01'],
            [['description' => 'x', 'quantity' => 1, 'unit_price' => 1000]], null, 1);
        App::get(PaymentService::class)->record(['direction' => 'in', 'invoice_id' => $inv['id'], 'currency' => 'AED', 'amount' => '1000', 'rate' => '75', 'paid_on' => '2026-12-03'], 1);

        $row = App::get(PaymentService::class)->list(['direction' => 'in'])[0];
        $this->assertSame('Shahzad Trading', $row['client_company'], 'company is available for the FOR column');
        $this->assertSame('Mr Shahzad', $row['client_name']);
    }

    public function testPayeeLedgerTracksPartialPayments(): void
    {
        $svc = App::get(\App\Services\PayeeService::class);
        // a cleaner with no fixed monthly amount, paid in bits — categorised as a cleaning expense
        $cleaner = $svc->save(['name' => 'Cleaner', 'role' => 'Cleaner', 'category' => 'cleaning'], null, 1);
        $svc->pay($cleaner, ['amount' => '1000', 'paid_on' => '2026-12-02'], 1);
        $svc->pay($cleaner, ['amount' => '2000', 'paid_on' => '2026-12-10'], 1);
        $this->assertSame('cleaning', $this->db->fetchValue('SELECT category FROM payments WHERE payee_id = :id LIMIT 1', ['id' => $cleaner]), 'cleaner payouts count as cleaning, not salary');
        // a CEO with an expected monthly amount, partly paid
        $ceo = $svc->save(['name' => 'CEO', 'role' => 'CEO', 'monthly_amount' => '100000'], null, 1);
        $svc->pay($ceo, ['amount' => '40000', 'paid_on' => '2026-12-03'], 1);

        $rows = $svc->listForPeriod(Period::fromString('2026-12'));
        $byName = [];
        foreach ($rows as $r) {
            $byName[$r['name']] = $r;
        }
        $this->assertSame(3000.0, $byName['Cleaner']['paid_period'], 'cleaner total 1000+2000');
        $this->assertNull($byName['Cleaner']['balance'], 'no expected amount -> no balance');
        $this->assertSame(40000.0, $byName['CEO']['paid_period']);
        $this->assertSame(60000.0, $byName['CEO']['balance'], 'owes 100000-40000');

        // these payouts are outgoing salary expenses, counted in the month's outgoing total
        $this->assertSame(43000.0, App::get(FinanceService::class)->monthlySummary(Period::fromString('2026-12'))['outgoing']);
    }

    public function testOwnerKhataTracksDrawingsSeparately(): void
    {
        $svc = App::get(\App\Services\OwnerKhataService::class);
        $id = $svc->saveAccount(['name' => 'CEO One'], null, 1);
        $svc->addEntry($id, ['kind' => 'withdraw', 'amount' => '50000', 'entry_date' => '2026-12-02'], 1);
        $svc->addEntry($id, ['kind' => 'withdraw', 'amount' => '20000', 'entry_date' => '2026-12-10'], 1);
        $svc->addEntry($id, ['kind' => 'deposit', 'amount' => '30000', 'entry_date' => '2026-12-20'], 1);

        $acct = array_values(array_filter($svc->accounts(), fn ($a) => (int) $a['id'] === $id))[0];
        $this->assertSame(70000.0, $acct['withdrawn']);
        $this->assertSame(30000.0, $acct['returned']);
        $this->assertSame(40000.0, $acct['balance'], 'owes 70000-30000');
        $this->assertSame('PKR', $this->db->fetchValue('SELECT currency FROM owner_entries ORDER BY id LIMIT 1'), 'owner drawings are in PKR');

        // drawings are NOT company expenses: the outgoing total is unaffected
        $this->assertSame(0.0, App::get(FinanceService::class)->monthlySummary(Period::fromString('2026-12'))['outgoing']);
    }

    public function testKhataSelfAddPermission(): void
    {
        $svc = App::get(\App\Services\OwnerKhataService::class);
        $adminId = (int) $this->db->fetchValue("SELECT id FROM users WHERE email = 'admin@example.com'");
        // a plain employee login (no finance.manage), linked to their own khata
        $empUserId = (int) $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'"),
            'name' => 'CEO Two', 'email' => 'ceo2@example.com', 'password_hash' => password_hash('x12345678', PASSWORD_DEFAULT),
        ]);
        $mine = $svc->saveAccount(['name' => 'CEO Two', 'user_id' => $empUserId], null, $adminId);
        $other = $svc->saveAccount(['name' => 'CEO One'], null, $adminId);

        App::auth()->actingAs($empUserId);
        $this->assertTrue($svc->canAddFor($svc->find($mine), $empUserId), 'may add to own khata');
        $this->assertFalse($svc->canAddFor($svc->find($other), $empUserId), 'may not add to someone else\'s');

        // HR / finance staff (here the admin with finance.view) may add to any owner's khata
        App::auth()->actingAs($adminId);
        $this->assertTrue($svc->canAddFor($svc->find($other), $adminId), 'HR/finance staff can add to any khata');
    }

    public function testHrPresentOverrideClearsStaleLate(): void
    {
        $emp = $this->createEmployee('Ali Akbar', '50000', '2026-01-01');
        // a tracker record carrying a phantom late
        $this->db->insert('attendance_records', [
            'employee_id' => $emp, 'attendance_date' => '2026-11-03', 'status' => 'present',
            'late_minutes' => 45, 'check_in' => '09:50:00', 'source' => 'api',
        ]);
        // HR overrides the day to Present without entering a time (correcting the tracker)
        App::get(\App\Services\WebAttendanceService::class)->manualEntry($emp, '2026-11-03', null, null, 'present', 'Was on time — tracker error', 1);
        $row = $this->db->fetch('SELECT status, late_minutes FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $emp, 'd' => '2026-11-03']);
        $this->assertSame('present', $row['status']);
        $this->assertSame(0, (int) $row['late_minutes'], 'HR override cleared the stale late arrival');
    }

    public function testCorrectionCreditAddsEarningForNextPayroll(): void
    {
        $emp = $this->createEmployee('Refund Me', '50000', '2026-01-01');
        App::get(\App\Services\PayrollService::class)->issueCorrection($emp, 1250.0, 'Refund of incorrect late deduction', '2026-12', false, 1);
        $adj = $this->db->fetch("SELECT * FROM payroll_adjustments WHERE employee_id = :e AND period = '2026-12' AND deleted_at IS NULL", ['e' => $emp]);
        $this->assertNotNull($adj);
        $this->assertSame('earning', $adj['kind']);
        $this->assertSame(1250.0, (float) $adj['amount']);
        $this->assertStringContainsString('Refund', (string) $adj['reason']);
    }

    public function testLateArrivalDayAppearsInDeductionBreakdown(): void
    {
        $emp = $this->createEmployee('Ali', '50000', '2026-01-01');
        $row = $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $emp]);
        // a present day with late minutes beyond the 15-min grace
        $this->db->insert('attendance_records', [
            'employee_id' => $emp, 'attendance_date' => '2026-11-02', 'status' => 'present',
            'late_minutes' => 30, 'source' => 'manual',
        ]);
        $s = App::get(\App\Services\PayrollService::class)->attendanceSummary($row, Period::fromString('2026-11'));
        $this->assertGreaterThanOrEqual(1, $s['late_count']);
        $late = array_values(array_filter($s['problem_days'], fn ($p) => $p['what'] === 'Late arrival'));
        $this->assertNotEmpty($late, 'the late day is now listed so HR can see and fix it');
        $this->assertSame('2026-11-02', $late[0]['date']);
        $this->assertStringContainsString('30 min', $late[0]['note']);
    }

    public function testFinanceStartsDecemberCleanupDropsPrePeriodSalaries(): void
    {
        // a payroll salary expense paid before December (should be removed), one in December (kept),
        // and a manual expense dated before December (kept — not payroll-linked)
        $this->db->insert('payments', ['direction' => 'out', 'payroll_run_id' => 1, 'paid_on' => '2026-11-30', 'currency' => 'PKR', 'amount' => '40000', 'rate_to_base' => '1', 'base_amount' => '40000', 'category' => 'salary', 'counter' => 'Nov Guy']);
        $this->db->insert('payments', ['direction' => 'out', 'payroll_run_id' => 2, 'paid_on' => '2026-12-03', 'currency' => 'PKR', 'amount' => '50000', 'rate_to_base' => '1', 'base_amount' => '50000', 'category' => 'salary', 'counter' => 'Dec Guy']);
        $this->db->insert('payments', ['direction' => 'out', 'paid_on' => '2026-11-15', 'currency' => 'PKR', 'amount' => '1000', 'rate_to_base' => '1', 'base_amount' => '1000', 'category' => 'rent', 'counter' => 'Landlord']);

        $this->db->query((string) file_get_contents(base_path('database/migrations/0053_finance_starts_december.sql')));

        $kept = $this->db->fetchAll('SELECT counter, category FROM payments ORDER BY id');
        $counters = array_column($kept, 'counter');
        $this->assertNotContains('Nov Guy', $counters, 'pre-December payroll salary removed');
        $this->assertContains('Dec Guy', $counters, 'December payroll salary kept');
        $this->assertContains('Landlord', $counters, 'manual (non-payroll) expense kept even if pre-December');
    }

    public function testBackfillCreatesExpensesForAlreadyPaidPayrolls(): void
    {
        $emp = $this->createEmployee('Old Pay', '40000', '2026-01-01');
        $period = Period::fromString('2026-10');
        $this->allPresent([$emp], '2026-10');
        $payroll = App::get(\App\Services\PayrollService::class);
        $runId = (int) $payroll->calculate($period, 1)['run']['id'];
        $payroll->transition($runId, 'reviewed', 1);
        $payroll->transition($runId, 'approved', 1);
        $payroll->transition($runId, 'finalized', 1);
        $payroll->transition($runId, 'paid', 1, '2026-11-02');
        // simulate pre-feature data: it was paid but no salary expense exists; pin the paid date
        $this->db->query('DELETE FROM payments WHERE payroll_run_id = :r', ['r' => $runId]);
        $this->db->update('payroll_runs', ['paid_at' => '2026-11-02 10:00:00'], ['id' => $runId]);
        $this->assertCount(0, $this->db->fetchAll('SELECT id FROM payments WHERE payroll_run_id = :r', ['r' => $runId]));

        // run the one-time backfill migration
        $this->db->query((string) file_get_contents(base_path('database/migrations/0052_backfill_paid_payroll_expenses.sql')));

        $rows = $this->db->fetchAll('SELECT * FROM payments WHERE payroll_run_id = :r', ['r' => $runId]);
        $this->assertCount(1, $rows, 'backfilled one salary expense');
        $this->assertSame('2026-11-02', (string) $rows[0]['paid_on'], 'dated to when it was marked paid');
        $this->assertSame('salary', $rows[0]['category']);
        $this->assertSame('Old Pay', $rows[0]['counter']);
        // running it again does not duplicate
        $this->db->query((string) file_get_contents(base_path('database/migrations/0052_backfill_paid_payroll_expenses.sql')));
        $this->assertCount(1, $this->db->fetchAll('SELECT id FROM payments WHERE payroll_run_id = :r', ['r' => $runId]), 'idempotent');
    }

    public function testPaidPayrollBecomesPerPersonExpenseOnPayDate(): void
    {
        $emp = $this->createEmployee('Pay Me', '50000', '2026-01-01');
        $period = Period::fromString('2026-11');
        $this->allPresent([$emp], '2026-11');
        $payroll = App::get(\App\Services\PayrollService::class);
        $runId = (int) $payroll->calculate($period, 1)['run']['id'];
        $payroll->transition($runId, 'reviewed', 1);
        $payroll->transition($runId, 'approved', 1);
        $payroll->transition($runId, 'finalized', 1);
        // paid in December even though it is November's payroll
        $payroll->transition($runId, 'paid', 1, '2026-12-05');

        $rows = $this->db->fetchAll('SELECT * FROM payments WHERE payroll_run_id = :r', ['r' => $runId]);
        $this->assertCount(1, $rows, 'one salary expense per employee');
        $this->assertSame('2026-12-05', (string) $rows[0]['paid_on'], 'dated on the pay date, not the payroll month');
        $this->assertSame('out', $rows[0]['direction']);
        $this->assertSame('salary', $rows[0]['category']);
        $this->assertSame('Pay Me', $rows[0]['counter'], 'shows who it was paid to');
        $this->assertGreaterThan(0, (float) $rows[0]['amount']);

        $fin = App::get(FinanceService::class);
        $this->assertSame(0.0, $fin->monthlySummary($period)['outgoing'], 'not an expense in November (not paid then)');
        $decOut = $fin->monthlySummary(Period::fromString('2026-12'))['outgoing'];
        $this->assertSame((float) $rows[0]['amount'], $decOut, 'the salary is a December expense');
        $this->assertSame($decOut, $fin->monthlySummary(Period::fromString('2026-12'))['salaries_out']);

        // reopening the payroll removes the salary expense again
        $payroll->reopen($runId, 'correction', 1);
        $this->assertCount(0, $this->db->fetchAll('SELECT * FROM payments WHERE payroll_run_id = :r', ['r' => $runId]));
    }

    public function testExcludedTerminatedEmployeePayStaysOutOfPayrollTotal(): void
    {
        $active = $this->createEmployee('Active One', '50000', '2026-01-01');
        $left = $this->createEmployee('Left One', '50000', '2026-01-01');
        $this->db->update('employees', ['status' => 'terminated', 'exit_date' => '2026-12-15'], ['id' => $left]);
        $period = Period::fromString('2026-12');
        $this->allPresent([$active, $left], '2026-12');
        $payroll = App::get(\App\Services\PayrollService::class);

        // HR says NO (do not calculate staff who left): the terminated employee gets no payroll item
        $run = $payroll->calculate($period, 1, null, false)['run'];
        $ids = array_map('intval', array_column(
            $this->db->fetchAll('SELECT employee_id FROM payroll_items WHERE payroll_run_id = :r', ['r' => $run['id']]), 'employee_id'
        ));
        $this->assertContains($active, $ids);
        $this->assertNotContains($left, $ids, 'terminated employee excluded -> no payroll item, so not in the total');
        $costExcluded = App::get(FinanceService::class)->payrollCost($period);

        // HR says YES: they are included and the payroll cost rises
        $payroll->calculate($period, 1, null, true);
        $this->assertGreaterThan($costExcluded, App::get(FinanceService::class)->payrollCost($period), 'including the ex-employee raises the payroll total');
    }

    public function testPayrollCanExcludeTerminatedEmployees(): void
    {
        $active = $this->createEmployee('Active Person');
        $left = $this->createEmployee('Left Person');
        // mark the second as terminated, having exited mid-month
        $this->db->update('employees', ['status' => 'terminated', 'exit_date' => '2026-12-15'], ['id' => $left]);
        $period = Period::fromString('2026-12');
        $svc = App::get(\App\Services\PayrollService::class);

        $withTerminated = array_column($svc->eligibleEmployees($period, null, true), 'id');
        $this->assertContains($active, $withTerminated);
        $this->assertContains($left, $withTerminated, 'included when HR says yes');

        $withoutTerminated = array_column($svc->eligibleEmployees($period, null, false), 'id');
        $this->assertContains($active, $withoutTerminated);
        $this->assertNotContains($left, $withoutTerminated, 'excluded when HR says no');
    }

    public function testFinance2faUnlockClearsWhenLeavingFinanceArea(): void
    {
        $k = \App\Controllers\FinanceController::SESSION_2FA;
        $next = static fn ($r) => new \App\Core\Response('ok');
        $mw = new \App\Middleware\AuthMiddleware();

        // unlocked, then a visit to a NON-finance page re-locks finance
        \App\Core\Session::put($k, 1);
        \App\Core\Session::put(\App\Controllers\FinanceController::SESSION_2FA_AT, time());
        $mw->handle(new \App\Core\Request('GET', '/attendance', [], [], [], []), $next);
        $this->assertNull(\App\Core\Session::get($k), 'leaving finance clears the 2FA unlock');

        // a visit to a finance page keeps the unlock
        \App\Core\Session::put($k, 1);
        $mw->handle(new \App\Core\Request('GET', '/finance/invoices', [], [], [], []), $next);
        $this->assertSame(1, \App\Core\Session::get($k), 'staying inside finance keeps the unlock');
    }

    public function testRecurringInvoiceGeneratesDraftAndAdvances(): void
    {
        $c = $this->client('Retainer Co', 'USD');
        $svc = App::get(\App\Services\RecurringInvoiceService::class);
        $tpl = $svc->save(
            ['client_id' => $c, 'currency' => 'USD', 'day_of_month' => 1, 'interval_months' => 1, 'tax_percent' => '0', 'active' => 1],
            [['description' => 'Monthly retainer', 'quantity' => 1, 'unit_price' => 500]], null, 1
        );
        // force it due today
        $this->db->update('recurring_invoices', ['next_run_on' => date('Y-m-d')], ['id' => $tpl['id']]);

        $r = $svc->generateDue();
        $this->assertSame(1, $r['created']);
        $inv = $this->db->fetch('SELECT * FROM invoices WHERE client_id = :c ORDER BY id DESC LIMIT 1', ['c' => $c]);
        $this->assertSame('draft', $inv['status'], 'created as a draft, not auto-sent');
        $this->assertSame('500.00', $inv['total']);
        // the schedule moved to next month and will not double-create today
        $row = $this->db->fetch('SELECT next_run_on, last_invoice_id FROM recurring_invoices WHERE id = :id', ['id' => $tpl['id']]);
        $this->assertGreaterThan(date('Y-m-d'), $row['next_run_on']);
        $this->assertSame((int) $inv['id'], (int) $row['last_invoice_id']);
        $this->assertSame(0, $svc->generateDue()['created'], 'not due again this cycle');
    }

    public function testRecurringAutoSendMarksSent(): void
    {
        $c = $this->client('Auto Co', 'USD');
        $svc = App::get(\App\Services\RecurringInvoiceService::class);
        $tpl = $svc->save(
            ['client_id' => $c, 'currency' => 'USD', 'day_of_month' => 1, 'auto_send' => 1, 'active' => 1],
            [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100]], null, 1
        );
        $this->db->update('recurring_invoices', ['next_run_on' => date('Y-m-d')], ['id' => $tpl['id']]);
        $svc->generateDue();
        $inv = $this->db->fetch('SELECT status FROM invoices WHERE client_id = :c ORDER BY id DESC LIMIT 1', ['c' => $c]);
        $this->assertSame('sent', $inv['status']);
    }

    public function testNovemberInvoicePaidInDecemberCountsInDecember(): void
    {
        // Rate known so the AED payment converts; books kept in PKR.
        $this->db->insert('currency_rates', ['base' => 'PKR', 'quote' => 'AED', 'rate' => '75.00000000', 'as_of' => date('Y-m-d'), 'fetched_at' => date('Y-m-d H:i:s')]);
        $c = $this->client('Dubai Co', 'AED');
        $inv = App::get(InvoiceService::class)->save(
            ['client_id' => $c, 'currency' => 'AED', 'issue_date' => '2026-11-01', 'due_date' => '2026-11-10'],
            [['description' => 'Nov work', 'quantity' => 1, 'unit_price' => 1000]], null, 1
        );
        // the client pays on 2 December, at the December rate the user types in
        App::get(PaymentService::class)->record(
            ['direction' => 'in', 'invoice_id' => $inv['id'], 'currency' => 'AED', 'amount' => '1000', 'rate' => '75', 'paid_on' => '2026-12-02'],
            1
        );
        $fin = App::get(FinanceService::class);
        $this->assertSame(0.0, $fin->monthlySummary(Period::fromString('2026-11'))['incoming'], 'November sees nothing — money not in yet');
        $this->assertSame(75000.0, $fin->monthlySummary(Period::fromString('2026-12'))['incoming'], 'counts in December at the December rate (1000 AED * 75)');
        // the invoice itself is now paid
        $this->assertSame('paid', $this->db->fetchValue('SELECT status FROM invoices WHERE id = :id', ['id' => $inv['id']]));
    }

    public function testIncomingPaymentWithoutInvoice(): void
    {
        // No invoice at all: direct money in (e.g. a cash sale), in the incoming currency (AED).
        $pay = App::get(PaymentService::class);
        $p = $pay->record(['direction' => 'in', 'currency' => 'AED', 'amount' => '5000', 'paid_on' => '2026-12-02', 'counter' => 'Walk-in'], 1);
        $this->assertNull($p['invoice_id']);
        $this->assertSame('5000.00', $p['amount']);
        $this->assertSame(5000.0, App::get(FinanceService::class)->monthlySummary(Period::fromString('2026-12'))['incoming']);
    }

    public function testOutstandingByCurrencyDoesNotFakeMissingRates(): void
    {
        // A CAD invoice is outstanding; incoming is measured in AED and NO CAD->AED rate is saved yet.
        $c = $this->client('Canada Co', 'CAD');
        App::get(InvoiceService::class)->save(
            ['client_id' => $c, 'currency' => 'CAD', 'issue_date' => '2026-11-01'],
            [['description' => 'Old pending', 'quantity' => 1, 'unit_price' => 950]], null, 1
        );
        $this->db->update('invoices', ['status' => 'sent'], ['client_id' => $c]);

        $fin = App::get(FinanceService::class);
        $rows = $fin->outstandingByCurrency();
        $this->assertSame('CAD', $rows[0]['currency']);
        $this->assertSame(950.0, $rows[0]['due']);
        $this->assertNull($rows[0]['rate'], 'no CAD->AED rate is known');
        $this->assertNull($rows[0]['base_due'], 'must not invent a 1:1 conversion');
        // the incoming total excludes the unconvertible currency rather than faking a rate
        $this->assertSame(0.0, $fin->outstandingReceivables());

        // once a CAD->AED rate exists, it converts correctly
        $this->db->insert('currency_rates', ['base' => 'AED', 'quote' => 'CAD', 'rate' => '2.70000000', 'as_of' => date('Y-m-d'), 'fetched_at' => date('Y-m-d H:i:s')]);
        $fin2 = new FinanceService();
        $this->assertSame(2565.0, $fin2->outstandingReceivables(), '950 CAD * 2.70 = AED');
    }

    public function testEncryptedTotpSecretFitsUsersColumn(): void
    {
        // Regression: the encrypted TOTP secret is ~83 chars; the column must hold it
        // (it was once VARCHAR(64), overflowing and 500-ing the 2FA setup screen).
        $totp = App::get(TotpService::class);
        $secret = $totp->generateSecret();
        $cipher = \App\Support\Crypto::encrypt($secret);
        $this->assertGreaterThan(64, strlen($cipher), 'encrypted secret is longer than the old column');
        $uid = (int) $this->db->fetchValue("SELECT id FROM users WHERE email = 'admin@example.com'");
        $this->db->update('users', ['totp_secret' => $cipher], ['id' => $uid]);
        // stored without truncation -> decrypts back to the exact secret
        $stored = (string) $this->db->fetchValue('SELECT totp_secret FROM users WHERE id = :id', ['id' => $uid]);
        $this->assertSame($cipher, $stored, 'ciphertext stored intact (no truncation)');
        $this->assertSame($secret, \App\Support\Crypto::decrypt($stored));
    }

    public function testTotpVerifiesRfc6238Vector(): void
    {
        $totp = App::get(TotpService::class);
        // RFC 6238 SHA1 test key "12345678901234567890" -> at T=59s the 6-digit TOTP is 287082
        $secret = $totp->base32encode('12345678901234567890');
        $this->assertTrue($totp->verify($secret, '287082', 59));
        $this->assertFalse($totp->verify($secret, '000000', 59));
        // round-trips cleanly
        $this->assertSame('12345678901234567890', $totp->base32decode($secret));
    }
}
