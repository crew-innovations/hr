<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\CurrencyService;
use App\Services\FinanceService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\TotpService;
use App\Support\Period;

/**
 * Invoicing & finance module. Gated two ways:
 *   1. the "invoicing_enabled" setting must be on (ships off);
 *   2. the signed-in user must pass Google-Authenticator (TOTP) 2FA for this session.
 */
final class FinanceController extends Controller
{
    private const SESSION_2FA = 'finance_2fa_user';

    // ---------------------------------------------------------------- gating
    private function assertModuleOn(): void
    {
        if (!App::settings()->bool('invoicing_enabled')) {
            throw new HttpException(404, 'The Invoicing & Finance module is turned off.');
        }
    }

    private function user(): array
    {
        return $this->db()->fetch('SELECT * FROM users WHERE id = :id', ['id' => $this->userId()]) ?? throw new HttpException(403);
    }

    /** Full guard for every finance page: module on + 2FA set up + 2FA passed this session. */
    private function guard(): ?Response
    {
        $this->assertModuleOn();
        $user = $this->user();
        if ((int) $user['totp_enabled'] !== 1) {
            return $this->redirect('/finance/2fa/setup');
        }
        if ((int) (Session::get(self::SESSION_2FA) ?? 0) !== (int) $user['id']) {
            return $this->redirect('/finance/2fa');
        }
        return null;
    }

    // ---------------------------------------------------------------- 2FA
    public function twoFactorSetup(Request $request): Response
    {
        $this->assertModuleOn();
        $user = $this->user();
        if ((int) $user['totp_enabled'] === 1) {
            return $this->redirect('/finance/2fa');
        }
        $totp = App::get(TotpService::class);
        $secret = (string) ($user['totp_secret'] ?? '');
        if ($secret === '') {
            $secret = $totp->generateSecret();
            $this->db()->update('users', ['totp_secret' => $secret], ['id' => $user['id']]);
        }
        $issuer = (string) (App::settings()->get('company_name', 'Crew HR') ?: 'Crew HR');
        return $this->view('finance/2fa_setup', [
            'title' => 'Set up 2FA',
            'secret' => $secret,
            'secret_grouped' => $totp->formatSecret($secret),
            'uri' => $totp->provisioningUri($secret, (string) $user['email'], $issuer),
            'issuer' => $issuer,
        ]);
    }

    public function twoFactorEnable(Request $request): Response
    {
        $this->assertModuleOn();
        $user = $this->user();
        $code = (string) $request->input('code');
        $totp = App::get(TotpService::class);
        if ((string) ($user['totp_secret'] ?? '') === '' || !$totp->verify((string) $user['totp_secret'], $code)) {
            Session::flash('error', 'That code did not match. Check the 6-digit code in your authenticator app and try again.');
            return Response::redirect('/finance/2fa/setup');
        }
        $this->db()->update('users', ['totp_enabled' => 1, 'totp_confirmed_at' => date('Y-m-d H:i:s')], ['id' => $user['id']]);
        Session::put(self::SESSION_2FA, (int) $user['id']);
        App::audit()->log('finance.2fa_enabled', 'user', (int) $user['id'], '2FA enabled for the finance module', null, null, (int) $user['id']);
        return $this->redirect('/finance', 'Two-factor authentication is on. You can now open the finance module.');
    }

    public function twoFactorChallenge(Request $request): Response
    {
        $this->assertModuleOn();
        $user = $this->user();
        if ((int) $user['totp_enabled'] !== 1) {
            return $this->redirect('/finance/2fa/setup');
        }
        return $this->view('finance/2fa_challenge', ['title' => 'Enter 2FA code']);
    }

    public function twoFactorVerify(Request $request): Response
    {
        $this->assertModuleOn();
        $user = $this->user();
        $totp = App::get(TotpService::class);
        if ((int) $user['totp_enabled'] !== 1 || !$totp->verify((string) $user['totp_secret'], (string) $request->input('code'))) {
            Session::flash('error', 'Wrong or expired code. Open your authenticator app for the current 6-digit code.');
            return Response::redirect('/finance/2fa');
        }
        Session::put(self::SESSION_2FA, (int) $user['id']);
        return $this->redirect('/finance', 'Verified.');
    }

