<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;

/**
 * Out-of-pocket reimbursements.
 *
 * An allowed employee logs money they spent from their own pocket for the company
 * (tea, food for the team, small supplies). The claim is submitted to HR:
 *   pending  -> waiting for HR
 *   approved -> the company owes the employee this amount (shown on both sides)
 *   paid     -> HR has paid it back; owed drops to zero
 *   rejected -> HR declined it
 *   cancelled-> the employee withdrew it while still pending
 *
 * Access is per-employee (employees.reimbursement_access), off by default, set on the
 * employee form. Amounts are in the company's own currency (the outgoing/base currency).
 */
final class ReimbursementService
{
    /** Spend categories shown in the picker. */
    public const CATEGORIES = [
        'food' => 'Food',
        'tea' => 'Tea / snacks',
        'travel' => 'Travel / fuel',
        'supplies' => 'Office supplies',
        'other' => 'Other',
    ];

    public const MAX_CLAIM_AGE_DAYS = 120;

    /** Accepted receipt types (photo or PDF of the bill). */
    public const RECEIPT_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    public const MAX_RECEIPT_BYTES = 10 * 1024 * 1024;

    public function categoryLabel(?string $code): string
    {
        return self::CATEGORIES[(string) $code] ?? ucfirst((string) $code);
    }

    // ---------------------------------------------------------------- access
    /** Whether this employee is allowed to log reimbursements. */
    public function hasAccess(int $employeeId): bool
    {
        if ($employeeId <= 0) {
            return false;
        }
        return (int) App::db()->fetchValue(
            'SELECT reimbursement_access FROM employees WHERE id = :id AND deleted_at IS NULL',
            ['id' => $employeeId]
        ) === 1;
    }

