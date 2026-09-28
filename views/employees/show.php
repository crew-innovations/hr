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
        <?php if (can('employees.deactivate')): ?><button class="btn" type="button" data-open-dialog="status-dialog"><?= icon('user', 'icon icon-sm') ?> Change status</button><?php endif; ?>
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
        <div class="card-head" style="border-top:1px solid var(--border)"><h2>Documents</h2></div>
        <?php if (!$documents): ?><div class="card-body muted">No documents uploaded.</div><?php else: ?>
        <table class="table"><thead><tr><th>Type</th><th>File</th><th>Uploaded</th><th></th></tr></thead><tbody>
            <?php foreach ($documents as $d): ?><tr><td class="strong"><?= e($docTypes[$d['doc_type']] ?? $d['doc_type']) ?><?php if ($d['title']): ?><div class="small muted"><?= e($d['title']) ?></div><?php endif; ?></td>
                <td><a href="<?= e(url($base . '/documents/' . $d['id'])) ?>" target="_blank" rel="noopener"><?= e($d['original_name']) ?></a> <span class="small muted"><?= e(number_format($d['file_size'] / 1024)) ?> KB</span></td>
                <td class="small"><?= e($d['uploaded_by_name'] ?? '') ?> · <?= format_datetime($d['created_at']) ?></td>
                <td class="actions"><?php if (can('employees.review')): ?><form class="inline-form" method="post" action="<?= e(url($base . '/documents/' . $d['id'] . '/delete')) ?>" data-confirm="Remove this document?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Remove</button></form><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>
        <?php if (can('employees.review')): ?>
        <form class="card-body" style="border-top:1px solid var(--border);display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end" method="post" action="<?= e(url($base . '/documents')) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <div><label for="doc_type">Type</label><select id="doc_type" name="doc_type"><?php foreach ($docTypes as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div><label for="doc_title">Title</label><input id="doc_title" name="title" maxlength="150"></div>
            <div style="flex:1;min-width:220px"><label for="document">File (PDF/JPG/PNG, 5 MB)</label><input type="file" id="document" name="document" required></div>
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

    <?php elseif ($tab === 'attendance'): ?>
        <div class="filters" style="justify-content:space-between">
            <?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => $base, 'query' => ['tab' => 'attendance']]) ?>
            <div class="small text-2">Paid leave: <b><?= e(days($monthLeave['used'])) ?></b> used of <?= e(days($monthLeave['available'])) ?> · Unpaid leave: <b><?= e(days($monthLeave['unpaid'])) ?></b></div>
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

    <?php elseif ($tab === 'salary'): ?>
        <div class="card-body">
            <?php if ($salary): ?>
                <div class="grid grid-4">
                    <?php foreach (['basic_salary' => 'Basic', 'allowances' => 'Allowances', 'bonus' => 'Bonus', 'commission' => 'Commission'] as $k => $l): ?>
                        <div><div class="muted small"><?= $l ?></div><div class="strong" style="font-size:17px"><?= e(money($salary[$k])) ?></div></div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?><div class="alert alert-warning"><?= icon('alert') ?><div>No salary structure. Payroll will skip this employee until a salary is added.</div></div><?php endif; ?>
        </div>
        <?php if (can('employees.salary')): ?>
        <form class="card-body" style="border-top:1px solid var(--border)" method="post" action="<?= e(url($base . '/salary')) ?>">
            <?= csrf_field() ?>
            <h3 class="mb-2">Change salary</h3>
            <p class="muted small">Creates a new salary record from the effective date. Earlier payrolls and payslips keep the salary that applied at the time.</p>
            <div class="form-grid-3">
                <?php foreach (['basic_salary' => 'Basic salary *', 'allowances' => 'Allowances', 'bonus' => 'Bonus', 'commission' => 'Commission', 'other_earnings' => 'Other earnings'] as $k => $l): ?>
                    <div class="field"><label for="s_<?= $k ?>"><?= $l ?></label><div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input id="s_<?= $k ?>" type="text" inputmode="decimal" name="<?= $k ?>" value="<?= e(old($k, $salary[$k] ?? '0')) ?>" class="<?= has_error($k) ?>"></div><?= error_for($k) ?></div>
                <?php endforeach; ?>
                <div class="field"><label for="effective_from">Effective from *</label><input id="effective_from" type="date" name="effective_from" value="<?= e(old('effective_from', date('Y-m-01', strtotime('first day of next month')))) ?>" class="<?= has_error('effective_from') ?>"><?= error_for('effective_from') ?></div>
                <div class="field span-3"><label for="reason">Reason</label><input id="reason" type="text" name="reason" maxlength="255" placeholder="e.g. Annual increment" value="<?= e(old('reason')) ?>"></div>
            </div>
            <button class="btn btn-primary" type="submit">Save new salary</button>
        </form>
        <?php endif; ?>
        <div class="card-head" style="border-top:1px solid var(--border)"><h2>Salary history</h2></div>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Effective from</th><th class="num">Basic</th><th class="num">Allowances</th><th class="num">Bonus</th><th class="num">Commission</th><th class="num">Other</th><th>Reason</th><th>By</th></tr></thead>
            <tbody><?php foreach ($history as $h): ?>
                <tr><td><?= format_date($h['effective_from']) ?></td><td class="num"><?= e(money($h['basic_salary'])) ?></td><td class="num"><?= e(money($h['allowances'])) ?></td>
                    <td class="num"><?= e(money($h['bonus'])) ?></td><td class="num"><?= e(money($h['commission'])) ?></td><td class="num"><?= e(money($h['other_earnings'])) ?></td>
                    <td><?= e($h['reason'] ?? '') ?></td><td class="muted"><?= e($h['created_by_name'] ?? 'System') ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>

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
        <div class="card-head"><div><h2>Allowances</h2><p class="small muted">Only employees you add an allowance for get it. Tick <b>Receipts required</b> if they must submit receipts before it is paid.</p></div>
            <button class="btn btn-primary btn-sm" type="button" data-open-dialog="allowance-dialog" data-fill-allowance-type-id="" data-fill-monthly-amount="" data-fill-effective-from="<?= e(\App\Support\Period::current()->key()) ?>" data-fill-notes="" data-checks='{"requires_receipt":true,"is_active":true}'><?= icon('plus', 'icon icon-sm') ?> Add allowance</button></div>
        <?php if (!$allowances): ?>
            <?= \App\Core\View::partial('partials/empty', ['icon' => 'receipt', 'title' => 'No allowances', 'text' => 'This employee does not receive a health, travel or other allowance.']) ?>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Allowance</th><th class="num">Amount / limit</th><th>Receipts</th><th>From</th><th>Status</th><th></th></tr></thead>
            <tbody><?php foreach ($allowances as $a): ?>
                <tr><td class="strong"><?= e($a['type_name']) ?><?php if ($a['notes']): ?><div class="small muted"><?= e($a['notes']) ?></div><?php endif; ?></td>
                    <td class="num"><?= (float) $a['monthly_amount'] > 0 ? e(money($a['monthly_amount'])) . ' / month' : '<span class="muted">No limit</span>' ?></td>
                    <td><?= $a['requires_receipt'] ? '<span class="badge badge-amber">Required — paid per approved claim</span>' : '<span class="badge badge-green">Not required — paid every month</span>' ?></td>
                    <td><?= e(period_label($a['effective_from'])) ?></td>
                    <td><?= $a['is_active'] ? status_badge('active') : status_badge('inactive', 'Stopped') ?></td>
                    <td class="actions"><button class="btn btn-xs" type="button" data-open-dialog="allowance-dialog" data-fill-allowance-type-id="<?= (int) $a['allowance_type_id'] ?>" data-fill-monthly-amount="<?= e($a['monthly_amount']) ?>"
                        data-fill-effective-from="<?= e($a['effective_from']) ?>" data-fill-notes="<?= e((string) $a['notes']) ?>" data-checks='<?= e(json_encode(['requires_receipt' => (bool) $a['requires_receipt'], 'is_active' => (bool) $a['is_active']])) ?>'>Edit</button></td></tr>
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

