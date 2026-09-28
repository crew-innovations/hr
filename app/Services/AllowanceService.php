<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;
use App\Support\Money;
use App\Support\Period;

/**
 * Health / travel (and any other) allowances granted to individual employees.
 *
 * Only employees HR assigns an allowance to have it. Per assignment:
 *  - requires_receipt = 0: monthly_amount is paid automatically with every
 *    salary from effective_from while the assignment is active.
 *  - requires_receipt = 1: the employee submits claims with receipts from the
 *    app; HR approves them (capped at monthly_amount per pay month, 0 = no
 *    limit) and the approved amount is paid with that month's salary.
 */
class AllowanceService
{
    public const RECEIPT_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    public const MAX_RECEIPT_BYTES = 10 * 1024 * 1024;
    public const MAX_RECEIPTS = 5;
    public const MAX_CLAIM_AGE_DAYS = 90;

    // ------------------------------------------------------------------ types
    /** @return list<array<string,mixed>> */
    public function types(bool $activeOnly = false): array
    {
        return App::db()->fetchAll('SELECT * FROM allowance_types' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY name');
    }

    public function saveType(array $input, ?int $id, ?int $userId): int
    {
        $data = Validator::validate($input, ['name' => 'required|max:100', 'code' => 'required|alpha_dash|max:20', 'description' => 'nullable|max:255']);
        $data['code'] = strtoupper($data['code']);
        $data['is_active'] = !empty($input['is_active']) ? 1 : 0;
        $dupe = App::db()->fetchValue('SELECT id FROM allowance_types WHERE code = :c AND id <> :id', ['c' => $data['code'], 'id' => (int) $id]);
        if ($dupe) {
            throw ValidationException::withMessage('code', 'Another allowance type already uses this code.');
        }
        if ($id === null) {
            $id = App::db()->insert('allowance_types', $data);
            App::audit()->log('allowance_type.created', 'allowance_type', $id, 'Allowance type created: ' . $data['name'], null, $data, $userId);
        } else {
            $old = App::db()->fetch('SELECT * FROM allowance_types WHERE id = :id', ['id' => $id]) ?? throw new BusinessRuleException('Allowance type not found.');
            App::db()->update('allowance_types', $data, ['id' => $id]);
            App::audit()->log('allowance_type.updated', 'allowance_type', $id, 'Allowance type updated: ' . $data['name'], $old, $data, $userId);
        }
        return $id;
    }

    // ------------------------------------------------------------------ assignments
    /** @return list<array<string,mixed>> all allowances of an employee (active and inactive) */
    public function forEmployee(int $employeeId): array
    {
        return App::db()->fetchAll(
            'SELECT a.*, t.name AS type_name, t.code AS type_code FROM employee_allowances a JOIN allowance_types t ON t.id = a.allowance_type_id
             WHERE a.employee_id = :e ORDER BY t.name',
            ['e' => $employeeId]
        );
    }

    /** @return list<array<string,mixed>> active allowances of an employee */
    public function activeForEmployee(int $employeeId): array
    {
        return array_values(array_filter($this->forEmployee($employeeId), fn ($a) => (int) $a['is_active'] === 1));
    }

    /** @return list<array<string,mixed>> active allowances the employee claims with receipts */
    public function claimable(int $employeeId): array
    {
        return array_values(array_filter($this->activeForEmployee($employeeId), fn ($a) => (int) $a['requires_receipt'] === 1));
    }

    public function hasAllowances(int $employeeId): bool
    {
        return (bool) App::db()->fetchValue(
            'SELECT 1 FROM employee_allowances WHERE employee_id = :e AND is_active = 1
             UNION SELECT 1 FROM allowance_claims WHERE employee_id = :e2 LIMIT 1',
            ['e' => $employeeId, 'e2' => $employeeId]
        );
    }

    /** Creates or updates the employee's allowance of one type. */
    public function assign(int $employeeId, array $input, ?int $userId): int
    {
        $data = Validator::validate($input, [
            'allowance_type_id' => 'required|int', 'monthly_amount' => 'required|money',
            'effective_from' => 'required|month', 'notes' => 'nullable|max:255',
        ], ['allowance_type_id' => 'Allowance', 'monthly_amount' => 'Amount', 'effective_from' => 'Starts from']);
        $type = App::db()->fetch('SELECT * FROM allowance_types WHERE id = :id', ['id' => $data['allowance_type_id']]);
        if ($type === null) {
            throw ValidationException::withMessage('allowance_type_id', 'Choose an allowance.');
        }
        $employee = App::db()->fetch('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId])
            ?? throw new BusinessRuleException('Employee not found.');
        $data['requires_receipt'] = !empty($input['requires_receipt']) ? 1 : 0;
        $data['is_active'] = !array_key_exists('is_active', $input) || !empty($input['is_active']) ? 1 : 0;
        if ($data['requires_receipt'] === 0 && Money::toMinor($data['monthly_amount']) <= 0) {
            throw ValidationException::withMessage('monthly_amount', 'Enter the fixed monthly amount (or tick "Receipts required").');
        }
        $old = App::db()->fetch('SELECT * FROM employee_allowances WHERE employee_id = :e AND allowance_type_id = :t', ['e' => $employeeId, 't' => $type['id']]);
        if ($old !== null) {
            App::db()->update('employee_allowances', $data, ['id' => $old['id']]);
            $id = (int) $old['id'];
        } else {
            $id = App::db()->insert('employee_allowances', $data + ['employee_id' => $employeeId, 'created_by' => $userId]);
        }
        $firstAffected = $old !== null ? min((string) $old['effective_from'], $data['effective_from']) : $data['effective_from'];
        App::get(PayrollLockService::class)->markDirty(null, $firstAffected);
        App::audit()->log($old ? 'allowance.updated' : 'allowance.assigned', 'employee', $employeeId,
            $type['name'] . ($old ? ' updated for ' : ' assigned to ') . $employee['full_name'], $old, $data, $userId);
        if ($old === null && $data['is_active']) {
            App::get(NotifyService::class)->toEmployee($employeeId, $type['name'] . ' added to your salary',
                $data['requires_receipt']
                    ? 'Submit your receipts in the app under Allowances.' . (Money::toMinor($data['monthly_amount']) > 0 ? ' Monthly limit: ' . money($data['monthly_amount']) . '.' : '')
                    : money($data['monthly_amount']) . ' per month from ' . period_label($data['effective_from']) . '.',
                '/portal/allowances');
        }
        return $id;
    }

    // ------------------------------------------------------------------ claims
    /**
     * @param list<array<string,mixed>> $files normalised $_FILES entries
     */
    public function submitClaim(int $employeeId, array $input, array $files, ?int $userId): int
    {
        $data = Validator::validate($input, [
            'allowance_type_id' => 'required|int', 'expense_date' => 'required|date',
            'amount' => 'required|money|min_value:1', 'description' => 'required|max:500',
        ], ['allowance_type_id' => 'Allowance', 'expense_date' => 'Expense date', 'description' => 'Details']);
        $assignment = null;
        foreach ($this->claimable($employeeId) as $a) {
            if ((int) $a['allowance_type_id'] === $data['allowance_type_id']) {
                $assignment = $a;
            }
        }
        if ($assignment === null) {
            throw ValidationException::withMessage('allowance_type_id', 'You cannot claim this allowance.');
        }
        $today = date('Y-m-d');
        if ($data['expense_date'] > $today) {
            throw ValidationException::withMessage('expense_date', 'The expense date cannot be in the future.');
        }
        if ($data['expense_date'] < date('Y-m-d', strtotime('-' . self::MAX_CLAIM_AGE_DAYS . ' days'))) {
            throw ValidationException::withMessage('expense_date', 'Expenses older than ' . self::MAX_CLAIM_AGE_DAYS . ' days cannot be claimed.');
        }
        if (substr($data['expense_date'], 0, 7) < $assignment['effective_from']) {
            throw ValidationException::withMessage('expense_date', 'Your ' . $assignment['type_name'] . ' starts from ' . period_label($assignment['effective_from']) . '.');
        }
        $limit = Money::toMinor($assignment['monthly_amount']);
        if ($limit > 0 && Money::toMinor($data['amount']) > $limit) {
            throw ValidationException::withMessage('amount', 'The amount is more than your monthly limit of ' . money($assignment['monthly_amount']) . '.');
        }
        $files = array_values(array_filter($files, fn ($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if (!$files) {
            throw ValidationException::withMessage('receipts', 'Attach at least one receipt (photo or PDF).');
        }
        if (count($files) > self::MAX_RECEIPTS) {
            throw ValidationException::withMessage('receipts', 'Attach at most ' . self::MAX_RECEIPTS . ' files.');
        }
        $checked = array_map(fn ($f) => $this->checkReceipt($f), $files);

        $stored = [];
        try {
            return App::db()->transaction(function (Database $db) use ($employeeId, $data, $files, $checked, $userId, $assignment, &$stored): int {
                $id = $db->insert('allowance_claims', $data + ['employee_id' => $employeeId, 'submitted_by' => $userId]);
                foreach ($files as $i => $file) {
                    [$relative, $mime, $size, $gzip] = $this->storeReceipt($employeeId, $file, $checked[$i]);
                    $stored[] = $relative;
                    $db->insert('allowance_claim_receipts', [
                        'claim_id' => $id, 'file_path' => $relative,
                        'original_name' => mb_substr(basename((string) $file['name']), 0, 255),
                        'mime_type' => $mime, 'file_size' => $size, 'stored_gzip' => $gzip,
                    ]);
                }
                $name = (string) $db->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $employeeId]);
                $what = $assignment['type_name'] . ' claim: ' . money($data['amount']) . ' (' . format_date($data['expense_date'], 'd M') . ')';
                App::audit()->log('allowance_claim.submitted', 'allowance_claim', $id, $name . ' submitted ' . $what, null, $data, $userId);
                App::get(NotifyService::class)->toPermission('allowances.manage', $what . ' — ' . $name, mb_substr($data['description'], 0, 120), '/allowances');
                if (App::settings()->bool('slack_leave_alerts')) {
                    App::get(SlackService::class)->toChannel(':receipt: *' . $name . '* submitted a ' . $what . ' — "' . mb_substr($data['description'], 0, 150) . '"');
                }
                return $id;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $relative) {
                @unlink(storage_path('uploads/receipts/' . $relative));
            }
            throw $e;
        }
    }

    /** @return string sniffed MIME type */
    private function checkReceipt(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ValidationException::withMessage('receipts', ($file['error'] ?? null) === UPLOAD_ERR_INI_SIZE ? 'A receipt file is too large (max 10 MB).' : 'A receipt upload failed. Please try again.');
        }
        if ((int) $file['size'] > self::MAX_RECEIPT_BYTES) {
            throw ValidationException::withMessage('receipts', 'Each receipt may be at most 10 MB.');
        }
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($file['tmp_name'])) {
            throw ValidationException::withMessage('receipts', 'Invalid upload.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!isset(self::RECEIPT_MIMES[$mime]) || !in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
            throw ValidationException::withMessage('receipts', 'Receipts must be photos (JPG, PNG, WEBP) or PDF files.');
        }
        return $mime;
    }

    /** @return array{0:string,1:string,2:int,3:int} [relative path, mime, stored size, stored_gzip] */
    private function storeReceipt(int $employeeId, array $file, string $mime): array
    {
        $compressor = App::get(FileCompressor::class);
        if ($mime !== 'application/pdf') {
            $mime = $compressor->image($file['tmp_name'], $mime, FileCompressor::DOCUMENT_MAX_PX, FileCompressor::DOCUMENT_QUALITY);
        }
        $dir = storage_path('uploads/receipts/' . $employeeId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Receipt directory is not writable.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::RECEIPT_MIMES[$mime];
        $moved = PHP_SAPI === 'cli' ? rename($file['tmp_name'], "$dir/$name") : move_uploaded_file($file['tmp_name'], "$dir/$name");
        if (!$moved) {
            throw new \RuntimeException('Unable to store the receipt.');
        }
        @chmod("$dir/$name", 0640);
        $gzip = $mime === 'application/pdf' && $compressor->gzipInPlace("$dir/$name") ? FileCompressor::GZIP_YES : FileCompressor::GZIP_CHECKED;
        clearstatcache(true, "$dir/$name");
        return [$employeeId . '/' . $name, $mime, (int) filesize("$dir/$name"), $gzip];
    }

    public function receiptPath(array $receipt): ?string
    {
        if (!preg_match('#^\d+/[a-f0-9]{32}\.(pdf|jpg|png|webp)$#', (string) $receipt['file_path'])) {
            return null;
        }
        $path = storage_path('uploads/receipts/' . $receipt['file_path']);
        return is_file($path) ? $path : null;
    }

    /** @return array<string,mixed> */
    public function claim(int $claimId): array
    {
        $c = App::db()->fetch(
            'SELECT c.*, t.name AS type_name, e.full_name, e.employee_code, u.name AS reviewer,
                    a.monthly_amount AS limit_amount, a.requires_receipt
             FROM allowance_claims c JOIN allowance_types t ON t.id = c.allowance_type_id JOIN employees e ON e.id = c.employee_id
             LEFT JOIN employee_allowances a ON a.employee_id = c.employee_id AND a.allowance_type_id = c.allowance_type_id
             LEFT JOIN users u ON u.id = c.reviewed_by WHERE c.id = :id',
            ['id' => $claimId]
        );
        if ($c === null) {
            throw new BusinessRuleException('Claim not found.');
        }
        return $c;
    }

    /** @return list<array<string,mixed>> */
    public function receipts(int $claimId): array
    {
        return App::db()->fetchAll('SELECT * FROM allowance_claim_receipts WHERE claim_id = :c ORDER BY id', ['c' => $claimId]);
    }

    /** @return array<int,list<array<string,mixed>>> receipts keyed by claim id */
    public function receiptsFor(array $claimIds): array
    {
        if (!$claimIds) {
            return [];
        }
        [$in, $params] = Database::in(array_map('intval', $claimIds), 'c');
        $out = [];
        foreach (App::db()->fetchAll("SELECT * FROM allowance_claim_receipts WHERE claim_id IN $in ORDER BY id", $params) as $r) {
            $out[(int) $r['claim_id']][] = $r;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function claims(array $filters = [], int $limit = 200): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $where[] = 'c.status = :s';
            $params['s'] = $filters['status'];
        }
        if (!empty($filters['employee_id'])) {
            $where[] = 'c.employee_id = :e';
            $params['e'] = (int) $filters['employee_id'];
        }
        $order = ($filters['status'] ?? '') === 'pending' ? 'c.id ASC' : 'c.id DESC';
        return App::db()->fetchAll(
            'SELECT c.*, t.name AS type_name, e.full_name, e.employee_code, u.name AS reviewer, a.monthly_amount AS limit_amount
             FROM allowance_claims c JOIN allowance_types t ON t.id = c.allowance_type_id JOIN employees e ON e.id = c.employee_id
             LEFT JOIN employee_allowances a ON a.employee_id = c.employee_id AND a.allowance_type_id = c.allowance_type_id
             LEFT JOIN users u ON u.id = c.reviewed_by WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT " . max(1, $limit),
            $params
        );
    }

    /** Approved amount of one allowance already assigned to a pay month (paisa). */
    public function approvedTotal(int $employeeId, int $typeId, string $period, ?int $exceptClaimId = null): int
    {
        return Money::toMinor((string) App::db()->fetchValue(
            "SELECT COALESCE(SUM(approved_amount), 0) FROM allowance_claims
             WHERE employee_id = :e AND allowance_type_id = :t AND pay_period = :p AND status = 'approved' AND id <> :x",
            ['e' => $employeeId, 't' => $typeId, 'p' => $period, 'x' => (int) $exceptClaimId]
        ));
    }

    /** First pay month (from the expense month onwards) whose payroll is still open. */
    public function defaultPayPeriod(string $expenseDate): string
    {
        $lock = App::get(PayrollLockService::class);
        $period = Period::fromDate($expenseDate);
        $current = Period::current();
        if ($period->compare($current) < 0 && $lock->isLocked($period)) {
            $period = $period->next();
        }
        for ($i = 0; $i < 24 && $lock->isLocked($period); $i++) {
            $period = $period->next();
        }
        return $period->key();
    }

    /** Remaining monthly limit for a claim's allowance in a pay month (null = no limit). */
    public function remainingLimit(array $claim, string $period): ?int
    {
        $limit = Money::toMinor($claim['limit_amount'] ?? '0');
        if ($limit <= 0) {
            return null;
        }
        return max(0, $limit - $this->approvedTotal((int) $claim['employee_id'], (int) $claim['allowance_type_id'], $period, (int) $claim['id']));
    }

    public function approve(int $claimId, array $input, ?int $reviewerId): void
    {
        App::db()->transaction(function (Database $db) use ($claimId, $input, $reviewerId): void {
            $claim = $this->claim($claimId);
            if ($claim['status'] !== 'pending') {
                throw new BusinessRuleException('This claim has already been ' . $claim['status'] . '.');
            }
            $data = Validator::validate($input + ['approved_amount' => $claim['amount']], [
                'approved_amount' => 'required|money|min_value:1', 'pay_period' => 'nullable|month', 'note' => 'nullable|max:500',
            ], ['approved_amount' => 'Approved amount', 'pay_period' => 'Pay with salary of']);
            $period = $data['pay_period'] ?: $this->defaultPayPeriod($claim['expense_date']);
            App::get(PayrollLockService::class)->assertUnlocked($period, 'Payroll for ' . period_label($period) . ' is finalized. Choose a later month to pay this claim.');
            $amount = Money::toMinor($data['approved_amount']);
            if ($amount > Money::toMinor($claim['amount'])) {
                throw ValidationException::withMessage('approved_amount', 'The approved amount cannot be more than the claimed amount.');
            }
            $remaining = $this->remainingLimit($claim, $period);
            if ($remaining !== null && $amount > $remaining) {
                throw ValidationException::withMessage('approved_amount', sprintf(
                    'Only %s of the %s monthly limit is left for %s.', Money::format($remaining), money($claim['limit_amount']), period_label($period)
                ));
            }
            $db->update('allowance_claims', [
                'status' => 'approved', 'approved_amount' => Money::fromMinor($amount), 'pay_period' => $period,
                'review_note' => $data['note'], 'reviewed_by' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'),
            ], ['id' => $claimId]);
            App::get(PayrollLockService::class)->markDirty($period);
            App::audit()->log('allowance_claim.approved', 'allowance_claim', $claimId,
                $claim['type_name'] . ' claim of ' . $claim['full_name'] . ' approved: ' . Money::format($amount) . ' in ' . period_label($period), null, $data + ['pay_period' => $period], $reviewerId);
            App::get(NotifyService::class)->toEmployee((int) $claim['employee_id'],
                $claim['type_name'] . ' approved: ' . Money::format($amount),
                'It will be paid with your ' . period_label($period) . ' salary.' . ($data['note'] ? ' ' . $data['note'] : ''), '/portal/allowances');
        });
    }

    public function reject(int $claimId, string $note, ?int $reviewerId): void
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessage('note', 'Tell the employee why the claim is rejected.');
        }
        $claim = $this->claim($claimId);
        if ($claim['status'] !== 'pending') {
            throw new BusinessRuleException('This claim has already been ' . $claim['status'] . '.');
        }
        App::db()->update('allowance_claims', [
            'status' => 'rejected', 'review_note' => mb_substr($note, 0, 500), 'reviewed_by' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $claimId]);
        App::audit()->log('allowance_claim.rejected', 'allowance_claim', $claimId, $claim['type_name'] . ' claim of ' . $claim['full_name'] . ' rejected', null, ['note' => $note], $reviewerId);
        App::get(NotifyService::class)->toEmployee((int) $claim['employee_id'], $claim['type_name'] . ' claim not approved (' . money($claim['amount']) . ')', $note, '/portal/allowances');
    }

    public function cancel(int $claimId, int $employeeId, ?int $userId): void
    {
        $claim = App::db()->fetch('SELECT * FROM allowance_claims WHERE id = :id AND employee_id = :e', ['id' => $claimId, 'e' => $employeeId]);
        if ($claim === null || $claim['status'] !== 'pending') {
            throw new BusinessRuleException('Only pending claims can be cancelled.');
        }
        App::db()->update('allowance_claims', ['status' => 'cancelled'], ['id' => $claimId]);
        App::audit()->log('allowance_claim.cancelled', 'allowance_claim', $claimId, 'Allowance claim cancelled by employee', null, null, $userId);
    }

    // ------------------------------------------------------------------ payroll
    /**
     * Allowance earnings for a payroll month.
     *
     * @return array{adjustments:list<array<string,mixed>>,warnings:list<string>,snapshot:list<array<string,mixed>>}
     */
    public function forPayroll(int $employeeId, Period $period): array
    {
        $key = $period->key();
        $adjustments = [];
        $snapshot = [];
        $assignments = [];
        foreach ($this->forEmployee($employeeId) as $a) {
            $assignments[(int) $a['allowance_type_id']] = $a;
            if ((int) $a['is_active'] !== 1 || (int) $a['requires_receipt'] === 1 || $a['effective_from'] > $key) {
                continue;
            }
            $amount = Money::toMinor($a['monthly_amount']);
            if ($amount > 0) {
                $adjustments[] = ['id' => null, 'source' => 'allowance', 'kind' => 'earning', 'type' => 'allowance', 'label' => $a['type_name'], 'amount' => $amount];
                $snapshot[] = ['type' => $a['type_name'], 'basis' => 'fixed', 'amount' => Money::fromMinor($amount)];
            }
        }
        // Approved claims are paid even if the allowance was switched off afterwards.
        $rows = App::db()->fetchAll(
            "SELECT c.allowance_type_id, t.name, SUM(c.approved_amount) AS total, COUNT(*) AS n FROM allowance_claims c
             JOIN allowance_types t ON t.id = c.allowance_type_id
             WHERE c.employee_id = :e AND c.pay_period = :p AND c.status = 'approved' GROUP BY c.allowance_type_id, t.name ORDER BY t.name",
            ['e' => $employeeId, 'p' => $key]
        );
        $warnings = [];
        foreach ($rows as $row) {
            $amount = Money::toMinor($row['total']);
            $limit = Money::toMinor($assignments[(int) $row['allowance_type_id']]['monthly_amount'] ?? '0');
            if ($limit > 0 && $amount > $limit) {
                $warnings[] = sprintf('%s claims (%s) exceed the monthly limit; %s paid.', $row['name'], Money::format($amount), Money::format($limit));
                $amount = $limit;
            }
            if ($amount > 0) {
                $adjustments[] = ['id' => null, 'source' => 'allowance', 'kind' => 'earning', 'type' => 'allowance', 'label' => $row['name'] . ' (receipts)', 'amount' => $amount];
                $snapshot[] = ['type' => $row['name'], 'basis' => 'receipts', 'claims' => (int) $row['n'], 'amount' => Money::fromMinor($amount)];
            }
        }
        $pending = (int) App::db()->fetchValue(
            "SELECT COUNT(*) FROM allowance_claims WHERE employee_id = :e AND status = 'pending' AND expense_date <= :end",
            ['e' => $employeeId, 'end' => $period->end()->format('Y-m-d')]
        );
        if ($pending > 0) {
            $warnings[] = $pending . ' allowance claim(s) are waiting for approval and are not included.';
        }
        return ['adjustments' => $adjustments, 'warnings' => $warnings, 'snapshot' => $snapshot];
    }

    public function pendingCount(): int
    {
        return (int) App::db()->fetchValue("SELECT COUNT(*) FROM allowance_claims WHERE status = 'pending'");
    }
}
