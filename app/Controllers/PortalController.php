<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\AdvanceService;
use App\Services\AllowanceService;
use App\Services\AttendanceService;
use App\Services\LeaveRequestService;
use App\Services\LeaveService;
use App\Services\OnboardingService;
use App\Services\PayrollLockService;
use App\Services\PayslipService;
use App\Services\WebAttendanceService;
use App\Support\Period;

/**
 * Employee self-service (mobile app layout). Every query is scoped to the
 * signed-in user's own employee_id — IDs from the URL are always checked
 * against it.
 */
final class PortalController extends Controller
{
    private const LAYOUT = 'layouts/portal';

    private function employeeId(): int
    {
        $id = App::auth()->employeeId();
        if ($id === null) {
            throw new HttpException(403);
        }
        return $id;
    }

    private function employee(): array
    {
        return $this->findOrFail(
            'SELECT e.*, d.name AS department FROM employees e LEFT JOIN departments d ON d.id = e.department_id WHERE e.id = :id AND e.deleted_at IS NULL',
            ['id' => $this->employeeId()]
        );
    }

    private function page(string $template, array $data): Response
    {
        return $this->view($template, $data, self::LAYOUT);
    }

    private function finalizedItems(int $employeeId): array
    {
        [$in, $params] = \App\Core\Database::in(PayrollLockService::LOCKED_STATUSES, 's');
        return $this->db()->fetchAll(
            "SELECT i.id, i.net_salary, i.gross_earnings, i.total_deductions, i.paid_leave_days, i.total_unpaid_days, i.days_paid, r.period
             FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id
             WHERE i.employee_id = :e AND r.status IN $in ORDER BY r.period DESC",
            $params + ['e' => $employeeId]
        );
    }

    public function dashboard(Request $request): Response
    {
        $employee = $this->employee();
        return $this->page('portal/dashboard', [
            'docRequests' => App::get(OnboardingService::class)->openDocumentRequests($this->employeeId()),
            'announcements' => App::get(\App\Services\AnnouncementService::class)->forEmployee($employee),
            'title' => 'Home',
            'employee' => $employee,
            'ctx' => App::get(WebAttendanceService::class)->context($employee, $request->ip()),
            'leave' => App::get(LeaveService::class)->summary((int) $employee['id'], Period::current()),
            'payslips' => array_slice($this->finalizedItems((int) $employee['id']), 0, 2),
            'advances' => array_filter(App::get(AdvanceService::class)->list(['employee_id' => $employee['id']]), fn ($a) => $a['status'] === 'active'),
            'requests' => array_slice(App::get(LeaveRequestService::class)->forEmployee((int) $employee['id'], 3), 0, 3),
            'hasAllowances' => App::get(AllowanceService::class)->hasAllowances((int) $employee['id']),
        ]);
    }

    // ------------------------------------------------------------------ attendance
    public function attendance(Request $request): Response
    {
        $employee = $this->employee();
        $period = Period::isValid($request->query('period')) ? Period::fromString($request->query('period')) : Period::current();
        $grid = App::get(AttendanceService::class)->grid($period, ['employee_id' => $employee['id']]);
        return $this->page('portal/attendance', [
            'title' => 'Attendance',
            'employee' => $employee,
            'period' => $period,
            'ctx' => App::get(WebAttendanceService::class)->context($employee, $request->ip()),
            'records' => $grid['records'][(int) $employee['id']] ?? [],
            'leave' => App::get(LeaveService::class)->summary((int) $employee['id'], $period),
            'punches' => App::get(WebAttendanceService::class)->log(['employee_id' => $employee['id']], 6),
            'remoteToday' => App::get(LeaveRequestService::class)->remoteDay((int) $employee['id'], date('Y-m-d')) !== null,
        ]);
    }

    /** One-time token for the sign-in button (a replayed or stale request is refused). */
    public static function punchNonce(): string
    {
        $nonce = Session::get('punch_nonce');
        if (!is_string($nonce) || strlen($nonce) !== 32) {
            $nonce = bin2hex(random_bytes(16));
            Session::put('punch_nonce', $nonce);
        }
        return $nonce;
    }

