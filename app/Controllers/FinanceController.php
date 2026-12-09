<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\ClientService;
use App\Services\CurrencyService;
use App\Services\FinanceService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\TotpService;
use App\Support\Crypto;
use App\Support\Period;

/**
 * Invoicing & finance module. Gated two ways:
 *   1. the "invoicing_enabled" setting must be on (ships off);
 *   2. the signed-in user must pass Google-Authenticator (TOTP) 2FA for this session.
 */
final class FinanceController extends Controller
{
    /** Session key holding the user id that has passed finance 2FA for the current visit to the module. */
    public const SESSION_2FA = 'finance_2fa_user';
    /** Session key: unix time of the last finance page view, for the idle re-lock. */
    public const SESSION_2FA_AT = 'finance_2fa_at';
    /** Re-ask for the authenticator code after this many seconds of not being in the finance area. */
    private const IDLE_LOCK_SECONDS = 600;

    /** Reads a user's TOTP secret, tolerating a legacy plaintext value or a missing APP_KEY. */
    private function readSecret(array $user): string
    {
        $s = (string) ($user['totp_secret'] ?? '');
        if ($s === '' || !str_starts_with($s, 'v1:')) {
            return $s; // never set, or a legacy plaintext secret
        }
        try {
            return Crypto::decrypt($s) ?? '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** Encrypts a secret for storage; if encryption is unavailable (no APP_KEY) stores it plainly rather than erroring. */
    private function storeSecret(string $secret): string
    {
        try {
            return Crypto::encrypt($secret);
        } catch (\Throwable $e) {
            \App\Core\Logger::warning('2FA secret stored unencrypted (APP_KEY missing?)', ['error' => $e->getMessage()]);
            return $secret;
        }
    }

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
        // Idle re-lock: even without leaving the module, re-ask after a spell of inactivity.
        $last = (int) (Session::get(self::SESSION_2FA_AT) ?? 0);
        if ($last > 0 && (time() - $last) > self::IDLE_LOCK_SECONDS) {
            Session::forget(self::SESSION_2FA);
            Session::forget(self::SESSION_2FA_AT);
            Session::flash('error', 'Finance was locked after a while idle. Enter your authenticator code again.');
            return $this->redirect('/finance/2fa');
        }
        Session::put(self::SESSION_2FA_AT, time()); // refresh on each finance page view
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
        // the secret is stored encrypted at rest; a DB leak never exposes a usable 2FA secret
        $secret = $this->readSecret($user);
        if ($secret === '') {
            $secret = $totp->generateSecret();
            $this->db()->update('users', ['totp_secret' => $this->storeSecret($secret)], ['id' => $user['id']]);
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
        $secret = $this->readSecret($user);
        if ($secret === '' || !$totp->verify($secret, $code)) {
            Session::flash('error', 'That code did not match. Check the 6-digit code in your authenticator app and try again.');
            return Response::redirect('/finance/2fa/setup');
        }
        $this->db()->update('users', ['totp_enabled' => 1, 'totp_confirmed_at' => date('Y-m-d H:i:s')], ['id' => $user['id']]);
        Session::put(self::SESSION_2FA, (int) $user['id']);
        App::audit()->log('finance.2fa_enabled', 'user', (int) $user['id'], '2FA enabled for the finance module', null, null, (int) $user['id']);
        return $this->redirect('/finance', 'Two-factor authentication is on. You can now open the finance module.');
    }

    /** Clears your own 2FA so you can scan a fresh QR (lost/changed phone). */
    public function twoFactorReset(Request $request): Response
    {
        $this->assertModuleOn();
        $user = $this->user();
        $this->db()->update('users', ['totp_secret' => null, 'totp_enabled' => 0, 'totp_confirmed_at' => null], ['id' => $user['id']]);
        Session::forget(self::SESSION_2FA);
        App::audit()->log('finance.2fa_reset', 'user', (int) $user['id'], 'Reset own finance 2FA', null, null, (int) $user['id']);
        return $this->redirect('/finance/2fa/setup', 'Scan the new QR code to set up your authenticator again.');
    }

    /** An admin resets another user's 2FA (e.g. an accounts person who lost their phone). */
    public function resetUser2fa(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $uid = $this->intParam($id);
        $this->db()->update('users', ['totp_secret' => null, 'totp_enabled' => 0, 'totp_confirmed_at' => null], ['id' => $uid]);
        App::audit()->log('finance.2fa_reset', 'user', $uid, 'Reset finance 2FA for user #' . $uid, null, null, $this->userId());
        return $this->redirect('/finance/access', '2FA reset — they will scan a new QR the next time they open finance.');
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
        $secret = $this->readSecret($user);
        if ((int) $user['totp_enabled'] !== 1 || $secret === '' || !$totp->verify($secret, (string) $request->input('code'))) {
            Session::flash('error', 'Wrong or expired code. Open your authenticator app for the current 6-digit code.');
            return Response::redirect('/finance/2fa');
        }
        Session::put(self::SESSION_2FA, (int) $user['id']);
        return $this->redirect('/finance', 'Verified.');
    }

    // ---------------------------------------------------------------- access level
    /** Full finance access (dashboard/turnover/payments/all clients), vs. an invoice-only accounts person. */
    private function canFull(): bool
    {
        return App::auth()->can('finance.view');
    }

    /** Client ids this user may work with: null = all (full access); otherwise the assigned list. */
    private function allowedClientIds(): ?array
    {
        if ($this->canFull()) {
            return null;
        }
        return array_map('intval', $this->db()->fetchColumn('SELECT client_id FROM finance_user_clients WHERE user_id = :u', ['u' => $this->userId()]));
    }

    private function assertClientAllowed(int $clientId): void
    {
        $allowed = $this->allowedClientIds();
        if ($allowed !== null && !in_array($clientId, $allowed, true)) {
            throw new HttpException(403, 'You can only work with the clients assigned to you.');
        }
    }

    private function requireInvoiceAccess(): void
    {
        if (!App::auth()->can('finance.manage') && !App::auth()->can('finance.invoices')) {
            throw new HttpException(403, 'You do not have invoicing access.');
        }
    }

    // ---------------------------------------------------------------- dashboard
    public function dashboard(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        // an invoice-only accounts person never sees turnover — send them to their invoices
        if (!$this->canFull()) {
            return $this->redirect('/finance/invoices');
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
        $svc = App::get(ClientService::class);
        $editId = (int) $request->query('edit') ?: null;
        $editing = null;
        if ($editId) {
            $row = $this->db()->fetch('SELECT * FROM clients WHERE id = :id AND deleted_at IS NULL', ['id' => $editId]);
            $editing = $row ? $svc->hydrate($row) : null;
        }
        return $this->view('finance/clients', [
            'title' => 'Clients',
            'clients' => $svc->all(),
            'editing' => $editing,
            'showForm' => $editing !== null || $request->query('add') !== null,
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
            'name' => 'required|max:190', 'company' => 'nullable|max:190', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|max:40',
            'address' => 'nullable|max:500', 'country' => 'nullable|max:80', 'currency' => 'nullable|max:3', 'tax_number' => 'nullable|max:60',
        ]);
        // identifying fields are encrypted at rest; currency/country stay plain (used in logic, not sensitive)
        $row = App::get(ClientService::class)->encryptRow([
            'name' => $data['name'], 'company' => $data['company'] ?: null, 'email' => $data['email'] ?: null, 'phone' => $data['phone'] ?: null,
            'address' => $data['address'] ?: null, 'tax_number' => $data['tax_number'] ?: null,
        ]) + [
            'country' => $data['country'] ?: null,
            'currency' => App::get(CurrencyService::class)->normalise((string) $data['currency']) ?: null,
        ];
        $id = (int) $request->input('id');
        if ($id > 0) {
            $this->db()->update('clients', $row + ['updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
            App::audit()->log('client.updated', 'client', $id, 'Client #' . $id . ' updated', null, null, $this->userId());
        } else {
            $id = (int) $this->db()->insert('clients', $row + ['created_by' => $this->userId()]);
            App::audit()->log('client.created', 'client', $id, 'Client #' . $id . ' added', null, null, $this->userId());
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

    // ---------------------------------------------------------------- accounts-person access
    public function access(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        // users who have the invoice-only permission through their role (and are not full-access / super admin)
        $staff = $this->db()->fetchAll(
            "SELECT DISTINCT u.id, u.name, u.email, u.totp_enabled, e.full_name AS employee_name
             FROM users u JOIN roles r ON r.id = u.role_id
             JOIN role_permissions rp ON rp.role_id = r.id JOIN permissions p ON p.id = rp.permission_id
             LEFT JOIN employees e ON e.id = u.employee_id
             WHERE u.status = 'active' AND u.deleted_at IS NULL AND r.slug <> 'super_admin'
               AND p.slug = 'finance.invoices'
               AND NOT EXISTS (SELECT 1 FROM role_permissions rp2 JOIN permissions p2 ON p2.id = rp2.permission_id WHERE rp2.role_id = r.id AND p2.slug = 'finance.view')
             ORDER BY u.name"
        );
        $assigned = [];
        foreach ($this->db()->fetchAll('SELECT user_id, client_id FROM finance_user_clients') as $row) {
            $assigned[(int) $row['user_id']][] = (int) $row['client_id'];
        }
        return $this->view('finance/access', [
            'title' => 'Invoice staff access',
            'staff' => $staff,
            'assigned' => $assigned,
            'clients' => App::get(ClientService::class)->all(),
        ]);
    }

    public function saveAccess(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $userId = (int) $request->input('user_id');
        if ($userId <= 0 || !$this->db()->fetchValue('SELECT id FROM users WHERE id = :id', ['id' => $userId])) {
            throw new HttpException(404);
        }
        $clientIds = array_values(array_unique(array_map('intval', (array) $request->input('client_ids', []))));
        $this->db()->transaction(function ($db) use ($userId, $clientIds) {
            $db->query('DELETE FROM finance_user_clients WHERE user_id = :u', ['u' => $userId]);
            foreach ($clientIds as $cid) {
                if ($db->fetchValue('SELECT id FROM clients WHERE id = :c AND deleted_at IS NULL', ['c' => $cid])) {
                    $db->insert('finance_user_clients', ['user_id' => $userId, 'client_id' => $cid]);
                }
            }
        });
        App::audit()->log('finance.access_updated', 'user', $userId, 'Invoice client access updated (' . count($clientIds) . ' client(s))', null, ['clients' => $clientIds], $this->userId());
        return $this->redirect('/finance/access', 'Client access updated.');
    }

    // ---------------------------------------------------------------- invoices
    public function invoices(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $status = (string) $request->query('status', 'all');
        $filters = ['status' => $status];
        if (($allowed = $this->allowedClientIds()) !== null) {
            $filters['client_ids'] = $allowed;
        }
        return $this->view('finance/invoices', [
            'title' => 'Invoices',
            'status' => $status,
            'invoices' => App::get(InvoiceService::class)->list($filters),
            'full' => $this->canFull(),
        ]);
    }

    public function invoiceForm(Request $request, ?string $id = null): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireInvoiceAccess();
        $invoice = $id !== null ? App::get(InvoiceService::class)->find($this->intParam($id)) : null;
        if ($id !== null && $invoice === null) {
            throw new HttpException(404);
        }
        if ($invoice !== null) {
            $this->assertClientAllowed((int) $invoice['client_id']);
        }
        return $this->view('finance/invoice_form', [
            'title' => $invoice ? 'Edit invoice' : 'New invoice',
            'invoice' => $invoice,
            'clients' => App::get(ClientService::class)->all($this->allowedClientIds()),
            'currencies' => App::get(CurrencyService::class)->common(),
            'nextNumber' => $invoice['invoice_number'] ?? App::get(InvoiceService::class)->nextNumber(),
            'defaultBank' => (string) App::settings()->get('invoice_bank_details', ''),
        ]);
    }

    public function saveInvoice(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireInvoiceAccess();
        $this->assertClientAllowed((int) $request->input('client_id'));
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
        $this->assertClientAllowed((int) $invoice['client_id']);
        $cur = App::get(CurrencyService::class);
        // Invoices are incoming money, measured in the incoming currency (e.g. AED). A CAD invoice paid
        // in CAD converts to AED; an AED invoice needs no rate. Null means type the rate by hand.
        $suggestedRate = $cur->rateToIncoming((string) $invoice['currency']);
        return $this->view('finance/invoice_view', ['title' => 'Invoice ' . $invoice['invoice_number'], 'invoice' => $invoice,
            'base' => $cur->incomingCurrency(), 'suggested_rate' => $suggestedRate, 'full' => $this->canFull()]);
    }

    public function invoicePdf(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $invoice = App::get(InvoiceService::class)->find($this->intParam($id)) ?? throw new HttpException(404);
        $this->assertClientAllowed((int) $invoice['client_id']);
        $html = \App\Core\View::render('finance/invoice_pdf', [
            'invoice' => $invoice,
            'company' => App::settings()->get('company_name', 'Crew'),
            'logo' => App::get(\App\Services\PayslipService::class)->logoDataUri(),
            'bank' => trim((string) ($invoice['bank_details'] ?? '')) !== '' ? (string) $invoice['bank_details'] : (string) App::settings()->get('invoice_bank_details', ''),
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
        // Name the file after the company (else client name, else invoice number): "Al Mignas Invoice.pdf"
        $who = trim((string) ($invoice['client_company'] ?? '')) ?: (trim((string) ($invoice['client_name'] ?? '')) ?: (string) $invoice['invoice_number']);
        $safe = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Za-z0-9 ._-]/', '', $who)));
        $fileName = ($safe !== '' ? $safe : (string) $invoice['invoice_number']) . ' Invoice.pdf';
        return new Response((string) $dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $fileName . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function markSent(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireInvoiceAccess();
        $this->assertClientAllowed((int) ($this->db()->fetchValue('SELECT client_id FROM invoices WHERE id = :id', ['id' => $this->intParam($id)]) ?: 0));
        App::get(InvoiceService::class)->markSent($this->intParam($id), $this->userId());
        return $this->redirect('/finance/invoices/' . $this->intParam($id), 'Invoice marked as sent.');
    }

    public function voidInvoice(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireInvoiceAccess();
        $this->assertClientAllowed((int) ($this->db()->fetchValue('SELECT client_id FROM invoices WHERE id = :id', ['id' => $this->intParam($id)]) ?: 0));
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
            'clients' => App::get(ClientService::class)->all(),
            'openInvoices' => App::get(InvoiceService::class)->list(['status' => 'sent']),
            'currencies' => App::get(CurrencyService::class)->common(),
            'categories' => PaymentService::OUT_CATEGORIES,
            'base' => App::get(CurrencyService::class)->base(),
            'incomingCurrency' => App::get(CurrencyService::class)->incomingCurrency(),
        ]);
    }

    public function savePayment(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $data = $request->all();
        // Recording against an invoice (e.g. from the invoice page) returns to that invoice.
        $backTo = !empty($data['invoice_id']) ? '/finance/invoices/' . (int) $data['invoice_id'] : '/finance/payments';
        if (!App::auth()->can('finance.manage')) {
            // accounts person: may ONLY record an incoming payment against one of their own invoices
            if (!App::auth()->can('finance.invoices')) {
                throw new HttpException(403);
            }
            $inv = $this->db()->fetch('SELECT id, client_id FROM invoices WHERE id = :id AND deleted_at IS NULL', ['id' => (int) ($data['invoice_id'] ?? 0)]);
            if ($inv === null) {
                throw new HttpException(403, 'You can only mark a payment against one of your invoices.');
            }
            $this->assertClientAllowed((int) $inv['client_id']);
            $data['direction'] = 'in'; // never an outgoing/turnover entry
            $backTo = '/finance/invoices/' . (int) $inv['id'];
        }
        App::get(PaymentService::class)->record($data, $this->userId());
        return $this->redirect($backTo, 'Payment recorded.');
    }

    public function deletePayment(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $pid = $this->intParam($id);
        $p = $this->db()->fetch('SELECT invoice_id FROM payments WHERE id = :id', ['id' => $pid]);
        $backTo = '/finance/payments';
        if (!App::auth()->can('finance.manage')) {
            if (!App::auth()->can('finance.invoices') || $p === null || empty($p['invoice_id'])) {
                throw new HttpException(403);
            }
            $this->assertClientAllowed((int) $this->db()->fetchValue('SELECT client_id FROM invoices WHERE id = :id', ['id' => (int) $p['invoice_id']]));
            $backTo = '/finance/invoices/' . (int) $p['invoice_id'];
        }
        App::get(PaymentService::class)->delete($pid, $this->userId());
        return $this->redirect($backTo, 'Payment removed.');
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

    // ---------------------------------------------------------------- recurring invoices
    public function recurring(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $editId = (int) $request->query('edit') ?: null;
        $svc = App::get(\App\Services\RecurringInvoiceService::class);
        return $this->view('finance/recurring', [
            'title' => 'Recurring invoices',
            'templates' => $svc->list(),
            'editing' => $editId ? $svc->find($editId) : null,
            'clients' => App::get(ClientService::class)->all(),
            'currencies' => App::get(CurrencyService::class)->common(),
        ]);
    }

    public function saveRecurring(Request $request): Response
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
        App::get(\App\Services\RecurringInvoiceService::class)->save($request->all(), $items, $id, $this->userId());
        return $this->redirect('/finance/recurring', $id ? 'Recurring invoice updated.' : 'Recurring invoice saved. The first draft will be raised on its next run date.');
    }

    public function toggleRecurring(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $rid = $this->intParam($id);
        $active = (int) ($this->db()->fetchValue('SELECT active FROM recurring_invoices WHERE id = :id', ['id' => $rid]) ?? 0) === 1;
        App::get(\App\Services\RecurringInvoiceService::class)->setActive($rid, !$active, $this->userId());
        return $this->redirect('/finance/recurring', $active ? 'Recurring invoice paused.' : 'Recurring invoice resumed.');
    }

    public function deleteRecurring(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        App::get(\App\Services\RecurringInvoiceService::class)->delete($this->intParam($id), $this->userId());
        return $this->redirect('/finance/recurring', 'Recurring invoice deleted.');
    }

    // ---------------------------------------------------------------- expenses (outgoing)
    public function expenses(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $period = $this->periodFrom($request);
        $rows = App::get(PaymentService::class)->list([
            'direction' => 'out',
            'from' => $period->start()->format('Y-m-d'),
            'to' => $period->end()->format('Y-m-d'),
        ]);
        $byCategory = [];
        $total = 0.0;
        foreach ($rows as $p) {
            $cat = (string) ($p['category'] ?: 'other');
            $byCategory[$cat] = ($byCategory[$cat] ?? 0) + (float) $p['base_amount'];
            $total += (float) $p['base_amount'];
        }
        arsort($byCategory);
        return $this->view('finance/expenses', [
            'title' => 'Expenses',
            'period' => $period,
            'expenses' => $rows,
            'byCategory' => $byCategory,
            'total' => round($total, 2),
            'currencies' => App::get(CurrencyService::class)->common(),
            'categories' => PaymentService::OUT_CATEGORIES,
            // owners (from Owner Drawings) so a CEO's variable monthly salary can be logged by name
            'owners' => $this->db()->fetchAll('SELECT name FROM owner_accounts WHERE active = 1 ORDER BY name'),
            'base' => App::get(CurrencyService::class)->base(),
        ]);
    }

    public function saveExpense(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $data = $request->all();
        $data['direction'] = 'out'; // this screen only records money going out
        App::get(PaymentService::class)->record($data, $this->userId());
        return $this->redirect('/finance/expenses', 'Expense recorded.');
    }

    private function periodFrom(Request $request): Period
    {
        $key = (string) $request->query('period', '');
        return preg_match('/^\d{4}-\d{2}$/', $key) ? Period::fromString($key) : Period::current();
    }

    // ---------------------------------------------------------------- salaries / payouts (off-payroll)
    public function salaries(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $period = $this->periodFrom($request);
        $svc = App::get(\App\Services\PayeeService::class);
        $editId = (int) $request->query('edit') ?: null;
        $openId = (int) $request->query('open') ?: null;
        return $this->view('finance/salaries', [
            'title' => 'Salaries & payouts',
            'period' => $period,
            'payees' => $svc->listForPeriod($period),
            'editing' => $editId ? $svc->find($editId) : null,
            'openPayee' => $openId ? $svc->find($openId) : null,
            'openPayouts' => $openId ? $svc->payouts($openId) : [],
            'categories' => PaymentService::OUT_CATEGORIES,
            'base' => App::get(CurrencyService::class)->base(),
        ]);
    }

    public function savePayee(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $id = (int) $request->input('id') ?: null;
        App::get(\App\Services\PayeeService::class)->save($request->all(), $id, $this->userId());
        return $this->redirect('/finance/salaries', $id ? 'Person updated.' : 'Person added. You can now record what they are paid.');
    }

    public function togglePayee(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $pid = $this->intParam($id);
        $active = (int) ($this->db()->fetchValue('SELECT active FROM payees WHERE id = :id', ['id' => $pid]) ?? 0) === 1;
        App::get(\App\Services\PayeeService::class)->setActive($pid, !$active, $this->userId());
        return $this->redirect('/finance/salaries', $active ? 'Marked inactive.' : 'Marked active.');
    }

    public function payPayee(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $pid = $this->intParam($id);
        App::get(\App\Services\PayeeService::class)->pay($pid, $request->all(), $this->userId());
        return $this->redirect('/finance/salaries?open=' . $pid, 'Payment to this person recorded.');
    }

    // ---------------------------------------------------------------- owner khata (CEO drawings)
    public function khata(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $svc = App::get(\App\Services\OwnerKhataService::class);
        $accounts = $svc->accounts();
        $uid = $this->userId();
        // default to the owner linked to me (so a CEO opens on their own khata), else the first
        $openId = (int) $request->query('open') ?: null;
        if ($openId === null) {
            $mine = $svc->forUser((int) $uid);
            $openId = $mine ? (int) $mine['id'] : ($accounts[0]['id'] ?? null);
        }
        $open = $openId ? $svc->find((int) $openId) : null;
        return $this->view('finance/khata', [
            'title' => 'Owner Drawings',
            'accounts' => $accounts,
            'open' => $open,
            'entries' => $open ? $svc->entries((int) $open['id']) : [],
            'canAddOpen' => $open ? $svc->canAddFor($open, (int) $uid) : false,
            'editing' => ($eid = (int) $request->query('edit')) ? $svc->find($eid) : null,
            'users' => App::auth()->can('finance.manage') ? $this->db()->fetchAll("SELECT id, name FROM users WHERE status = 'active' AND deleted_at IS NULL ORDER BY name") : [],
            'base' => App::get(CurrencyService::class)->base(),
        ]);
    }

    public function saveOwner(Request $request): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        $id = (int) $request->input('id') ?: null;
        App::get(\App\Services\OwnerKhataService::class)->saveAccount($request->all(), $id, $this->userId());
        return $this->redirect('/finance/khata', $id ? 'Owner updated.' : 'Owner khata created.');
    }

    public function addKhataEntry(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $svc = App::get(\App\Services\OwnerKhataService::class);
        $oid = $this->intParam($id);
        $account = $svc->find($oid) ?? throw new HttpException(404);
        if (!$svc->canAddFor($account, (int) $this->userId())) {
            throw new HttpException(403, 'You can only add entries to your own khata.');
        }
        $svc->addEntry($oid, $request->all(), $this->userId());
        return $this->redirect('/finance/khata?open=' . $oid, 'Entry added.');
    }

    public function deleteKhataEntry(Request $request, string $id): Response
    {
        if ($r = $this->guard()) {
            return $r;
        }
        $this->requireManage();
        App::get(\App\Services\OwnerKhataService::class)->deleteEntry($this->intParam($id), $this->userId());
        return $this->redirect('/finance/khata', 'Entry removed.');
    }
}