<?php if (can('allowances.manage') && $tab === 'allowances'): ?>
<dialog class="modal" id="allowance-dialog">
    <form method="post" action="<?= e(url($base . '/allowances')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Allowance for <?= e($e['full_name']) ?></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="field"><label for="al_type">Allowance</label><select id="al_type" name="allowance_type_id" required><option value="">Choose…</option>
                <?php foreach ($allowanceTypes as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
            <input type="hidden" name="requires_receipt" value="0">
            <label class="check"><input type="checkbox" name="requires_receipt" value="1" checked> <span><b>Receipts required</b> — the employee submits receipts in the app; only approved claims are paid</span></label>
            <div class="form-grid mt-2">
                <div class="field"><label for="al_amount">Monthly amount / limit (<?= e(setting('currency_symbol', 'Rs.')) ?>)</label><input id="al_amount" name="monthly_amount" inputmode="decimal" required placeholder="e.g. 5000"><div class="help">Receipts required: the most that can be paid per month (0 = no limit). Otherwise: the fixed amount paid every month.</div></div>
                <div class="field"><label for="al_from">Starts from (payroll month)</label><input id="al_from" name="effective_from" type="month" required></div>
            </div>
            <div class="field"><label for="al_notes">Notes (optional)</label><input id="al_notes" name="notes" maxlength="255"></div>
            <input type="hidden" name="is_active" value="0">
            <label class="check"><input type="checkbox" name="is_active" value="1" checked> Active (untick to stop this allowance)</label>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</dialog>
<?php endif; ?>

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