    // ---------------------------------------------------------------- dashboard
    public function dashboard(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $period = $this->period($request);
        $finance = App::get(FinanceService::class);
        return $this->view('finance/dashboard', [
            'title' => 'Finance',
            'period' => $period,
            'summary' => $finance->monthlySummary($period),
            'trend' => $finance->trend(6),
            'recentInvoices' => array_slice(App::get(InvoiceService::class)->list(), 0, 8),
            'recentPayments' => array_slice(App::get(PaymentService::class)->list(), 0, 8),
            'base' => App::get(CurrencyService::class)->base(),
        ]);
    }

    private function period(Request $request): Period
    {
        $p = (string) $request->query('period', '');
        return preg_match('/^\d{4}-\d{2}$/', $p) ? Period::fromString($p) : Period::current();
    }

    // ---------------------------------------------------------------- clients
    public function clients(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        return $this->view('finance/clients', [
            'title' => 'Clients',
            'clients' => $this->db()->fetchAll('SELECT * FROM clients WHERE deleted_at IS NULL ORDER BY name'),
            'currencies' => App::get(CurrencyService::class)->common(),
        ]);
    }

    public function saveClient(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $data = $this->validate($request, [
            'name' => 'required|max:190', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|max:40',
            'address' => 'nullable|max:500', 'country' => 'nullable|max:80', 'currency' => 'nullable|max:3', 'tax_number' => 'nullable|max:60',
        ]);
        $row = [
            'name' => $data['name'], 'email' => $data['email'] ?: null, 'phone' => $data['phone'] ?: null,
            'address' => $data['address'] ?: null, 'country' => $data['country'] ?: null,
            'currency' => App::get(CurrencyService::class)->normalise((string) $data['currency']) ?: null, 'tax_number' => $data['tax_number'] ?: null,
        ];
        $id = (int) $request->input('id');
        if ($id > 0) {
            $this->db()->update('clients', $row + ['updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
            App::audit()->log('client.updated', 'client', $id, 'Client ' . $data['name'] . ' updated', null, $row, $this->userId());
        } else {
            $id = (int) $this->db()->insert('clients', $row + ['created_by' => $this->userId()]);
            App::audit()->log('client.created', 'client', $id, 'Client ' . $data['name'] . ' added', null, $row, $this->userId());
        }
        return $this->redirect('/finance/clients', 'Client saved.');
    }

    public function deleteClient(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $cid = $this->intParam($id);
        if ($this->db()->fetchValue('SELECT id FROM invoices WHERE client_id = :c AND deleted_at IS NULL LIMIT 1', ['c' => $cid])) {
            throw new \App\Exceptions\BusinessRuleException('This client has invoices; void or delete those first.');
        }
        $this->db()->update('clients', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $cid]);
        App::audit()->log('client.deleted', 'client', $cid, 'Client removed', null, null, $this->userId());
        return $this->redirect('/finance/clients', 'Client removed.');
    }

    // ---------------------------------------------------------------- invoices
    public function invoices(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $status = (string) $request->query('status', 'all');
        return $this->view('finance/invoices', [
            'title' => 'Invoices',
            'status' => $status,
            'invoices' => App::get(InvoiceService::class)->list(['status' => $status]),
        ]);
    }

    public function invoiceForm(Request $request, ?string $id = null): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $invoice = $id !== null ? App::get(InvoiceService::class)->find($this->intParam($id)) : null;
        if ($id !== null && $invoice === null) {
            throw new HttpException(404);
        }
        return $this->view('finance/invoice_form', [
            'title' => $invoice ? 'Edit invoice' : 'New invoice',
            'invoice' => $invoice,
            'clients' => $this->db()->fetchAll('SELECT id, name, currency FROM clients WHERE deleted_at IS NULL ORDER BY name'),
            'currencies' => App::get(CurrencyService::class)->common(),
            'nextNumber' => $invoice['invoice_number'] ?? App::get(InvoiceService::class)->nextNumber(),
        ]);
    }

