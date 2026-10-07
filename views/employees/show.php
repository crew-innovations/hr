<?php
$e = $employee;
$base = '/employees/' . $e['id'];
$tabs = ['overview' => 'Overview', 'onboarding' => 'Profile & documents', 'attendance' => 'Attendance', 'leave' => 'Leave'];
if ($canSalary) { $tabs['salary'] = 'Salary'; }
if (can('payroll.view')) { $tabs['payroll'] = 'Payroll history'; }
if (can('advances.view')) { $tabs['advances'] = 'Advances'; }
if (can('allowances.manage')) { $tabs['allowances'] = 'Allowances'; }
$pm = ['bank_transfer' => 'Bank Transfer', 'cash' => 'Cash', 'other' => 'Other'];
?>
<div class="page-head">
    <div style="display:flex;gap:16px;align-items:center">
        <span class="avatar avatar-lg"><?php if ($e['photo_path']): ?><img src="<?= e(url($base . '/photo')) ?>" alt=""><?php else: ?><?= e(initials($e['full_name'])) ?><?php endif; ?></span>
        <div>
            <div class="breadcrumb"><a href="<?= e(url('/employees')) ?>">Employees</a> / <?= e($e['employee_code']) ?></div>
            <h1><?= e($e['full_name']) ?> <?= status_badge($e['status']) ?></h1>
            <p><?= e($e['designation'] ?: 'No designation') ?> · <?= e($e['department'] ?? 'No department') ?> · <?= $e['joining_date'] ? 'Joined ' . format_date($e['joining_date']) : '<span class="badge badge-amber">Onboarding</span>' ?></p>
        </div>
    </div>
    <div class="page-actions">
        <a class="btn" href="<?= e(url($base . '/profile.pdf')) ?>"><?= icon('download', 'icon icon-sm') ?> Profile PDF</a>
        <?php if (can('attendance.edit') && $e['attendance_provider'] !== 'remote' && setting('remote_tracking_enabled', '1')): ?><button class="btn" type="button" data-open-dialog="remote-day-dialog"><?= icon('monitor', 'icon icon-sm') ?> Allow work from home</button><?php endif; ?>
        <?php if (can('employees.deactivate')): ?><button class="btn" type="button" data-open-dialog="status-dialog"><?= icon('user', 'icon icon-sm') ?> Change status</button><?php endif; ?>
        <?php if (can('employees.delete')): ?><button class="btn btn-danger" type="button" data-open-dialog="delete-dialog"><?= icon('trash', 'icon icon-sm') ?> Delete permanently</button><?php endif; ?>
        <?php if (can('employees.edit')): ?><a class="btn btn-primary" href="<?= e(url($base . '/edit')) ?>"><?= icon('edit', 'icon icon-sm') ?> Edit</a><?php endif; ?>
    </div>
</div>

<?php if ($e['profile_status'] === 'submitted' && can('employees.review')): ?>
    <div class="alert alert-info"><?= icon('info') ?><div style="flex:1"><strong><?= e($e['full_name']) ?> submitted their profile.</strong> Review the details, documents and live selfie. <a href="<?= e(url($base, ['tab' => 'onboarding'])) ?>">Review now →</a></div></div>
<?php elseif (in_array($e['profile_status'], ['pending', 'changes_requested'], true)): ?>
    <?php $prog = App\Core\App::get(App\Services\OnboardingService::class)->progress($e); ?>
    <div class="alert alert-warning"><?= icon('clock') ?><div>Waiting for the employee to <?= $e['profile_status'] === 'pending' ? 'complete' : 'update' ?> their profile:
        <?= $prog['photo'] ? '✓' : '○' ?> picture · <?= $prog['selfie'] ? '✓' : '○' ?> live selfie · <?= $prog['documents'] ? '✓' : '○' ?> documents · ○ details &amp; submit.</div></div>
<?php elseif ($e['profile_status'] === 'approved' && empty($e['joining_date'])): ?>
    <div class="alert alert-info"><?= icon('info') ?><div style="flex:1"><strong>Profile approved — add the employment details.</strong> Joining date, department, designation<?= can('employees.salary') ? ' and salary' : '' ?>. The employee's app stays locked until the joining date is saved.
        <?php if (can('employees.edit')): ?><a class="btn btn-sm btn-primary" style="margin-left:8px" href="<?= e(url($base . '/edit')) ?>">Add employment details</a><?php endif; ?></div></div>
<?php endif; ?>

