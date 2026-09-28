<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\View;
use App\Exceptions\BusinessRuleException;
use App\Support\Money;
use App\Support\NumberToWords;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Renders payslips from payroll_items snapshots (never from the live employee
 * profile) and stores them in storage/payslips — outside the web root. They
 * are only served through authenticated download endpoints.
 */
class PayslipService
{
    /** @return array<string,mixed> */
    public function item(int $itemId): array
    {
        $item = App::db()->fetch(
            'SELECT i.*, r.period, r.status AS run_status FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id WHERE i.id = :id',
            ['id' => $itemId]
        );
        if ($item === null) {
            throw new BusinessRuleException('Payroll item not found.');
        }
        return $item;
    }

    public function fileName(array $item): string
    {
        $name = preg_replace('/[^A-Za-z0-9]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $item['employee_name']) ?: 'Employee');
        $month = (new \DateTimeImmutable($item['period'] . '-01'))->format('F_Y');
        return 'Payslip_' . trim((string) $name, '_') . '_' . $month . '.pdf';
    }

    public function isFinal(array $item): bool
    {
        return in_array($item['run_status'], PayrollLockService::LOCKED_STATUSES, true);
    }

    /** Builds the view model used by the PDF template. */
    public function viewData(array $item, bool $draft = false): array
    {
        $settings = App::settings();
        $lines = App::get(PayrollService::class)->lines((int) $item['id']);
        $earnings = array_values(array_filter($lines, fn ($l) => $l['kind'] === 'earning'));
        $deductions = array_values(array_filter($lines, fn ($l) => $l['kind'] === 'deduction'));
        // The reference payslip always shows the Income Tax row, even when zero.
        if (!array_filter($deductions, fn ($l) => $l['type'] === 'income_tax')) {
            array_unshift($deductions, ['label' => 'Income Tax', 'amount' => '0.00', 'type' => 'income_tax']);
        }
        if (Money::toMinor($item['rounding_adjustment']) !== 0) {
            $deductions[] = ['label' => 'Rounding Adjustment', 'amount' => Money::fromMinor(-Money::toMinor($item['rounding_adjustment'])), 'type' => 'rounding'];
        }
        $account = (string) ($item['iban'] ?: $item['account_number']);
        $masked = $account !== '' ? '•••• ' . substr(preg_replace('/\s+/', '', $account), -4) : '—';

        // exception leave dates + reasons, from the historical snapshot (never recomputed)
        $snapshot = json_decode((string) ($item['calculation_snapshot'] ?? ''), true);
        $exceptionDays = is_array($snapshot) ? (array) ($snapshot['attendance']['exception_days'] ?? []) : [];

        return [
            'item' => $item,
            'draft' => $draft,
            'exceptionDays' => $exceptionDays,
            'company' => [
                'name' => $settings->get('company_name'),
                'address' => $settings->get('company_address'),
                'phone' => $settings->get('company_phone'),
                'email' => $settings->get('company_email'),
                'website' => $settings->get('company_website'),
                'logo' => $this->logoDataUri(),
            ],
            'symbol' => $settings->get('currency_symbol', 'Rs.'),
            'earnings' => $earnings,
            'deductions' => $deductions,
            'maskedAccount' => $masked,
            'periodLabel' => period_label($item['period']),
            'generatedAt' => date('M d, Y'),
            'amountInWords' => NumberToWords::amount(
                Money::toMinor($item['net_salary']),
                (string) $settings->get('currency_major_name', 'Rupees'),
                (string) $settings->get('currency_minor_name', 'Paisa'),
                (string) $settings->get('amount_words_system', 'international')
            ),
        ];
    }

    public function renderHtml(array $item, bool $draft = false): string
    {
        return View::render('pdf/payslip', $this->viewData($item, $draft), null);
    }

    public function renderPdf(array $item, bool $draft = false): string
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'Helvetica');
        $options->set('chroot', base_path());
        $options->set('tempDir', storage_path('cache'));
        $options->set('fontCache', storage_path('cache'));
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->renderHtml($item, $draft), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        return (string) $dompdf->output();
    }

    /**
     * Generates and stores the payslip. Only finalized payrolls produce
     * stored payslips; earlier stages can be previewed as drafts.
     */
    public function generate(int $itemId, ?int $userId = null): string
    {
        $item = $this->item($itemId);
        if (!$this->isFinal($item)) {
            throw new BusinessRuleException('Payslips can only be generated after the payroll is finalized.');
        }
        $pdf = $this->renderPdf($item);
        $dir = storage_path('payslips/' . $item['period']);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create payslip directory.');
        }
        // unguessable file name; the public never gets a direct URL anyway
        $relative = $item['period'] . '/' . $item['id'] . '_' . bin2hex(random_bytes(12)) . '.pdf';
        if (file_put_contents(storage_path('payslips/' . $relative), $pdf, LOCK_EX) === false) {
            throw new \RuntimeException('Unable to write payslip file.');
        }
        if ($item['payslip_path']) {
            $this->deleteFile($item['payslip_path']);
        }
        App::db()->update('payroll_items', ['payslip_path' => $relative, 'payslip_generated_at' => date('Y-m-d H:i:s')], ['id' => $itemId]);
        App::audit()->log('payslip.generated', 'payroll_item', $itemId, 'Payslip generated for ' . $item['employee_name'] . ' — ' . period_label($item['period']), null, null, $userId);
        return $relative;
    }

    /** Returns the absolute path, generating the file if needed. */
    public function ensure(int $itemId, ?int $userId = null): string
    {
        $item = $this->item($itemId);
        if (!$item['payslip_path'] || !is_file(storage_path('payslips/' . $item['payslip_path']))) {
            $this->generate($itemId, $userId);
            $item = $this->item($itemId);
        }
        return storage_path('payslips/' . $item['payslip_path']);
    }

    /** @return array{generated:int,errors:list<string>} */
    public function generateForRun(int $runId, ?int $userId, bool $force = false): array
    {
        $ids = App::db()->fetchColumn(
            'SELECT id FROM payroll_items WHERE payroll_run_id = :r' . ($force ? '' : ' AND payslip_path IS NULL'),
            ['r' => $runId]
        );
        $generated = 0;
        $errors = [];
        foreach ($ids as $id) {
            try {
                $this->generate((int) $id, $userId);
                $generated++;
            } catch (\Throwable $e) {
                \App\Core\Logger::exception($e, ['payroll_item' => $id]);
                $errors[] = "Item #$id: " . ($e instanceof BusinessRuleException ? $e->getMessage() : 'PDF generation failed.');
            }
        }
        return ['generated' => $generated, 'errors' => $errors];
    }

    public function deleteFile(string $relative): void
    {
        $path = realpath(storage_path('payslips/' . $relative));
        $root = realpath(storage_path('payslips'));
        if ($path && $root && str_starts_with($path, $root . DIRECTORY_SEPARATOR) && is_file($path)) {
            @unlink($path);
        }
    }

    public function logoDataUri(): ?string
    {
        $custom = (string) App::settings()->get('company_logo', '');
        $candidates = [];
        if ($custom !== '') {
            $candidates[] = storage_path('uploads/company/' . basename($custom));
        }
        $candidates[] = base_path('public/assets/img/logo.png');
        foreach ($candidates as $file) {
            if (is_file($file)) {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'image/png';
                if (in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
                    return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($file));
                }
            }
        }
        return null;
    }
}
