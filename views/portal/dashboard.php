<?php if (!empty($trackerUpdate)): ?><a class="alert alert-warning" style="display:flex;text-decoration:none" href="<?= e(url('/portal/tracker-app')) ?>"><?= icon('download') ?><div><b>New Crew Tracker available.</b> Your tracker app is old. Tap here to download the new one, unzip it and open <b>Start Crew Tracker</b> — your token is kept.</div></a><?php endif; ?>
<?php if (!empty($docRequests)):
    $docDays = max(1, (int) setting('document_request_days', 7));
    $docCreated = min(array_map(fn ($q) => strtotime((string) ($q['created_at'] ?? 'now')), $docRequests));
    $docDue = $docCreated + $docDays * 86400;
    $docOverdue = $docDue < strtotime('today');
?>
<a class="alert alert-<?= $docOverdue ? 'error' : 'warning' ?>" style="display:flex;text-decoration:none" href="<?= e(url('/portal/profile')) ?>#doc-requests"><?= icon('alert') ?><div><b>HR asks you for <?= count($docRequests) === 1 ? 'a document' : count($docRequests) . ' documents' ?>.</b> <?= $docOverdue ? 'This is <b>overdue</b> (was due ' . e(date('D, d M', $docDue)) . ') — please upload now.' : 'Please upload by <b>' . e(date('D, d M', $docDue)) . '</b>.' ?> Tap to upload.</div></a>
<?php endif; ?>
<?php
$profileTodo = in_array($employee['profile_status'], ['pending', 'changes_requested'], true);
$advanceTotal = App\Support\Money::fromMinor(array_sum(array_map(fn ($a) => App\Support\Money::toMinor($a['remaining']), $advances)));
?>
<?php if ($profileTodo): ?>
    <a class="banner-task" href="<?= e(url('/portal/profile')) ?>"><?= icon('alert') ?>
        <span><strong><?= $employee['profile_status'] === 'changes_requested' ? 'HR asked you to update your profile' : 'Kindly complete your profile' ?></strong>
        <?= $employee['profile_status'] === 'changes_requested' && $employee['profile_review_note'] ? e($employee['profile_review_note']) : 'Personal details, documents, profile picture and a live selfie.' ?></span></a>
<?php elseif ($employee['profile_status'] === 'submitted'): ?>
    <div class="banner-task" style="background:#eaf0fd;border-color:#cbd8f6;color:#1d3f94"><?= icon('clock') ?><span><strong>Profile under review</strong>HR is reviewing your profile. Sign-in is enabled after approval.</span></div>
<?php endif; ?>

<?php if (!empty($announcements)): ?>
<div class="notice-list mb-2">
    <?php foreach (array_slice($announcements, 0, 3) as $a): ?>
        <a class="notice<?= $a['pinned'] ? ' notice-pin' : '' ?>" href="<?= e(url('/portal/notices')) ?>">
            <div class="notice-head"><?= icon('bell', 'icon icon-sm') ?><b><?= e($a['title']) ?></b><?= $a['pinned'] ? '<span class="badge badge-amber">Pinned</span>' : '' ?></div>
            <div class="notice-body"><?= nl2br(e(mb_strimwidth(trim($a['body']), 0, 160, '…'))) ?></div>
            <div class="notice-date"><?= e(format_date($a['published_at'], 'D, d M')) ?></div>
        </a>
    <?php endforeach; ?>
    <?php if (count($announcements) > 3): ?><a class="small" href="<?= e(url('/portal/notices')) ?>">See all notices →</a><?php endif; ?>
</div>
<?php endif; ?>

<?= \App\Core\View::partial('portal/_punch', ['ctx' => $ctx, 'employee' => $employee]) ?>

<h2 class="section">Overview</h2>
<div class="tiles">
    <a class="tile" href="<?= e(url('/portal/leave')) ?>"><div class="t-label">Paid leave left</div><div class="t-value"><?= e(days($leave['remaining'])) ?></div><div class="t-sub">of <?= e(days($leave['available'])) ?> this month</div></a>
    <a class="tile" href="<?= e(url('/portal/attendance')) ?>"><div class="t-label">Absence &amp; Unpaid Leave</div><div class="t-value"><?= e(days($absenceDays)) ?></div><div class="t-sub">this month</div></a>
