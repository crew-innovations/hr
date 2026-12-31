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
 * Allowances are set in each employee's salary record (SalaryService):
 *  - fixed: the amount is paid automatically with every salary;
 *  - with receipts: the employee uploads receipts in the app. By default the
 *    claim is added to the next open salary straight away (up to the monthly
 *    amount, 0 = no limit); HR can reverse it until payroll is finalized.
 *    With automatic payment switched off, HR approves each claim.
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
        $data['tax_exempt_medical'] = !empty($input['tax_exempt_medical']) ? 1 : 0;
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

    // ------------------------------------------------------------------ allowances of an employee (from the salary record)
    /** @return list<array<string,mixed>> lines of a salary record, in the shape the screens use */
    private function lines(?array $structure): array
    {
        if ($structure === null) {
            return [];
        }
        return array_map(fn ($l) => $l + [
            'monthly_amount' => $l['amount'], 'is_active' => 1, 'effective_from' => substr((string) $structure['effective_from'], 0, 7),
        ], App::get(SalaryService::class)->allowances((int) $structure['id']));
    }

    /** @return list<array<string,mixed>> the employee's allowances in the salary record that applies today */
    public function forEmployee(int $employeeId): array
    {
        return $this->lines(App::get(SalaryService::class)->current($employeeId));
    }

    /** @return list<array<string,mixed>> */
    public function activeForEmployee(int $employeeId): array
    {
        return $this->forEmployee($employeeId);
    }

    /** @return list<array<string,mixed>> allowances the employee is paid from receipts */
    public function claimable(int $employeeId): array
    {
        return array_values(array_filter($this->forEmployee($employeeId), fn ($a) => (int) $a['requires_receipt'] === 1));
    }

    /** The allowance line of one type in the salary record effective on $date (null = not given then). */
    public function lineAt(int $employeeId, int $typeId, string $date): ?array
    {
        foreach ($this->lines(App::get(SalaryService::class)->effective($employeeId, $date)) as $line) {
            if ((int) $line['allowance_type_id'] === $typeId) {
                return $line;
            }
        }
        return null;
    }

    public function hasAllowances(int $employeeId): bool
    {
        return $this->forEmployee($employeeId) !== [] || (bool) App::db()->fetchValue('SELECT 1 FROM allowance_claims WHERE employee_id = :e LIMIT 1', ['e' => $employeeId]);
    }

    // ------------------------------------------------------------------ receipt window
    /**
     * Employees upload receipts from the opening day (default the 28th) to the
     * end of each month. Open day 0 = any day.
     *
     * @return array{open:bool,opens:string,closes:string,always:bool}
     */
    public function receiptWindow(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $day = max(0, min(31, App::settings()->int('allowance_receipts_open_day', 28)));
        $monthEnd = $now->modify('last day of this month')->format('Y-m-d');
        if ($day === 0) {
            return ['open' => true, 'opens' => $now->format('Y-m-01'), 'closes' => $monthEnd, 'always' => true];
        }
        $opens = $now->format('Y-m-') . str_pad((string) min($day, (int) $now->format('t')), 2, '0', STR_PAD_LEFT);
        if ($now->format('Y-m-d') < $opens) {
            return ['open' => false, 'opens' => $opens, 'closes' => $monthEnd, 'always' => false];
        }
        return ['open' => true, 'opens' => $opens, 'closes' => $monthEnd, 'always' => false];
    }

    /** On the opening day, tells every employee paid from receipts that uploads are open (once a month). */
    public function remindReceiptWindow(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $window = $this->receiptWindow($now);
        $month = $now->format('Y-m');
        if ($window['always'] || !$window['open'] || App::settings()->get('allowance_receipt_reminder_sent') === $month) {
            return 0;
        }
        App::settings()->set('allowance_receipt_reminder_sent', $month);
        $rows = App::db()->fetchAll(
            "SELECT DISTINCT e.id, GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ', ') AS names
             FROM employees e
             JOIN salary_structures s ON s.id = (SELECT s2.id FROM salary_structures s2 WHERE s2.employee_id = e.id AND s2.effective_from <= :d
                                                 ORDER BY s2.effective_from DESC, s2.id DESC LIMIT 1)
             JOIN salary_structure_allowances l ON l.salary_structure_id = s.id AND l.requires_receipt = 1
             JOIN allowance_types t ON t.id = l.allowance_type_id
             WHERE e.deleted_at IS NULL AND e.status = 'active' GROUP BY e.id",
            ['d' => $now->format('Y-m-d')]
        );
        foreach ($rows as $row) {
            App::get(NotifyService::class)->toEmployee((int) $row['id'], 'Upload your receipts for ' . $now->format('F'),
                'Receipts for your ' . $row['names'] . ' can be uploaded until ' . format_date($window['closes'], 'd M') . '. They are added to your ' . $now->format('F') . ' salary.',
                '/portal/allowances');
        }
        return count($rows);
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
        $window = $this->receiptWindow();
        if (!$window['open']) {
            throw ValidationException::withMessage('receipts', 'Receipts can be uploaded from ' . format_date($window['opens'], 'd M') . ' to ' . format_date($window['closes'], 'd M') . '.');
        }
        $today = date('Y-m-d');
        if ($data['expense_date'] > $today) {
            throw ValidationException::withMessage('expense_date', 'The expense date cannot be in the future.');
        }
        if ($data['expense_date'] < date('Y-m-d', strtotime('-' . self::MAX_CLAIM_AGE_DAYS . ' days'))) {
            throw ValidationException::withMessage('expense_date', 'Expenses older than ' . self::MAX_CLAIM_AGE_DAYS . ' days cannot be claimed.');
        }
        $current = null;
        foreach ($this->claimable($employeeId) as $a) {
            if ((int) $a['allowance_type_id'] === $data['allowance_type_id']) {
                $current = $a;
            }
        }
        $assignment = $this->lineAt($employeeId, $data['allowance_type_id'], $data['expense_date']);
        if ($assignment === null || (int) $assignment['requires_receipt'] !== 1) {
            throw ValidationException::withMessage($current ? 'expense_date' : 'allowance_type_id',
                $current ? 'Your ' . $current['type_name'] . ' starts from ' . period_label($current['effective_from']) . '.' : 'You cannot claim this allowance.');
        }
        $limit = Money::toMinor($assignment['amount']);
        if ($limit > 0 && Money::toMinor($data['amount']) > $limit) {
            throw ValidationException::withMessage('amount', 'The amount is more than your monthly limit of ' . money($assignment['amount']) . '.');
        }
        $auto = App::settings()->bool('allowance_claims_auto_approve');
        // paid with this month's salary (or the next open one)
        $payPeriod = $auto ? $this->defaultPayPeriod(max($data['expense_date'], $today)) : null;
        if ($auto && $limit > 0) {
            $left = max(0, $limit - $this->approvedTotal($employeeId, $data['allowance_type_id'], $payPeriod));
            if ($left <= 0) {
                throw ValidationException::withMessage('amount', 'You have already used your full ' . $assignment['type_name'] . ' of ' . money($assignment['amount']) . ' for ' . period_label($payPeriod) . '.');
            }
            if (Money::toMinor($data['amount']) > $left) {
                throw ValidationException::withMessage('amount', 'Only ' . Money::format($left) . ' of your ' . $assignment['type_name'] . ' is left for ' . period_label($payPeriod) . '. Enter up to that amount.');
            }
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
            return App::db()->transaction(function (Database $db) use ($employeeId, $data, $files, $checked, $userId, $assignment, $payPeriod, &$stored): int {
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
                if ($payPeriod !== null) {
                    App::get(PayrollLockService::class)->assertUnlocked($payPeriod);
                    $db->update('allowance_claims', [
                        'status' => 'approved', 'approved_amount' => $data['amount'], 'pay_period' => $payPeriod,
                        'review_note' => 'Paid automatically from receipts', 'reviewed_at' => date('Y-m-d H:i:s'),
                    ], ['id' => $id]);
                    App::get(PayrollLockService::class)->markDirty($payPeriod);
                    App::audit()->log('allowance_claim.approved', 'allowance_claim', $id, $what . ' of ' . $name . ' added to ' . period_label($payPeriod) . ' salary automatically', null, ['pay_period' => $payPeriod], $userId);
                    App::get(NotifyService::class)->toPermission('allowances.manage', $what . ' — ' . $name, 'Added to the ' . period_label($payPeriod) . ' salary automatically. Check the receipts under Allowances; you can reverse it before payroll is finalized.', '/allowances?status=approved');
                } else {
                    App::get(NotifyService::class)->toPermission('allowances.manage', $what . ' — ' . $name, mb_substr($data['description'], 0, 120), '/allowances');
                }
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
                    NULL AS limit_amount
             FROM allowance_claims c JOIN allowance_types t ON t.id = c.allowance_type_id JOIN employees e ON e.id = c.employee_id
             LEFT JOIN users u ON u.id = c.reviewed_by WHERE c.id = :id',
            ['id' => $claimId]
        );
        if ($c === null) {
            throw new BusinessRuleException('Claim not found.');
        }
        return $this->withLimit($c);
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
        return array_map(fn ($c) => $this->withLimit($c), App::db()->fetchAll(
            'SELECT c.*, t.name AS type_name, e.full_name, e.employee_code, u.name AS reviewer
             FROM allowance_claims c JOIN allowance_types t ON t.id = c.allowance_type_id JOIN employees e ON e.id = c.employee_id
             LEFT JOIN users u ON u.id = c.reviewed_by WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT " . max(1, $limit),
            $params
        ));
    }

    /** Adds the monthly limit that applied on the expense date (limit_amount, requires_receipt). */
    private function withLimit(array $claim): array
    {
        $line = $this->lineAt((int) $claim['employee_id'], (int) $claim['allowance_type_id'], (string) $claim['expense_date']);
        $claim['limit_amount'] = $line['amount'] ?? '0.00';
        $claim['requires_receipt'] = $line['requires_receipt'] ?? 1;
        return $claim;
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

    /** Default condition when HR approves a claim on condition (editable in the dialog). */
    public const DEFAULT_CONDITION = 'Submit the original hard bills to HR for final approval.';

    /**
     * Approve a claim "on condition": accept it in principle but hold it OUT of salary until the
     * condition (usually handing in the original hard bills) is met and HR approves it fully.
     */
    public function approveWithCondition(int $claimId, string $conditionNote, ?int $reviewerId): void
    {
        $claim = $this->claim($claimId);
        if ($claim['status'] !== 'pending') {
            throw new BusinessRuleException('Only a pending claim can be put on condition (this one is already ' . $claim['status'] . ').');
        }
        $note = trim($conditionNote);
        $note = $note !== '' ? mb_substr($note, 0, 500) : self::DEFAULT_CONDITION;
        App::db()->update('allowance_claims', [
            'status' => 'conditional', 'condition_note' => $note,
            'reviewed_by' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $claimId]);
        App::audit()->log('allowance_claim.conditioned', 'allowance_claim', $claimId,
            $claim['type_name'] . ' claim of ' . $claim['full_name'] . ' approved on condition: ' . $note, null, ['condition' => $note], $reviewerId);
        App::get(NotifyService::class)->toEmployee((int) $claim['employee_id'],
            $claim['type_name'] . ' claim: action needed (' . money($claim['amount']) . ')',
            'HR approved your claim on condition. To get it paid with your salary: ' . $note, '/portal/allowances');
    }

    public function approve(int $claimId, array $input, ?int $reviewerId): void
    {
        App::db()->transaction(function (Database $db) use ($claimId, $input, $reviewerId): void {
            $claim = $this->claim($claimId);
            if (!in_array($claim['status'], ['pending', 'conditional'], true)) {
                throw new BusinessRuleException('This claim has already been ' . $claim['status'] . '.');
            }
            $data = Validator::validate($input + ['approved_amount' => $claim['amount']], [
                'approved_amount' => 'required|money|min_value:1', 'pay_period' => 'nullable|month', 'note' => 'nullable|max:500',
            ], ['approved_amount' => 'Approved amount', 'pay_period' => 'Pay with salary of']);
            $period = $data['pay_period'] ?: $this->defaultPayPeriod($claim['expense_date']);
            App::get(PayrollLockService::class)->assertUnlocked($period, 'Payroll for ' . period_label($period) . ' is finalized. Choose a later month to pay this claim.');
            $amount = Money::toMinor($data['approved_amount']);
            $claimed = Money::toMinor($claim['amount']);
            if ($amount > $claimed) {
                throw ValidationException::withMessage('approved_amount', 'The approved amount cannot be more than the claimed amount.');
            }
            // Partial approval (e.g. one receipt in the PDF approved, another not): a reason is required.
            $note = trim((string) $data['note']);
            $partial = $amount < $claimed;
            if ($partial && $note === '') {
                throw ValidationException::withMessage('note', sprintf(
                    'You are approving %s of %s. Write the reason the remaining %s is not approved — the employee will see it.',
                    Money::format($amount), Money::format($claimed), Money::format($claimed - $amount)
                ));
            }
            $remaining = $this->remainingLimit($claim, $period);
            if ($remaining !== null && $amount > $remaining) {
                throw ValidationException::withMessage('approved_amount', sprintf(
                    'Only %s of the %s monthly limit is left for %s.', Money::format($remaining), money($claim['limit_amount']), period_label($period)
                ));
            }
            $note = $note !== '' ? mb_substr($note, 0, 500) : null;
            $db->update('allowance_claims', [
                'status' => 'approved', 'approved_amount' => Money::fromMinor($amount), 'pay_period' => $period, 'condition_note' => null,
                'review_note' => $note, 'reviewed_by' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'),
            ], ['id' => $claimId]);
            App::get(PayrollLockService::class)->markDirty($period);
            App::audit()->log('allowance_claim.approved', 'allowance_claim', $claimId,
                $claim['type_name'] . ' claim of ' . $claim['full_name'] . ($partial ? ' partly' : '') . ' approved: ' . Money::format($amount)
                . ($partial ? ' of ' . Money::format($claimed) : '') . ' in ' . period_label($period), null, $data + ['pay_period' => $period], $reviewerId);
            App::get(NotifyService::class)->toEmployee((int) $claim['employee_id'],
                $claim['type_name'] . ($partial ? ' partly approved: ' : ' approved: ') . Money::format($amount) . ($partial ? ' of ' . Money::format($claimed) : ''),
                'It will be paid with your ' . period_label($period) . ' salary.'
                . ($partial ? ' ' . Money::format($claimed - $amount) . ' was not approved.' : '')
                . ($note !== null ? ' Reason: ' . $note : ''), '/portal/allowances');
        });
    }

    public function reject(int $claimId, string $note, ?int $reviewerId): void
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessage('note', 'Tell the employee why the claim is rejected.');
        }
        $claim = $this->claim($claimId);
        $reversing = $claim['status'] === 'approved';
        if (!$reversing && !in_array($claim['status'], ['pending', 'conditional'], true)) {
            throw new BusinessRuleException('This claim has already been ' . $claim['status'] . '.');
        }
        if ($reversing) {
            App::get(PayrollLockService::class)->assertUnlocked((string) $claim['pay_period'], 'Payroll for ' . period_label((string) $claim['pay_period']) . ' is finalized, so this claim can no longer be reversed. Use a payroll deduction instead.');
            App::get(PayrollLockService::class)->markDirty((string) $claim['pay_period']);
        }
        App::db()->update('allowance_claims', [
            'approved_amount' => null, 'pay_period' => null, 'condition_note' => null,
            'status' => 'rejected', 'review_note' => mb_substr($note, 0, 500), 'reviewed_by' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $claimId]);
        App::audit()->log($reversing ? 'allowance_claim.reversed' : 'allowance_claim.rejected', 'allowance_claim', $claimId, $claim['type_name'] . ' claim of ' . $claim['full_name'] . ($reversing ? ' reversed (removed from ' . period_label((string) $claim['pay_period']) . ' salary)' : ' rejected'), null, ['note' => $note], $reviewerId);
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
     * @return array{adjustments:list<array<string,mixed>>,warnings:list<string>,snapshot:list<array<string,mixed>>,fixed:int}
     */
    public function forPayroll(int $employeeId, Period $period, ?array $structure = null): array
    {
        $key = $period->key();
        $adjustments = [];
        $snapshot = [];
        $assignments = [];
        $fixed = 0;
        $medical = 0; // allowances flagged tax-exempt medical (fixed + approved claims)
        $structure ??= App::get(SalaryService::class)->effective($employeeId, $period->end()->format('Y-m-d'));
        foreach ($this->lines($structure) as $a) {
            $assignments[(int) $a['allowance_type_id']] = $a;
            if ((int) $a['requires_receipt'] === 1) {
                continue;
            }
            $amount = Money::toMinor($a['amount']);
            if ($amount > 0) {
                $fixed += $amount;
                if (!empty($a['tax_exempt_medical'])) {
                    $medical += $amount;
                }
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
        $medicalTypes = array_column(App::db()->fetchAll('SELECT id FROM allowance_types WHERE tax_exempt_medical = 1'), 'id');
        foreach ($rows as $row) {
            $amount = Money::toMinor($row['total']);
            if (in_array((int) $row['allowance_type_id'], array_map('intval', $medicalTypes), true)) {
                $medical += $amount;
            }
            $limit = Money::toMinor($assignments[(int) $row['allowance_type_id']]['amount'] ?? '0');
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
        return ['adjustments' => $adjustments, 'warnings' => $warnings, 'snapshot' => $snapshot, 'fixed' => $fixed, 'medical' => $medical];
    }

    public function pendingCount(): int
    {
        return (int) App::db()->fetchValue("SELECT COUNT(*) FROM allowance_claims WHERE status = 'pending'");
    }

    /** Claims approved on condition and awaiting their original hard bills + final approval. */
    public function conditionalCount(): int
    {
        return (int) App::db()->fetchValue("SELECT COUNT(*) FROM allowance_claims WHERE status = 'conditional'");
    }
}