    public function punch(Request $request): Response
    {
        $expected = Session::get('punch_nonce');
        $given = (string) $request->input('punch_nonce', '');
        $next = bin2hex(random_bytes(16));
        Session::put('punch_nonce', $next);
        if (!is_string($expected) || $given === '' || !hash_equals($expected, $given)) {
            return $this->json(['ok' => false, 'message' => 'This screen has expired. Please try again.', 'nonce' => $next, 'reload' => true], 409);
        }
        if (!\App\Services\PortalAppGate::allows($request->input('app_mode'))) {
            return $this->json(['ok' => false, 'message' => 'Please open the installed Crew app to sign in. Signing in from a browser tab is not allowed.', 'nonce' => $next], 409);
        }
        $liveness = $request->input('liveness');
        try {
            $result = App::get(WebAttendanceService::class)->punch(
                $this->employeeId(),
                (string) $request->input('type'),
                $request->ip(),
                $request->userAgent(),
                is_string($request->input('selfie')) ? $request->input('selfie') : null,
                $request->input('face_descriptor'),
                null,
                $liveness === null || $liveness === '' ? null : $liveness === '1',
                is_string($request->input('challenge')) ? $request->input('challenge') : null,
                $request->input('lat') !== null ? ['lat' => $request->input('lat'), 'lng' => $request->input('lng'), 'accuracy' => $request->input('accuracy')] : null
            );
        } catch (\App\Exceptions\BusinessRuleException | \App\Core\ValidationException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage(), 'nonce' => $next], 409);
        }
        return $this->json(['ok' => true, 'status' => $result['status'], 'label' => $result['label'], 'message' => $result['message'], 'nonce' => $next]);
    }

    // ------------------------------------------------------------------ leave
    public function leave(Request $request): Response
    {
        $employee = $this->employee();
        $service = App::get(LeaveRequestService::class);
        return $this->page('portal/leave', [
            'title' => 'Leave',
            'employee' => $employee,
            'leave' => App::get(LeaveService::class)->summary((int) $employee['id'], Period::current()),
            'history' => App::get(LeaveService::class)->history((int) $employee['id']),
            'requests' => $service->forEmployee((int) $employee['id']),
            'types' => $service->requestableTypes(),
            'enabled' => App::settings()->bool('leave_requests_enabled'),
            'workStart' => \App\Services\WorkHours::start(date('Y-m-d')),
            'workEnd' => \App\Services\WorkHours::end(date('Y-m-d')),
            'saturdayHours' => \App\Services\WorkHours::saturdayLabel(),
            'tab' => in_array($request->query('tab'), ['apply', 'late', 'early', 'fix', 'remote', 'history'], true) ? $request->query('tab') : 'apply',
            'remoteAllowed' => App::settings()->bool('remote_tracking_enabled') && $employee['attendance_provider'] !== 'remote',
            'fixDays' => $fixDays = max(1, App::settings()->int('correction_days_back', 7)),
            'fixDate' => $fixDate = (is_string($d = $request->query('date')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d <= date('Y-m-d') && $d >= date('Y-m-d', strtotime("-$fixDays days"))) ? $d : date('Y-m-d'),
            'fixRecord' => App::db()->fetch('SELECT status, check_in, check_out FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employee['id'], 'd' => $fixDate]),
        ]);
    }

    private function assertRequestsEnabled(): void
    {
        if (!App::settings()->bool('leave_requests_enabled')) {
            throw new HttpException(403, 'Leave requests are turned off. Please contact HR.');
        }
    }

    public function requestLeave(Request $request): Response
    {
        $this->assertRequestsEnabled();
        App::get(LeaveRequestService::class)->create($this->employeeId(), $request->all(), $this->userId(), $request->ip());
        return $this->redirect('/portal/leave?tab=history', 'Leave request sent to HR. You will be notified when it is reviewed.');
    }

    public function lateNotice(Request $request): Response
    {
        $this->assertRequestsEnabled();
        App::get(LeaveRequestService::class)->createLateNotice($this->employeeId(), $request->all(), $this->userId(), $request->ip());
        return $this->redirect('/portal/leave?tab=history', 'Late-arrival notice sent. A late sign-in on that day will count as a paid half day.');
    }

    public function earlyLeave(Request $request): Response
    {
        $this->assertRequestsEnabled();
        App::get(LeaveRequestService::class)->createEarlyLeave($this->employeeId(), $request->all(), $this->userId(), $request->ip());
        return $this->redirect('/portal/leave?tab=history', 'Request sent to HR. You will be notified when HR decides; only then can you sign out early and stay Present.');
    }

    public function fixAttendance(Request $request): Response
    {
        App::get(LeaveRequestService::class)->createCorrection($this->employeeId(), $request->all(), $this->userId(), $request->ip());
        return $this->redirect('/portal/leave?tab=history', 'Sent to HR. Your attendance changes once HR approves it; you will get a notification.');
    }

    public function remoteDay(Request $request): Response
    {
        $this->assertRequestsEnabled();
        App::get(LeaveRequestService::class)->createRemoteDay($this->employeeId(), $request->all(), $this->userId(), $request->ip());
        return $this->redirect('/portal/leave?tab=history', 'Sent to HR. Once approved, open Crew on your computer on that day and use the time tracker.');
    }

    public function cancelRequest(Request $request, string $id): Response
    {
        App::get(LeaveRequestService::class)->cancel($this->intParam($id), $this->employeeId(), $this->userId());
        return $this->redirect('/portal/leave?tab=history', 'Request cancelled.');
    }

    // ------------------------------------------------------------------ payslips & advances
    public function payslips(Request $request): Response
    {
        return $this->page('portal/payslips', ['title' => 'Payslips', 'items' => $this->finalizedItems($this->employeeId()),
            'hasAllowances' => App::get(AllowanceService::class)->hasAllowances($this->employeeId()),
            'advances' => App::get(AdvanceService::class)->list(['employee_id' => $this->employeeId()])]);
    }

    public function download(Request $request, string $id): Response
    {
        $service = App::get(PayslipService::class);
        $item = $service->item($this->intParam($id));
        // Never let an employee access another employee's payslip.
        if ((int) $item['employee_id'] !== $this->employeeId() || !$service->isFinal($item)) {
            throw new HttpException(404);
        }
        $path = $service->ensure((int) $item['id']);
        App::audit()->log('payslip.downloaded', 'payroll_item', $item['id'], 'Employee downloaded own payslip for ' . period_label($item['period']));
        return Response::download($path, $service->fileName($item), 'application/pdf');
    }

    public function advances(Request $request): Response
    {
        return $this->redirect('/portal/payslips#advances');
    }

    // ------------------------------------------------------------------ allowances
    public function allowances(Request $request): Response
    {
        $employeeId = $this->employeeId();
        $service = App::get(AllowanceService::class);
        $allowances = $service->activeForEmployee($employeeId);
        $period = $service->defaultPayPeriod(date('Y-m-d'));
        foreach ($allowances as &$a) {
            $a['left'] = null;
            if ((int) $a['requires_receipt'] === 1 && (float) $a['monthly_amount'] > 0) {
                $a['left'] = max(0, \App\Support\Money::toMinor($a['monthly_amount']) - $service->approvedTotal($employeeId, (int) $a['allowance_type_id'], $period));
            }
        }
        unset($a);
        $claims = $service->claims(['employee_id' => $employeeId], 50);
        return $this->page('portal/allowances', [
            'title' => 'Allowances',
            'allowances' => $allowances,
            'claims' => $claims,
            'receipts' => $service->receiptsFor(array_column($claims, 'id')),
            'window' => $service->receiptWindow(),
            'auto' => App::settings()->bool('allowance_claims_auto_approve'),
            'payPeriod' => $period,
        ]);
    }

    public function submitClaim(Request $request): Response
    {
        $service = App::get(AllowanceService::class);
        $claim = $service->claim($service->submitClaim($this->employeeId(), $request->all(), $request->files('receipts'), $this->userId()));
        return $this->redirect('/portal/allowances', $claim['status'] === 'approved'
            ? money($claim['approved_amount']) . ' added to your ' . period_label((string) $claim['pay_period']) . ' salary.'
            : 'Receipts sent to HR. You will be notified when they are reviewed.');
    }

    public function cancelClaim(Request $request, string $id): Response
    {
        App::get(AllowanceService::class)->cancel($this->intParam($id), $this->employeeId(), $this->userId());
        return $this->redirect('/portal/allowances', 'Claim cancelled.');
    }

    public function receipt(Request $request, string $id, string $receipt): Response
    {
        $row = $this->findOrFail(
            'SELECT r.* FROM allowance_claim_receipts r JOIN allowance_claims c ON c.id = r.claim_id WHERE r.id = :r AND c.id = :c AND c.employee_id = :e',
            ['r' => $this->intParam($receipt), 'c' => $this->intParam($id), 'e' => $this->employeeId()]
        );
        $path = App::get(AllowanceService::class)->receiptPath($row);
        if ($path === null) {
            throw new HttpException(404);
        }
        return Response::storedFile($path, (int) $row['stored_gzip'] === 1, $row['original_name'], $row['mime_type']);
    }

    // ------------------------------------------------------------------ profile & documents
    public function profile(Request $request): Response
    {
        $employee = $this->employee();
        $onboarding = App::get(OnboardingService::class);
        return $this->page('portal/profile', [
            'title' => 'Profile',
            'employee' => $employee,
            'editable' => $onboarding->canEditProfile($employee),
            'stage' => OnboardingService::stage($employee),
            'progress' => $onboarding->progress($employee),
            'documents' => $onboarding->documents((int) $employee['id']),
            'docTypes' => OnboardingService::DOC_TYPES,
            'docRequests' => $onboarding->openDocumentRequests((int) $employee['id']),
        ]);
    }

    /** The employee's own selfie (pending or enrolled), for the profile wizard preview. */
    public function selfieImage(Request $request): Response
    {
        $row = $this->db()->fetch('SELECT pending_face_selfie_path, face_selfie_path FROM employees WHERE id = :id', ['id' => $this->employeeId()]);
        $path = App::get(\App\Services\SelfieStorage::class)->path((string) ($row['pending_face_selfie_path'] ?: $row['face_selfie_path']));
        if ($path === null) {
            throw new HttpException(404);
        }
        return Response::download($path, 'selfie.jpg', 'image/jpeg', true)->withHeader('Cache-Control', 'private, no-store');
    }

    public function uploadPhoto(Request $request): Response
    {
        App::get(OnboardingService::class)->savePhoto($this->employeeId(), $request->file('photo'), $this->userId());
        return $this->redirect('/portal/profile#step-2', 'Picture uploaded. Next: take your live selfie.');
    }

    public function saveSelfie(Request $request): Response
    {
        $selfie = $request->input('selfie');
        App::get(OnboardingService::class)->saveSelfie($this->employeeId(), is_string($selfie) && $selfie !== '' ? $selfie : null, $request->input('face_descriptor'), $this->userId());
        return $this->redirect('/portal/profile#step-3', 'Selfie saved. Next: upload your documents.');
    }

    public function submitProfile(Request $request): Response
    {
        App::get(OnboardingService::class)->submitProfile($this->employeeId(), $request->all(), (int) $this->userId());
        return $this->redirect('/portal/profile', 'Profile submitted. HR will review it and you will be notified.');
    }

    public function uploadDocument(Request $request): Response
    {
        $employee = $this->employee();
        App::get(OnboardingService::class)->assertCanUploadDocuments($employee);
        App::get(OnboardingService::class)->addDocumentFromForm((int) $employee['id'], (string) $request->input('doc_type'), $request->input('title'),
            fn (string $name) => $request->file($name), $this->userId());
        if ($employee['profile_status'] === 'approved') {
            App::get(\App\Services\NotifyService::class)->toPermission('employees.review', $employee['full_name'] . ' uploaded a new document', null, '/employees/' . $employee['id'] . '?tab=onboarding');
        }
        return $this->redirect('/portal/profile#step-3', 'Document uploaded.');
    }

    public function deleteDocument(Request $request, string $id): Response
    {
        $employee = $this->employee();
        if (!App::get(OnboardingService::class)->canEditProfile($employee)) {
            throw new \App\Exceptions\BusinessRuleException('Documents of an approved profile can only be removed by HR.');
        }
        App::get(OnboardingService::class)->deleteDocument($this->intParam($id), (int) $employee['id'], $this->userId());
        return $this->redirect('/portal/profile#step-3', 'Document removed.');
    }

    public function document(Request $request, string $id): Response
    {
        $doc = $this->findOrFail('SELECT * FROM employee_documents WHERE id = :id AND employee_id = :e AND deleted_at IS NULL', ['id' => $this->intParam($id), 'e' => $this->employeeId()]);
        $path = App::get(OnboardingService::class)->documentPath($doc);
        if ($path === null) {
            throw new HttpException(404);
        }
        return Response::storedFile($path, (int) $doc['stored_gzip'] === 1, $doc['original_name'], $doc['mime_type']);
    }

    public function photo(Request $request): Response
    {
        $name = $this->db()->fetchValue('SELECT photo_path FROM employees WHERE id = :id', ['id' => $this->employeeId()]);
        $path = $name ? storage_path('uploads/photos/' . basename((string) $name)) : '';
        if ($path === '' || !is_file($path)) {
            throw new HttpException(404);
        }
        return Response::download($path, 'photo', (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/jpeg', true)->withHeader('Cache-Control', 'private, max-age=600');
    }

    // ------------------------------------------------------------------ remote time tracker
    public function notices(Request $request): Response
    {
        return $this->page('portal/notices', [
            'title' => 'Notices',
            'items' => App::get(\App\Services\AnnouncementService::class)->forEmployee($this->employee()),
        ]);
    }

    public function tracker(Request $request): Response
    {
        $employee = $this->employee();
        $tracker = App::get(\App\Services\TimeTrackerService::class);
        $date = date('Y-m-d');
        if (!$tracker->canTrack($employee, $date)) {
            Session::flash('error', 'The time tracker is only for remote workers, or on a work-from-home day approved by HR (Leave → Work from home).');
            return $this->redirect('/portal/attendance');
        }
        return $this->page('portal/tracker', [
            'title' => 'Time tracker',
            'employee' => $employee,
            'today' => $tracker->today((int) $employee['id'], $date),
            'shots' => array_reverse($tracker->screenshots((int) $employee['id'], $date)),
            'block' => $tracker->blockReason($employee, new \DateTimeImmutable()),
            'fullDay' => $tracker->fullDayMinutes($date),
            'record' => $this->db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employee['id'], 'd' => $date]),
            'hours' => [\App\Services\WorkHours::at($date, 'opens')->format('h:i A'), \App\Services\WorkHours::at($date, 'start')->format('h:i A'), \App\Services\WorkHours::at($date, 'end')->format('h:i A')],
            'requireActivity' => App::settings()->bool('remote_require_activity_check'),
        ]);
    }

    public function trackerStart(Request $request): Response
    {
        try {
            $r = App::get(\App\Services\TimeTrackerService::class)->start($this->employeeId(), $request->input('activity_check') === '1', $request->ip(), $request->userAgent());
        } catch (\App\Exceptions\BusinessRuleException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        return $this->json(['ok' => true] + $r);
    }

    public function trackerBeat(Request $request): Response
    {
        try {
            $r = App::get(\App\Services\TimeTrackerService::class)->beat($this->employeeId(), (string) $request->input('token'), (string) $request->input('state', 'active'));
        } catch (\App\Exceptions\BusinessRuleException $e) {
            return $this->json(['ok' => false, 'stop' => true, 'reason' => $e->getMessage()], 422);
        }
        return $this->json($r);
    }

    public function trackerShot(Request $request): Response
    {
        $file = $request->file('screenshot');
        $binary = $file && ($file['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']) ? (string) file_get_contents($file['tmp_name']) : '';
        try {
            $id = App::get(\App\Services\TimeTrackerService::class)->screenshot($this->employeeId(), (string) $request->input('token'), $binary, (string) $request->input('activity', 'active'));
        } catch (\App\Exceptions\BusinessRuleException | \App\Core\ValidationException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        return $this->json(['ok' => true, 'id' => $id, 'url' => url('/portal/tracker/shots/' . $id), 'time' => date('h:i A')]);
    }

    public function trackerStop(Request $request): Response
    {
        try {
            App::get(\App\Services\TimeTrackerService::class)->stop($this->employeeId(), (string) $request->input('token'), in_array($request->input('reason'), ['stopped', 'share_stopped', 'closed'], true) ? (string) $request->input('reason') : 'stopped');
        } catch (\App\Exceptions\BusinessRuleException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        return $this->json(['ok' => true, 'today' => App::get(\App\Services\TimeTrackerService::class)->today($this->employeeId(), date('Y-m-d'))]);
    }

    public function trackerImage(Request $request, string $id): Response
    {
        $shot = $this->findOrFail('SELECT * FROM time_screenshots WHERE id = :id AND employee_id = :e', ['id' => $this->intParam($id), 'e' => $this->employeeId()]);
        $path = App::get(\App\Services\TimeTrackerService::class)->screenshotPath($shot) ?? throw new HttpException(404);
        return Response::download($path, 'screenshot.jpg', 'image/jpeg', true)->withHeader('Cache-Control', 'private, max-age=600');
    }
}