    public function saveInvoice(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $descriptions = (array) $request->input('item_description', []);
        $quantities = (array) $request->input('item_quantity', []);
        $prices = (array) $request->input('item_unit_price', []);
        $items = [];
        foreach ($descriptions as $i => $d) {
            $items[] = ['description' => (string) $d, 'quantity' => $quantities[$i] ?? 1, 'unit_price' => $prices[$i] ?? 0];
        }
        $id = (int) $request->input('id') ?: null;
        $saved = App::get(InvoiceService::class)->save($request->all(), $items, $id, $this->userId());
        return $this->redirect('/finance/invoices/' . $saved['id'], 'Invoice saved.');
    }

    public function viewInvoice(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $invoice = App::get(InvoiceService::class)->find($this->intParam($id)) ?? throw new HttpException(404);
        return $this->view('finance/invoice_view', ['title' => 'Invoice ' . $invoice['invoice_number'], 'invoice' => $invoice,
            'base' => App::get(CurrencyService::class)->base()]);
    }

    public function invoicePdf(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $invoice = App::get(InvoiceService::class)->find($this->intParam($id)) ?? throw new HttpException(404);
        $html = \App\Core\View::render('finance/invoice_pdf', [
            'invoice' => $invoice,
            'company' => App::settings()->get('company_name', 'Crew'),
            'logo' => App::get(\App\Services\PayslipService::class)->logoDataUri(),
            'bank' => (string) App::settings()->get('invoice_bank_details', ''),
            'signature' => $this->imageDataUri((string) App::settings()->get('invoice_signature', ''))
                ?? $this->fileDataUri(base_path('public/assets/img/invoice-stamp.png')),
            'base' => App::get(CurrencyService::class)->base(),
        ], null);
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isFontSubsettingEnabled', true);
        $options->set('chroot', base_path());
        $options->set('fontDir', storage_path('cache'));
        $options->set('fontCache', storage_path('cache'));
        $options->set('tempDir', storage_path('cache'));
        $options->set('defaultFont', 'Lato');
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait'); // matches the CREW template page size
        $dompdf->render();
        return new Response((string) $dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $invoice['invoice_number'] . '.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function markSent(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        App::get(InvoiceService::class)->markSent($this->intParam($id), $this->userId());
        return $this->redirect('/finance/invoices/' . $this->intParam($id), 'Invoice marked as sent.');
    }

    public function voidInvoice(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        App::get(InvoiceService::class)->void($this->intParam($id), $this->userId());
        return $this->redirect('/finance/invoices/' . $this->intParam($id), 'Invoice voided.');
    }

    // ---------------------------------------------------------------- payments
    public function payments(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $direction = in_array($request->query('direction'), ['in', 'out'], true) ? $request->query('direction') : null;
        return $this->view('finance/payments', [
            'title' => 'Payments',
            'direction' => $direction,
            'payments' => App::get(PaymentService::class)->list(['direction' => $direction]),
            'clients' => $this->db()->fetchAll('SELECT id, name FROM clients WHERE deleted_at IS NULL ORDER BY name'),
            'openInvoices' => App::get(InvoiceService::class)->list(['status' => 'sent']),
            'currencies' => App::get(CurrencyService::class)->common(),
            'categories' => PaymentService::OUT_CATEGORIES,
            'base' => App::get(CurrencyService::class)->base(),
        ]);
    }

    public function savePayment(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        App::get(PaymentService::class)->record($request->all(), $this->userId());
        return $this->redirect('/finance/payments', 'Payment recorded.');
    }

    public function deletePayment(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        App::get(PaymentService::class)->delete($this->intParam($id), $this->userId());
        return $this->redirect('/finance/payments', 'Payment deleted.');
    }

    /** Builds a data: URI for an uploaded company image (logo/signature), or null. */
    private function imageDataUri(string $stored): ?string
    {
        if (trim($stored) === '') {
            return null;
        }
        return $this->fileDataUri(storage_path('uploads/company/' . basename($stored)));
    }

    private function fileDataUri(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file) ?: '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return null;
        }
        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($file));
    }

    private function requireManage(): void
    {
        if (!App::auth()->can('finance.manage')) {
            throw new HttpException(403, 'You can view finance but not change it.');
        }
    }
}