<?php if (is_unpaid_intern((int) ($employee['id'] ?? 0))): ?>
    <a class="tile" href="<?= e(url('/portal/payslips')) ?>"><div class="t-label">Internship</div><div class="t-value" style="font-size:18px">Unpaid</div><div class="t-sub">since <?= e(format_date($employee['joining_date'])) ?></div></a>
<?php else: ?>
    <a class="tile" href="<?= e(url('/portal/payslips')) ?>"><div class="t-label">Last payslip</div><div class="t-value" style="font-size:18px"><?= $payslips ? e(money($payslips[0]['net_salary'])) : '—' ?></div><div class="t-sub"><?= $payslips ? e(period_label($payslips[0]['period'])) : 'None yet' ?></div></a>
    <a class="tile" href="<?= e(url('/portal/payslips#advances')) ?>"><div class="t-label">Advance balance</div><div class="t-value" style="font-size:18px"><?= e(money($advanceTotal)) ?></div><div class="t-sub"><?= count($advances) ?> active</div></a>
<?php endif; ?>
</div>

<h2 class="section">Quick actions</h2>
<div class="card">
    <a class="list-item" href="<?= e(url('/portal/leave?tab=apply')) ?>"><span class="stat-icon tone-blue"><?= icon('leave') ?></span><span class="li-main"><span class="li-title">Request leave</span><span class="li-sub">Casual leave 12 h in advance · sick leave any time</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a>
    <a class="list-item" href="<?= e(url('/portal/leave?tab=late')) ?>"><span class="stat-icon tone-amber"><?= icon('clock') ?></span><span class="li-main"><span class="li-title">I'll be late</span><span class="li-sub">Tell HR before the office starts</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a>
    <?php if ($hasAllowances): ?><a class="list-item" href="<?= e(url('/portal/allowances')) ?>"><span class="stat-icon tone-purple"><?= icon('receipt') ?></span><span class="li-main"><span class="li-title">Allowances</span><span class="li-sub">Submit health / travel receipts</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a><?php endif; ?>
    <?php if (is_unpaid_intern((int) ($employee['id'] ?? 0))): ?><a class="list-item" href="<?= e(url('/portal/payslips')) ?>"><span class="stat-icon tone-green"><?= icon('briefcase') ?></span><span class="li-main"><span class="li-title">My Internship</span><span class="li-sub">Your internship details</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a>
    <?php else: ?><a class="list-item" href="<?= e(url('/portal/payslips')) ?>"><span class="stat-icon tone-green"><?= icon('file') ?></span><span class="li-main"><span class="li-title">Payslips</span><span class="li-sub">Download your salary slips</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a><?php endif; ?>
    <button class="list-item" type="button" data-install-app hidden style="width:100%;border:0;background:none;text-align:left;font:inherit;cursor:pointer"><span class="stat-icon tone-purple"><?= icon('download') ?></span><span class="li-main"><span class="li-title">Install the app</span><span class="li-sub">Add Crew HR to your home screen</span></span></button>
</div>

<?php if ($requests): ?>
<h2 class="section">Recent requests</h2>
<div class="card">
    <?php foreach ($requests as $r): ?>
        <a class="list-item" href="<?= e(url('/portal/leave?tab=history')) ?>"><span class="li-main"><span class="li-title"><?= e($r['kind'] === 'late_arrival' ? 'Late arrival' : ($r['leave_type_name'] ?? 'Leave')) ?></span>
            <span class="li-sub"><?= e(format_date($r['start_date'], 'D, d M')) ?><?= $r['end_date'] !== $r['start_date'] ? ' – ' . e(format_date($r['end_date'], 'd M')) : '' ?></span></span><?= status_badge($r['status'] === 'approved' ? 'completed' : ($r['status'] === 'rejected' ? 'failed' : $r['status']), ucfirst($r['status'])) ?></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>