<div class="grid grid-4 mb-3">
    <div class="card stat"><div class="stat-label">Paid leave this month</div><div class="stat-value"><?= e(days($leave['remaining'])) ?> <span class="small muted">of <?= e(days($leave['available'])) ?> left</span></div><div class="stat-sub">Used <?= e(days($leave['used'])) ?> · Unpaid <?= e(days($leave['unpaid'])) ?></div></div>
    <?php if ($canSalary && $salary): ?>
    <div class="card stat"><div class="stat-label">Basic salary</div><div class="stat-value"><?= e(money($salary['basic_salary'])) ?></div><div class="stat-sub">Since <?= format_date($salary['effective_from']) ?></div></div>
    <?php endif; ?>
    <div class="card stat"><div class="stat-label">Employee ID</div><div class="stat-value" style="font-size:20px"><?= e($e['employee_code']) ?></div><div class="stat-sub"><?= e(human_label($e['employment_type'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Attendance source</div><div class="stat-value" style="font-size:20px"><?= e($e['attendance_provider'] === 'web' ? 'Portal sign-in' : human_label($e['attendance_provider'])) ?></div><div class="stat-sub"><?= $e['biometric_id'] ? 'Biometric ID ' . e($e['biometric_id']) : 'No biometric mapping' ?></div></div>
</div>

<div class="card">
    <nav class="tabs"><?php foreach ($tabs as $k => $l): ?><a href="<?= e(url($base, ['tab' => $k])) ?>" class="<?= $tab === $k ? 'active' : '' ?>"><?= e($l) ?></a><?php endforeach; ?></nav>

    <?php if ($tab === 'overview'): ?>
        <div class="card-body grid grid-2">
            <div>
                <h3 class="mb-2">Personal information</h3>
                <dl class="dl">
                    <dt>Father's name</dt><dd><?= e($e['father_name'] ?: '—') ?></dd>
                    <dt>Date of birth</dt><dd><?= format_date($e['date_of_birth']) ?></dd>
                    <dt>CNIC / ID</dt><dd><?= e($e['cnic'] ?: '—') ?></dd>
                    <dt>Gender</dt><dd><?= e($e['gender'] ? ucfirst($e['gender']) : '—') ?></dd>
                    <dt>Phone</dt><dd><?= e($e['phone'] ?: '—') ?></dd>
                    <dt>Email</dt><dd><?= e($e['email'] ?: '—') ?></dd>
                    <dt>Address</dt><dd><?= e($e['address'] ?: '—') ?></dd>
                    <dt>Emergency contact</dt><dd><?= e(trim(($e['emergency_contact_name'] ?? '') . ' ' . ($e['emergency_contact_relation'] ? '(' . $e['emergency_contact_relation'] . ')' : '') . ' ' . ($e['emergency_contact_phone'] ?? '')) ?: '—') ?></dd>
                </dl>
            </div>
            <div>
                <h3 class="mb-2">Employment</h3>
                <dl class="dl">
                    <dt>Department</dt><dd><?= e($e['department'] ?? '—') ?></dd>
                    <dt>Designation</dt><dd><?= e($e['designation'] ?: '—') ?></dd>
                    <dt>Employment type</dt><dd><?= e(human_label($e['employment_type'])) ?></dd>
                    <dt>Joining date</dt><dd><?= format_date($e['joining_date']) ?></dd>
                    <dt>Exit date</dt><dd><?= format_date($e['exit_date']) ?></dd>
                    <dt>Slack</dt><dd><?= e($e['slack_user_id'] ?? '' ?: '—') ?></dd>
                    <dt>Biometric</dt><dd><?= e($e['biometric_id'] ?: '—') ?><?= $e['device_name'] ? ' on ' . e($e['device_name']) : '' ?></dd>
                </dl>
                <?php if ($canSalary): ?>
                <h3 class="mb-2 mt-3">Payment</h3>
                <dl class="dl">
                    <dt>Method</dt><dd><?= e($pm[$e['payment_method']] ?? '') ?></dd>
                    <dt>Bank</dt><dd><?= e($e['bank_name'] ?: '—') ?></dd>
                    <dt>Account title</dt><dd><?= e($e['account_title'] ?: '—') ?></dd>
                    <dt>Account number</dt><dd><?= e($e['account_number'] ?: '—') ?></dd>
                    <dt>IBAN</dt><dd><?= e($e['iban'] ?: '—') ?></dd>
                </dl>
                <?php endif; ?>
                <?php if ($e['notes']): ?><h3 class="mb-2 mt-3">Notes</h3><p class="text-2"><?= nl2br(e($e['notes'])) ?></p><?php endif; ?>
            </div>
        </div>

    <?php elseif ($tab === 'onboarding'): ?>
        <div class="card-body grid grid-2">
            <div>
                <h3 class="mb-2">Portal access</h3>
                <dl class="dl">
                    <dt>Profile status</dt><dd><?= match ($e['profile_status']) {
                        'approved' => status_badge('completed', 'Approved'), 'submitted' => status_badge('processing', 'Submitted — review'),
                        'changes_requested' => status_badge('pending', 'Changes requested'), default => status_badge('pending', 'Not completed') } ?></dd>
                    <dt>Portal login</dt><dd><?= $login ? e($login['email']) . ' · last sign-in ' . format_datetime($login['last_login_at']) : 'No login yet' ?></dd>
                    <dt>Attendance source</dt><dd><?= e(human_label($e['attendance_provider'] === 'web' ? 'portal_sign_in' : $e['attendance_provider'])) ?></dd>
                    <dt>Face enrolled</dt><dd><?= $e['face_enrolled_at'] ? format_datetime($e['face_enrolled_at']) : 'No' ?></dd>
                    <?php if ($e['profile_review_note']): ?><dt>Last note</dt><dd><?= e($e['profile_review_note']) ?></dd><?php endif; ?>
                </dl>
                <?php if (can('employees.edit')): ?>
                    <form class="inline-form" method="post" action="<?= e(url($base . '/invite')) ?>"><?= csrf_field() ?><button class="btn btn-sm mt-2" type="submit"><?= icon('send', 'icon icon-sm') ?> <?= $login ? 'Reset &amp; re-send login details' : 'Create login &amp; send login details' ?></button></form>
                <?php endif; ?>
            </div>
            <div>
                <h3 class="mb-2">Photos</h3>
                <div style="display:flex;gap:18px;flex-wrap:wrap">
                    <div style="text-align:center"><?php if ($e['photo_path']): ?><img class="selfie-preview" src="<?= e(url($base . '/photo')) ?>" alt=""><?php else: ?><span class="selfie-preview" style="display:inline-block"></span><?php endif; ?><div class="small muted mt-1">Profile picture</div></div>
                    <div style="text-align:center"><?php if ($e['face_selfie_path']): ?><img class="selfie-preview" src="<?= e(url($base . '/selfie')) ?>" alt=""><?php else: ?><span class="selfie-preview" style="display:inline-block"></span><?php endif; ?><div class="small muted mt-1">Enrolled face</div></div>
                    <?php if ($e['pending_face_selfie_path']): ?><div style="text-align:center"><img class="selfie-preview" src="<?= e(url($base . '/selfie', ['pending' => 1])) ?>" alt="" style="border-color:#f5d9a3"><div class="small mt-1" style="color:var(--amber)">New selfie (pending)</div></div><?php endif; ?>
                </div>
                <p class="help mt-2">Check that the live selfie clearly shows the same person as the profile picture before approving — it becomes the face used to verify every sign-in.</p>
            </div>
        </div>
        <?php if ($e['profile_status'] === 'submitted' && can('employees.review')): ?>
        <div class="card-body" style="border-top:1px solid var(--border);display:flex;gap:10px;flex-wrap:wrap">
            <form class="inline-form" method="post" action="<?= e(url($base . '/profile/approve')) ?>" data-confirm="Approve this profile and enrol the selfie as the face reference?"><?= csrf_field() ?><button class="btn btn-success" type="submit"><?= icon('check', 'icon icon-sm') ?> Approve profile</button></form>
            <button class="btn btn-danger" type="button" data-open-dialog="changes-dialog">Request changes</button>
        </div>
        <?php endif; ?>
        <div class="card-head" style="border-top:1px solid var(--border)"><h2>Documents</h2>
            <?php if (can('employees.review')): ?><button class="btn btn-sm" type="button" data-open-dialog="doc-request-dialog" data-fill-replace-document-id="" data-fill-doc-type="other" data-fill-note=""><?= icon('send', 'icon icon-sm') ?> Ask for a document</button><?php endif; ?></div>
        <?php if ($docRequests): ?>
        <div class="card-body" style="padding-top:0">
            <?php foreach ($docRequests as $q): ?>
                <div class="alert alert-warning" style="margin-bottom:8px"><?= icon('clock') ?><div style="flex:1"><b>Waiting for the employee:</b> <?= e($docTypes[$q['doc_type']] ?? $q['doc_type']) ?><?= $q['replace_document_id'] ? ' (re-upload)' : '' ?>
                    <?php if ($q['note']): ?> — <?= e($q['note']) ?><?php endif; ?> <span class="small muted">· asked <?= e(format_datetime($q['created_at'])) ?><?= $q['requested_by_name'] ? ' by ' . e($q['requested_by_name']) : '' ?></span></div>
                    <?php if (can('employees.review')): ?><form class="inline-form" method="post" action="<?= e(url($base . '/document-requests/' . $q['id'] . '/cancel')) ?>"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Cancel</button></form><?php endif; ?></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if (!$documents): ?><div class="card-body muted">No documents uploaded.</div><?php else: ?>
        <table class="table"><thead><tr><th>Type</th><th>File</th><th>Uploaded</th><th></th></tr></thead><tbody>
            <?php foreach ($documents as $d): ?><tr><td class="strong"><?= e($docTypes[$d['doc_type']] ?? $d['doc_type']) ?><?php if ($d['title']): ?><div class="small muted"><?= e($d['title']) ?></div><?php endif; ?></td>
                <td><a href="<?= e(url($base . '/documents/' . $d['id'])) ?>" target="_blank" rel="noopener"><?= e($d['original_name']) ?></a> <span class="small muted"><?= e(number_format($d['file_size'] / 1024)) ?> KB</span></td>
                <td class="small"><?= e($d['uploaded_by_name'] ?? '') ?> · <?= format_datetime($d['created_at']) ?></td>
                <td class="actions nowrap"><?php if (can('employees.review')): ?><button class="btn btn-xs" type="button" data-open-dialog="doc-request-dialog" data-fill-replace-document-id="<?= (int) $d['id'] ?>" data-fill-doc-type="<?= e($d['doc_type']) ?>" data-fill-note="">Ask to re-upload</button>
                    <form class="inline-form" method="post" action="<?= e(url($base . '/documents/' . $d['id'] . '/delete')) ?>" data-confirm="Remove this document?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Remove</button></form><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>
        <?php if (can('employees.review')): ?>
        <form class="card-body doc-upload-hr" style="border-top:1px solid var(--border)" method="post" action="<?= e(url($base . '/documents')) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <h3 class="mb-2">Add a document</h3>
            <?= \App\Core\View::partial('partials/document_fields', ['docTypes' => $docTypes, 'default' => 'other', 'idp' => 'hr']) ?>
            <button class="btn" type="submit"><?= icon('upload', 'icon icon-sm') ?> Upload</button>
        </form>
        <?php endif; ?>
        <?php if ($punches): ?>
        <div class="card-head" style="border-top:1px solid var(--border)"><h2>Recent sign-ins</h2><a class="btn btn-sm" href="<?= e(url('/attendance/sign-ins', ['employee_id' => $e['id']])) ?>">Full log</a></div>
        <table class="table table-compact"><tbody><?php foreach ($punches as $p): ?><tr>
            <td><?php if ($p['selfie_path']): ?><img class="thumb" src="<?= e(url('/attendance/sign-ins/' . $p['id'] . '/selfie')) ?>" alt="" loading="lazy"><?php endif; ?></td>
            <td><?= $p['punch_type'] === 'in' ? 'Sign in' : 'Sign out' ?></td><td><?= e(format_datetime($p['punched_at'])) ?></td><td class="small"><?= e($p['ip_address']) ?></td>
            <td><?= $p['result'] === 'accepted' ? status_badge('completed', 'Accepted') : status_badge('failed', 'Rejected') ?></td></tr><?php endforeach; ?></tbody></table>
        <?php endif; ?>

    <?php elseif ($tab === 'attendance'):
        // Absence and Unpaid Leave are shown together (both are full unpaid days off).
        $absUnpaidHalves = 0;
        foreach ($grid['records'][(int) $e['id']] ?? [] as $rec) {
            if ($rec['status'] === App\Models\AttendanceStatus::ABSENT) { $absUnpaidHalves += 2; }
            elseif ($rec['status'] === App\Models\AttendanceStatus::UNPAID_LEAVE) { $absUnpaidHalves += 2; }
        } ?>
        <div class="filters" style="justify-content:space-between">
            <?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => $base, 'query' => ['tab' => 'attendance']]) ?>
            <div class="small text-2">Absence &amp; Unpaid Leave: <b style="<?= $absUnpaidHalves ? 'color:var(--red)' : '' ?>"><?= e(days(App\Support\Days::fromHalves($absUnpaidHalves))) ?></b> · Paid leave: <b><?= e(days($monthLeave['used'])) ?></b> used of <?= e(days($monthLeave['available'])) ?></div>
            <?php if (can('attendance.edit')): ?><button class="btn btn-sm btn-primary" type="button" data-open-dialog="manual-dialog"><?= icon('plus', 'icon icon-sm') ?> Add attendance manually</button><?php endif; ?>
        </div>
        <?= \App\Core\View::partial('partials/employee-month', ['period' => $period, 'records' => $grid['records'][(int) $e['id']] ?? [], 'employee' => $e]) ?>

    <?php elseif ($tab === 'leave'): ?>
        <div class="card-body">
            <p class="text-2">Monthly allocation: <b><?= e(days($leave['allocated'])) ?></b> · Carried forward: <b><?= e(days($leave['carried'])) ?></b> · Adjustment: <b><?= e(days($leave['adjustment'])) ?></b> · Used: <b><?= e(days($leave['used'])) ?></b> · Remaining: <b><?= e(days($leave['remaining'])) ?></b></p>
        </div>
        <?php if (!$history): ?>
            <?= \App\Core\View::partial('partials/empty', ['icon' => 'leave', 'title' => 'No leave taken yet', 'text' => 'Leave is recorded from the attendance sheet.']) ?>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Date</th><th>Leave type</th><th>Kind</th><th class="num">Duration</th><th class="num">Paid</th><th class="num">Unpaid</th><th>Remarks</th></tr></thead>
            <tbody><?php foreach ($history as $h): ?>
                <tr><td class="nowrap"><?= format_date($h['attendance_date'], 'D, d M Y') ?></td><td><?= e($h['leave_type'] ?? 'Unpaid Leave') ?></td>
                    <td><?= e(App\Models\AttendanceStatus::meta($h['status'])['label']) ?></td>
                    <td class="num"><?= $h['status'] === 'half_day_leave' ? '0.5' : '1' ?></td>
                    <td class="num"><?= e(days($h['paid_leave_days'])) ?></td>
                    <td class="num"><?= (float) $h['unpaid_days'] > 0 ? '<span class="badge badge-red">' . e(days($h['unpaid_days'])) . '</span>' : '0' ?></td>
                    <td class="muted"><?= e($h['remarks'] ?? '') ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>

    <?php elseif ($tab === 'salary'):
        $ct = App\Services\SalaryService::CHANGE_TYPES;
        $ctBadge = ['increment' => 'green', 'promotion' => 'purple', 'revision' => 'blue', 'correction' => 'amber', 'initial' => 'gray'];
        $cur = null;
        $next = null;
        $today = date('Y-m-d');
        foreach ($history as $h) {
            if ($salary && (int) $h['id'] === (int) $salary['id']) { $cur = $h; }
            if ($h['effective_from'] > $today) { $next = $h; } // history is newest first: ends on the soonest upcoming
        }
        $hasGeneral = false;
        $salaryCard = function (array $s, string $title, string $sub, bool $upcoming) use ($ct, $base, &$hasGeneral): string {
            ob_start(); ?>
            <div class="salary-now<?= $upcoming ? ' salary-next' : '' ?>">
                <div class="salary-now-main">
                    <div class="muted small"><?= $title ?></div>
                    <div class="salary-now-total"><?= e(money($s['monthly_total'])) ?></div>
                    <div class="muted small"><?= $sub ?></div>
                    <?php if ($upcoming && can('employees.salary')): ?>
                        <form method="post" action="<?= e(url($base . '/salary/' . $s['id'] . '/cancel')) ?>" class="mt-1" data-confirm="Cancel this upcoming salary change? The current salary stays as it is."><?= csrf_field() ?><button class="btn btn-xs" type="submit"><?= icon('x', 'icon icon-sm') ?> Cancel this change</button></form>
                    <?php endif; ?>
                </div>
                <dl class="salary-lines">
                    <div><dt>Basic salary</dt><dd><?= e(money($s['basic_salary'])) ?></dd></div>
                    <?php foreach ($s['allowance_lines'] as $l): $hasGeneral = $hasGeneral || $l['type_code'] === 'GENERAL'; ?>
                        <div><dt><?= e($l['type_name']) ?> <span class="badge badge-<?= (int) $l['requires_receipt'] ? 'amber' : 'green' ?>"><?= (int) $l['requires_receipt'] ? 'with receipts' : 'fixed' ?></span></dt>
                            <dd><?= (int) $l['requires_receipt'] ? ((float) $l['amount'] > 0 ? 'up to ' . e(money($l['amount'])) : 'no limit') : e(money($l['amount'])) ?></dd></div>
                    <?php endforeach; ?>
                    <?php foreach (['bonus' => 'Bonus', 'commission' => 'Commission', 'other_earnings' => 'Other fixed earnings'] as $k => $l): if ((float) $s[$k] <= 0) { continue; } ?>
                        <div><dt><?= $l ?></dt><dd><?= e(money($s[$k])) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </div>
            <?php return (string) ob_get_clean();
        }; ?>
        <div class="card-body">
            <?php if ($cur): ?>
                <?= $salaryCard($cur, 'Salary now' . ($e['designation'] ? ' · ' . e($e['designation']) : ''),
                    'Fixed monthly pay since ' . format_date($cur['effective_from']) . ' · ' . e($ct[$cur['change_type']] ?? 'Salary') . ($next ? ' · until ' . format_date(date('Y-m-d', strtotime($next['effective_from'] . ' -1 day'))) : ''), false) ?>
            <?php elseif (!$next): ?><div class="alert alert-warning"><?= icon('alert') ?><div>No salary yet. Payroll will skip this employee until a salary is added.</div></div><?php endif; ?>
            <?php if ($next): ?>
                <?= $salaryCard($next, '<b>From ' . format_date($next['effective_from']) . '</b> · ' . e($ct[$next['change_type']] ?? 'Change') . ($next['designation'] ? ' · ' . e($next['designation']) : ''),
                    'Saved, starts on ' . format_date($next['effective_from']) . '. Until then the salary above applies.', true) ?>
            <?php endif; ?>
            <?php if ($hasGeneral): ?>
                <div class="alert alert-info mt-2"><?= icon('info') ?><div><b>General Allowance</b> is the old single "Allowances" amount, moved here when the system was updated. If it is really a health or travel allowance, untick it below and tick the right one — choose <b>Correction</b> so it applies to the current salary too.</div></div>
            <?php endif; ?>
        </div>
        <?php if (can('employees.salary')):
            $src = $latest ?? []; ?>
        <form class="card-body" id="salary-form" style="border-top:1px solid var(--border)" method="post" action="<?= e(url($base . '/salary')) ?>">
            <?= csrf_field() ?>
            <h3 class="mb-2"><?= $latest ? 'Promote or revise salary' : 'Add salary' ?></h3>
            <p class="muted small">Saves a new salary record from the effective date. Earlier payrolls and payslips keep the salary that applied at the time. The employee is notified in the app.</p>
            <div class="form-grid-3">
                <div class="field"><label for="change_type">Type of change *</label><select id="change_type" name="change_type">
                    <?php foreach (['increment', 'promotion', 'revision', 'correction'] as $k): ?><option value="<?= $k ?>" <?= old('change_type', $request_type ?? 'increment') === $k ? 'selected' : '' ?>><?= e($ct[$k]) ?></option><?php endforeach; ?>
                </select><?= error_for('change_type') ?></div>
                <div class="field" data-show-when="change_type=promotion"><label for="designation">New designation *</label><input id="designation" type="text" name="designation" maxlength="150" value="<?= e(old('designation')) ?>" placeholder="Currently: <?= e($e['designation'] ?: '—') ?>" class="<?= has_error('designation') ?>"><?= error_for('designation') ?></div>
                <div class="field" data-show-when="change_type=promotion"><label for="p_department">Department</label><select id="p_department" name="department_id"><option value="">No change<?= !empty($e['department']) ? ' (' . e($e['department']) . ')' : '' ?></option>
                    <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>" <?= (string) old('department_id') === (string) $d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
                <?php foreach (['basic_salary' => 'Basic salary *', 'bonus' => 'Bonus (monthly)', 'commission' => 'Commission (monthly)', 'other_earnings' => 'Other fixed earnings'] as $k => $l): ?>
                    <div class="field"><label for="s_<?= $k ?>"><?= $l ?></label><div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input id="s_<?= $k ?>" type="text" inputmode="decimal" name="<?= $k ?>" value="<?= e(old($k, $src[$k] ?? '0')) ?>" class="<?= has_error($k) ?>"></div><?= error_for($k) ?></div>
                <?php endforeach; ?>
                <?php $nextMonth = date('Y-m-01', strtotime('first day of next month')); $curFrom = $cur['effective_from'] ?? $nextMonth; ?>
                <div class="field"><label for="effective_from">Effective from *</label><input id="effective_from" type="date" name="effective_from" value="<?= e(old('effective_from', $nextMonth)) ?>" class="<?= has_error('effective_from') ?>"
                    data-date-for-type='<?= e(json_encode(['correction' => $curFrom, 'default' => $nextMonth])) ?>'><?= error_for('effective_from') ?>
                    <div class="help" data-show-when="change_type=correction">A correction fixes the current salary, so it starts on <?= format_date($curFrom) ?> (when the current salary started).</div>
                    <div class="help" data-show-when="change_type=increment,promotion,revision">The current salary applies until the day before this date.</div></div>
                <div class="field span-2"><label for="reason">Reason / note</label><input id="reason" type="text" name="reason" maxlength="255" placeholder="e.g. Annual increment 2026, excellent performance" value="<?= e(old('reason')) ?>"></div>
            </div>
            <?= \App\Core\View::partial('partials/allowance_rows', ['types' => $allowanceTypes, 'lines' => $lines, 'idp' => 'rs']) ?>
            <button class="btn btn-primary mt-2" type="submit"><?= icon('check', 'icon icon-sm') ?> Save</button>
        </form>
        <?php endif; ?>
        <div class="card-head" style="border-top:1px solid var(--border)"><h2>Promotions &amp; salary history</h2></div>
        <?php if (!$history): ?><p class="muted small" style="padding:0 20px 16px">No salary records yet.</p><?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Effective from</th><th>Change</th><th class="num">Basic</th><th>Allowances</th><th class="num">Monthly total</th><th class="num">Change</th><th>Reason</th><th>By</th></tr></thead>
            <tbody><?php foreach ($history as $i => $h):
                $prev = $history[$i + 1] ?? null;
                $pct = $prev && (float) $prev['monthly_total'] > 0 ? ((float) $h['monthly_total'] - (float) $prev['monthly_total']) / (float) $prev['monthly_total'] * 100 : null; ?>
                <tr><td class="nowrap"><?= format_date($h['effective_from']) ?></td>
                    <td><span class="badge badge-<?= $ctBadge[$h['change_type']] ?? 'gray' ?>"><?= e($ct[$h['change_type']] ?? 'Salary') ?></span>
                        <?php if ($h['designation']): ?><div class="small"><?= $h['previous_designation'] ? e($h['previous_designation']) . ' → ' : '' ?><b><?= e($h['designation']) ?></b><?= $h['department_name'] ? ' · ' . e($h['department_name']) : '' ?></div><?php endif; ?></td>
                    <td class="num"><?= e(money($h['basic_salary'])) ?></td>
                    <td class="small"><?php foreach ($h['allowance_lines'] as $l): ?><div><?= e($l['type_name']) ?>: <?= (int) $l['requires_receipt'] ? ((float) $l['amount'] > 0 ? 'receipts up to ' . e(money($l['amount'])) : 'receipts') : e(money($l['amount'])) ?></div><?php endforeach; ?><?= !$h['allowance_lines'] ? '<span class="muted">—</span>' : '' ?></td>
                    <td class="num strong"><?= e(money($h['monthly_total'])) ?></td>
                    <td class="num"><?php if ($pct !== null && abs($pct) >= 0.01): ?><span class="<?= $pct > 0 ? 'text-success' : 'text-danger' ?>"><?= $pct > 0 ? '+' : '' ?><?= number_format($pct, 1) ?>%</span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                    <td><?= e($h['reason'] ?? '') ?></td><td class="muted nowrap"><?= e($h['created_by_name'] ?? 'System') ?>
                        <?php if ($h['effective_from'] > $today): ?><div><span class="badge badge-blue">Upcoming</span></div>
                            <?php if (can('employees.salary')): ?><form method="post" action="<?= e(url($base . '/salary/' . $h['id'] . '/cancel')) ?>" class="mt-1" data-confirm="Cancel this upcoming salary change?"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Cancel</button></form><?php endif; ?>
                        <?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <p class="muted small" style="padding:8px 20px 16px">Monthly total = basic + fixed allowances + bonus/commission/other. Allowances paid from receipts are not included.</p>
        <?php endif; ?>

    <?php elseif ($tab === 'payroll'): ?>
        <?php if (!$items): ?>
            <?= \App\Core\View::partial('partials/empty', ['icon' => 'wallet', 'title' => 'No payroll history', 'text' => 'Payroll records appear here once a month is calculated.']) ?>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Month</th><th class="num">Gross</th><th class="num">Paid leave</th><th class="num">Unpaid days</th><th class="num">Deductions</th><th class="num">Net pay</th><th>Status</th><th></th></tr></thead>
            <tbody><?php foreach ($items as $i): ?>
                <tr><td><?= e(period_label($i['period'])) ?></td><td class="num"><?= e(money($i['gross_earnings'])) ?></td><td class="num"><?= e(days($i['paid_leave_days'])) ?></td>
                    <td class="num"><?= e(days($i['total_unpaid_days'])) ?></td><td class="num"><?= e(money($i['total_deductions'])) ?></td><td class="num strong"><?= e(money($i['net_salary'])) ?></td>
                    <td><?= status_badge($i['run_status']) ?></td>
                    <td class="actions"><a class="btn btn-xs" href="<?= e(url('/payroll/items/' . $i['id'])) ?>">Details</a>
                        <?php if (in_array($i['run_status'], ['finalized', 'paid', 'emailed'], true) && can('payslips.view')): ?><a class="btn btn-xs" href="<?= e(url('/payslips/' . $i['id'] . '/download')) ?>"><?= icon('download', 'icon icon-sm') ?> Payslip</a><?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>

    <?php elseif ($tab === 'advances'): ?>
        <?php if (!$advances): ?>
            <?= \App\Core\View::partial('partials/empty', ['icon' => 'coins', 'title' => 'No salary advances', 'text' => 'Advances given to this employee will appear here.', 'actionUrl' => can('advances.manage') ? '/advances/create?employee_id=' . $e['id'] : null, 'actionLabel' => 'Add advance']) ?>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Date</th><th class="num">Advance</th><th class="num">Settled</th><th class="num">Remaining</th><th class="num">Next settlement</th><th>Status</th><th></th></tr></thead>
            <tbody><?php foreach ($advances as $a): ?>
                <tr><td><?= format_date($a['advance_date']) ?></td><td class="num"><?= e(money($a['amount'])) ?></td><td class="num"><?= e(money($a['settled'])) ?></td>
                    <td class="num strong"><?= e(money($a['remaining'])) ?></td><td class="num"><?= e(money($a['next_settlement'])) ?></td><td><?= status_badge($a['status']) ?></td>
                    <td class="actions"><a class="btn btn-xs" href="<?= e(url('/advances/' . $a['id'])) ?>">View</a></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    <?php elseif ($tab === 'allowances'): ?>
        <div class="card-head"><div><h2>Allowances</h2><p class="small muted">Allowances are part of the salary. To add, change or stop one, use <b>Salary → Promote or revise salary</b>.</p></div>
            <?php if (can('employees.salary')): ?><a class="btn btn-primary btn-sm" href="<?= e(url($base . '?tab=salary#salary-form')) ?>"><?= icon('edit', 'icon icon-sm') ?> Change in salary</a><?php endif; ?></div>
        <?php if (!$allowances): ?>
            <?= \App\Core\View::partial('partials/empty', ['icon' => 'receipt', 'title' => 'No allowances', 'text' => 'This employee does not receive a health, travel or other allowance.']) ?>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Allowance</th><th>How it is paid</th><th class="num">Amount</th><th>Since</th></tr></thead>
            <tbody><?php foreach ($allowances as $a): ?>
                <tr><td class="strong"><?= e($a['type_name']) ?></td>
                    <td><?= (int) $a['requires_receipt'] ? '<span class="badge badge-amber">With receipts — paid when the employee uploads them</span>' : '<span class="badge badge-green">Fixed — added to every salary</span>' ?></td>
                    <td class="num"><?= (int) $a['requires_receipt'] ? ((float) $a['amount'] > 0 ? 'up to ' . e(money($a['amount'])) . ' / month' : '<span class="muted">No limit</span>') : e(money($a['amount'])) . ' / month' ?></td>
                    <td><?= e(period_label($a['effective_from'])) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <?php if ($claims): ?>
        <div class="card-head" style="border-top:1px solid var(--border)"><h2>Claims</h2></div>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Date</th><th>Allowance</th><th>Details</th><th class="num">Claimed</th><th class="num">Approved</th><th>Status</th></tr></thead>
            <tbody><?php foreach ($claims as $c): ?>
                <tr><td class="nowrap"><?= e(format_date($c['expense_date'])) ?></td><td><?= e($c['type_name']) ?></td><td class="small"><?= e($c['description']) ?></td>
                    <td class="num"><?= e(money($c['amount'])) ?></td><td class="num"><?= $c['approved_amount'] !== null ? e(money($c['approved_amount'])) . '<div class="small muted">' . e(period_label($c['pay_period'])) . '</div>' : '—' ?></td>
                    <td><?= status_badge($c['status'] === 'approved' ? 'completed' : ($c['status'] === 'rejected' ? 'failed' : $c['status']), ucfirst($c['status'])) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <p class="small" style="padding:10px 20px;margin:0"><a href="<?= e(url('/allowances')) ?>">Review claims and receipts →</a></p>
        <?php endif; ?>
    <?php endif; ?>
</div>



<?php if (can('employees.review')): ?>
<dialog class="modal" id="changes-dialog">
    <form method="post" action="<?= e(url($base . '/profile/changes')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Request profile changes</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body"><div class="field"><label for="note">What should the employee fix? (sent to them)</label><textarea id="note" name="note" required maxlength="500" rows="3" placeholder="e.g. The selfie is blurry — please retake it in good light. Upload the back side of your CNIC."></textarea></div></div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-danger" type="submit">Send</button></div>
    </form>
</dialog>
<?php endif; ?>
<?php if (can('employees.deactivate')): ?>
<dialog class="modal" id="status-dialog">
    <form method="post" action="<?= e(url($base . '/status')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Change employment status</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="field"><label for="st">Status</label>
                <select id="st" name="status"><?php foreach (['active', 'inactive', 'resigned', 'terminated'] as $st): ?><option value="<?= $st ?>"<?= selected($st, $e['status']) ?>><?= ucfirst($st) ?></option><?php endforeach; ?></select></div>
            <div class="field" data-show-when="status=inactive,resigned,terminated"><label for="exit_date">Last working day</label><input type="date" id="exit_date" name="exit_date" value="<?= e($e['exit_date'] ?? date('Y-m-d')) ?>">
                <div class="help">Payroll deducts working days after this date. A linked portal login is disabled.</div></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button type="submit" class="btn btn-primary">Save status</button></div>
    </form>
</dialog>
<?php endif; ?>
<?php if ($tab === 'attendance' && can('attendance.edit')): ?><?= \App\Core\View::partial('attendance/_manual_dialog', ['fixedEmployee' => $e]) ?><?php endif; ?>

<?php if ($tab === 'onboarding' && can('employees.review')): ?>
<dialog class="modal" id="doc-request-dialog">
    <form method="post" action="<?= e(url($base . '/document-requests')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="replace_document_id" value="">
        <div class="modal-head"><h2>Ask <?= e($e['full_name']) ?> for a document</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="field"><label for="dr_type">Document</label><select id="dr_type" name="doc_type"><?php foreach ($docTypes as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="dr_note">Message to the employee <span class="label-hint">(optional)</span></label><textarea id="dr_note" name="note" rows="3" maxlength="500" placeholder="e.g. The CNIC photo is blurred — please take a clear photo of both sides."></textarea></div>
            <p class="help">The employee gets a notification in the app, on the phone and by email. When they upload it you are notified; a re-uploaded document replaces the old one.</p>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit"><?= icon('send', 'icon icon-sm') ?> Send request</button></div>
    </form>
</dialog>
<?php endif; ?>
<?php if (can('attendance.edit') && $e['attendance_provider'] !== 'remote'): ?>
<dialog class="modal" id="remote-day-dialog">
    <form method="post" action="<?= e(url($base . '/remote-days')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Allow <?= e($e['full_name']) ?> to work from home</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="field"><label for="rd_date">Day</label><input type="date" id="rd_date" name="date" required min="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d')) ?>"></div>
            <div class="field"><label for="rd_note">Note <span class="label-hint">(optional)</span></label><input type="text" id="rd_note" name="note" maxlength="200" placeholder="e.g. Internet engineer visit at home"></div>
            <p class="help">On that day the employee uses the time tracker on a computer (Chrome / Edge, entire screen shared, random screenshots) instead of signing in at the office. The tracked hours decide the day. They get a notification and an email.</p>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Allow</button></div>
    </form>
</dialog>
<?php endif; ?>

<?php if (can('employees.delete')): ?>
<dialog class="modal" id="delete-dialog">
    <form method="post" action="<?= e(url($base . '/delete')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Delete <?= e($e['full_name']) ?> permanently</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="alert alert-error" style="margin-bottom:12px"><?= icon('alert') ?><div><b>This cannot be undone.</b> It permanently removes this employee and <b>all</b> their records: attendance, payroll &amp; payslips, salary history, advances, leave, documents, photos, sign-in &amp; tracker data, and their app login.</div></div>
            <p class="small muted" style="margin-bottom:10px">Prefer to keep records? Use <b>Change status → Resigned/Terminated</b> instead; that keeps history and stops their access.</p>
            <div class="field"><label for="confirm_name">Type the full name to confirm: <b><?= e($e['full_name']) ?></b></label><input type="text" id="confirm_name" name="confirm_name" autocomplete="off" placeholder="<?= e($e['full_name']) ?>" required></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-danger" type="submit"><?= icon('trash', 'icon icon-sm') ?> Delete permanently</button></div>
    </form>
</dialog>
<?php endif; ?>