    // ---------------------------------------------------------------- employee side
    /**
     * @param array<string,mixed>|null $file one optional receipt ($_FILES-style entry), photo or PDF
     * @return array<string,mixed> the created claim
     */
    public function submit(int $employeeId, array $input, ?int $userId, ?array $file = null): array
    {
        if (!$this->hasAccess($employeeId)) {
            throw new BusinessRuleException('You are not allowed to add reimbursements. Please contact HR.');
        }
        $data = Validator::validate($input, [
            'spent_on' => 'required|date',
            'amount' => 'required|money|min_value:1',
            'category' => 'nullable|max:30',
            'note' => 'nullable|max:500',
        ]);
        $spent = substr((string) $data['spent_on'], 0, 10);
        if ($spent > date('Y-m-d')) {
            throw ValidationException::withMessage('spent_on', 'The date cannot be in the future.');
        }
        if ($spent < date('Y-m-d', strtotime('-' . self::MAX_CLAIM_AGE_DAYS . ' days'))) {
            throw ValidationException::withMessage('spent_on', 'That expense is too old to claim (over ' . self::MAX_CLAIM_AGE_DAYS . ' days). Please contact HR.');
        }
        $category = array_key_exists((string) ($data['category'] ?? ''), self::CATEGORIES) ? (string) $data['category'] : 'other';
        $amount = (float) \App\Support\Money::fromMinor(\App\Support\Money::toMinor($data['amount']));

        // Optional receipt: validate before inserting so a bad file fails cleanly.
        $hasFile = $file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $mime = $hasFile ? $this->checkReceipt($file) : null;

        $id = App::db()->insert('reimbursements', [
            'employee_id' => $employeeId,
            'spent_on' => $spent,
            'amount' => $amount,
            'category' => $category,
            'note' => trim((string) ($data['note'] ?? '')) !== '' ? trim((string) $data['note']) : null,
            'status' => 'pending',
            'submitted_by' => $userId,
        ]);

        if ($hasFile) {
            try {
                [$relative, $storedMime, , $gzip] = $this->storeReceipt($employeeId, $file, (string) $mime);
                App::db()->update('reimbursements', [
                    'receipt_path' => $relative,
                    'receipt_mime' => $storedMime,
                    'receipt_name' => mb_substr((string) ($file['name'] ?? 'receipt'), 0, 255),
                    'receipt_gzip' => $gzip,
                ], ['id' => $id]);
            } catch (\Throwable $e) {
                App::db()->delete('reimbursements', ['id' => $id]);
                throw $e;
            }
        }
        App::audit()->log('reimbursement.submitted', 'reimbursement', $id, 'Reimbursement submitted: ' . money($amount), null, null, $userId);

        $name = (string) App::db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $employeeId]);
        $this->notify(fn () => App::get(NotifyService::class)->toPermission(
            'reimbursements.manage',
            'Reimbursement to approve',
            $name . ' logged ' . money($amount) . ' (' . $this->categoryLabel($category) . ') they spent from their own pocket.',
            '/reimbursements'
        ));

        return $this->claim($id) ?? [];
    }

    /** The employee withdraws their own claim while it is still pending. */
    public function cancel(int $id, int $employeeId): void
    {
        $claim = $this->claim($id);
        if ($claim === null || (int) $claim['employee_id'] !== $employeeId) {
            throw new BusinessRuleException('Reimbursement not found.');
        }
        if ($claim['status'] !== 'pending') {
            throw new BusinessRuleException('Only a pending reimbursement can be cancelled.');
        }
        App::db()->update('reimbursements', ['status' => 'cancelled'], ['id' => $id]);
        App::audit()->log('reimbursement.cancelled', 'reimbursement', $id, 'Reimbursement cancelled by employee', $claim, null);
    }

    // ---------------------------------------------------------------- HR side
    public function approve(int $id, ?int $userId, ?string $note = null): void
    {
        $claim = $this->requirePending($id);
        App::db()->update('reimbursements', [
            'status' => 'approved',
            'review_note' => $this->clean($note),
            'reviewed_by' => $userId,
            'reviewed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id]);
        App::audit()->log('reimbursement.approved', 'reimbursement', $id, 'Reimbursement approved: ' . money((float) $claim['amount']), $claim, null, $userId);
        $this->notify(fn () => App::get(NotifyService::class)->toEmployee(
            (int) $claim['employee_id'],
            'Reimbursement approved',
            'Your ' . money((float) $claim['amount']) . ' reimbursement was approved. The company owes you this until it is paid.',
            '/portal/reimbursements'
        ));
    }

    public function reject(int $id, ?int $userId, ?string $note = null): void
    {
        $claim = $this->requirePending($id);
        App::db()->update('reimbursements', [
            'status' => 'rejected',
            'review_note' => $this->clean($note),
            'reviewed_by' => $userId,
            'reviewed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id]);
        App::audit()->log('reimbursement.rejected', 'reimbursement', $id, 'Reimbursement rejected: ' . money((float) $claim['amount']), $claim, null, $userId);
        $this->notify(fn () => App::get(NotifyService::class)->toEmployee(
            (int) $claim['employee_id'],
            'Reimbursement declined',
            'Your ' . money((float) $claim['amount']) . ' reimbursement was not approved.' . ($this->clean($note) ? ' Note: ' . $this->clean($note) : ''),
            '/portal/reimbursements'
        ));
    }

    /** HR has paid the employee back: owed drops to zero on both sides. */
    public function markPaid(int $id, ?int $userId): void
    {
        $claim = $this->claim($id);
        if ($claim === null) {
            throw new BusinessRuleException('Reimbursement not found.');
        }
        if ($claim['status'] !== 'approved') {
            throw new BusinessRuleException('Only an approved reimbursement can be marked as paid.');
        }
        App::db()->update('reimbursements', [
            'status' => 'paid',
            'paid_by' => $userId,
            'paid_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id]);
        App::audit()->log('reimbursement.paid', 'reimbursement', $id, 'Reimbursement paid: ' . money((float) $claim['amount']), $claim, null, $userId);
        $this->notify(fn () => App::get(NotifyService::class)->toEmployee(
            (int) $claim['employee_id'],
            'Reimbursement paid',
            money((float) $claim['amount']) . ' has been paid back to you. Thank you!',
            '/portal/reimbursements'
        ));
    }

    // ---------------------------------------------------------------- reads
    /** @return array<string,mixed>|null */
    public function claim(int $id): ?array
    {
        return App::db()->fetch(
            'SELECT r.*, e.full_name, e.employee_code FROM reimbursements r JOIN employees e ON e.id = r.employee_id WHERE r.id = :id',
            ['id' => $id]
        ) ?: null;
    }

    /** @return list<array<string,mixed>> this employee's own claims, newest first */
    public function forEmployee(int $employeeId): array
    {
        return App::db()->fetchAll(
            'SELECT * FROM reimbursements WHERE employee_id = :e ORDER BY created_at DESC, id DESC',
            ['e' => $employeeId]
        );
    }

    /** Amount the company currently owes this employee (approved and not yet paid). */
    public function owedForEmployee(int $employeeId): float
    {
        return (float) App::db()->fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM reimbursements WHERE employee_id = :e AND status = 'approved'",
            ['e' => $employeeId]
        );
    }

    /**
     * HR queue filtered by status ('pending'|'approved'|'paid'|'rejected'|'cancelled'|'all').
     * @return list<array<string,mixed>>
     */
    public function queue(string $status = 'pending'): array
    {
        $where = $status === 'all' ? '' : ' WHERE r.status = :s';
        $params = $status === 'all' ? [] : ['s' => $status];
        return App::db()->fetchAll(
            'SELECT r.*, e.full_name, e.employee_code FROM reimbursements r JOIN employees e ON e.id = r.employee_id'
            . $where . ' ORDER BY r.created_at DESC, r.id DESC',
            $params
        );
    }

    /** @return array<string,int> counts keyed by status */
    public function counts(): array
    {
        return array_map('intval', array_column(
            App::db()->fetchAll('SELECT status, COUNT(*) c FROM reimbursements GROUP BY status'),
            'c',
            'status'
        ));
    }

    public function pendingCount(): int
    {
        return (int) App::db()->fetchValue("SELECT COUNT(*) FROM reimbursements WHERE status = 'pending'");
    }

    /** Total the company owes across everyone (approved, unpaid). */
    public function owedTotal(): float
    {
        return (float) App::db()->fetchValue("SELECT COALESCE(SUM(amount), 0) FROM reimbursements WHERE status = 'approved'");
    }

    /**
     * Amount owed per employee (approved, unpaid), newest activity first. Empty when nothing is owed.
     * @return list<array<string,mixed>>
     */
    public function owedByEmployee(): array
    {
        return App::db()->fetchAll(
            "SELECT e.id AS employee_id, e.full_name, e.employee_code,
                    COALESCE(SUM(r.amount), 0) AS owed, COUNT(*) AS items
             FROM reimbursements r JOIN employees e ON e.id = r.employee_id
             WHERE r.status = 'approved'
             GROUP BY e.id, e.full_name, e.employee_code
             ORDER BY owed DESC"
        );
    }

    // ---------------------------------------------------------------- receipts (optional)
    /** @param array<string,mixed> $file @return string the detected mime */
    private function checkReceipt(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ValidationException::withMessage('receipt', ($file['error'] ?? null) === UPLOAD_ERR_INI_SIZE ? 'The receipt file is too large (max 10 MB).' : 'The receipt upload failed. Please try again.');
        }
        if ((int) $file['size'] > self::MAX_RECEIPT_BYTES) {
            throw ValidationException::withMessage('receipt', 'The receipt may be at most 10 MB.');
        }
        if (PHP_SAPI !== 'cli' && !is_uploaded_file((string) $file['tmp_name'])) {
            throw ValidationException::withMessage('receipt', 'Invalid upload.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!isset(self::RECEIPT_MIMES[$mime]) || !in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
            throw ValidationException::withMessage('receipt', 'The receipt must be a photo (JPG, PNG, WEBP) or a PDF.');
        }
        return $mime;
    }

    /** @param array<string,mixed> $file @return array{0:string,1:string,2:int,3:int} [relative path, mime, size, gzip] */
    private function storeReceipt(int $employeeId, array $file, string $mime): array
    {
        $compressor = App::get(FileCompressor::class);
        if ($mime !== 'application/pdf') {
            $mime = $compressor->image((string) $file['tmp_name'], $mime, FileCompressor::DOCUMENT_MAX_PX, FileCompressor::DOCUMENT_QUALITY);
        }
        $dir = storage_path('uploads/receipts/' . $employeeId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Receipt directory is not writable.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::RECEIPT_MIMES[$mime];
        $moved = PHP_SAPI === 'cli' ? rename((string) $file['tmp_name'], "$dir/$name") : move_uploaded_file((string) $file['tmp_name'], "$dir/$name");
        if (!$moved) {
            throw new \RuntimeException('Unable to store the receipt.');
        }
        @chmod("$dir/$name", 0640);
        $gzip = $mime === 'application/pdf' && $compressor->gzipInPlace("$dir/$name") ? FileCompressor::GZIP_YES : FileCompressor::GZIP_CHECKED;
        clearstatcache(true, "$dir/$name");
        return [$employeeId . '/' . $name, $mime, (int) filesize("$dir/$name"), $gzip];
    }

    /** Absolute path to a stored receipt, or null if the row has none / the path looks wrong. */
    public function receiptPath(array $claim): ?string
    {
        $rel = (string) ($claim['receipt_path'] ?? '');
        if (!preg_match('#^\d+/[a-f0-9]{32}\.(pdf|jpg|png|webp)$#', $rel)) {
            return null;
        }
        $path = storage_path('uploads/receipts/' . $rel);
        return is_file($path) ? $path : null;
    }

    // ---------------------------------------------------------------- helpers
    private function requirePending(int $id): array
    {
        $claim = $this->claim($id);
        if ($claim === null) {
            throw new BusinessRuleException('Reimbursement not found.');
        }
        if ($claim['status'] !== 'pending') {
            throw new BusinessRuleException('This reimbursement has already been reviewed.');
        }
        return $claim;
    }

    private function clean(?string $note): ?string
    {
        $note = trim((string) $note);
        return $note !== '' ? mb_substr($note, 0, 500) : null;
    }

    /** Notifications must never break the main action. */
    private function notify(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            // best-effort only
        }
    }
}
