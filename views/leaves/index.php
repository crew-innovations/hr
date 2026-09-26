<?php use App\Models\AttendanceStatus; ?>
<div class="page-head">
    <div><h1>Leaves</h1><p>Paid leave: <?= e(days(setting('monthly_paid_leave', '2'))) ?> day(s) per month<?= App\Core\App::settings()->bool('leave_carry_forward') ? ', unused leave carries forward' : ', no carry forward' ?> · balances are calculated from attendance</p></div>
    <div class="page-actions">
        <?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/leaves', 'query' => ['department_id' => $departmentId]]) ?>
        <a class="btn" href="<?= e(url('/leaves/types')) ?>"><?= icon('sliders', 'icon icon-sm') ?> Leave types</a>
        <a class="btn" href="<?= e(url('/holidays')) ?>"><?= icon('calendar', 'icon icon-sm') ?> Holidays</a>
    </div>
</div>

<div class="alert alert-info"><?= icon('info') ?><div><b>Half Day Leave (HDL)</b> uses 0.5 day from the paid balance. <b>Half Day Absent (HDA)</b> never uses the balance — it always deducts 0.5 day salary. Leave taken beyond the balance becomes unpaid automatically.</div></div>

<div class="card">
    <form class="filters" method="get" action="<?= e(url('/leaves')) ?>">
        <input type="hidden" name="period" value="<?= e($period->key()) ?>">
        <div class="f"><label for="department_id">Department</label><select id="department_id" name="department_id" data-autosubmit><option value="">All departments</option>
            <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($d['id'], $departmentId) ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    </form>
    <?php if (!$employees): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'users', 'title' => 'No active employees', 'text' => 'Leave balances appear once employees are added.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th class="num">Monthly allocation</th><th class="num">Carried forward</th><th class="num">Adjustment</th><th class="num">Used (paid)</th><th class="num">Remaining</th><th class="num">Unpaid leave</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($employees as $e): $s = $summaries[(int) $e['id']]; ?>
            <tr>
                <td><div class="person"><div><a class="name" href="<?= e(url('/employees/' . $e['id'], ['tab' => 'leave'])) ?>"><?= e($e['full_name']) ?></a><span class="sub"><?= e($e['employee_code']) ?> · <?= e($e['department'] ?? '—') ?></span></div></div></td>
                <td class="num"><?= e(days($s['allocated'])) ?></td>
                <td class="num"><?= e(days($s['carried'])) ?></td>
                <td class="num"><?= (float) $s['adjustment'] != 0 ? e(days($s['adjustment'])) : '—' ?></td>
                <td class="num"><?= e(days($s['used'])) ?></td>
                <td class="num strong"><?= e(days($s['remaining'])) ?></td>
                <td class="num"><?= (float) $s['unpaid'] > 0 ? '<span class="badge badge-red">' . e(days($s['unpaid'])) . '</span>' : '0' ?></td>
                <td class="actions"><?php if (can('leaves.manage') && !$locked): ?><button class="btn btn-xs" type="button" data-open-dialog="adjust-dialog" data-fill-employee-id="<?= (int) $e['id'] ?>" data-fill-employee-name="<?= e($e['full_name']) ?>" data-fill-adjustment="<?= e(days($s['adjustment'])) ?>">Adjust</button><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>

<div class="card mt-3">
    <div class="card-head"><div><h2>Leave history — <?= e($period->label()) ?></h2><p>Most recent first</p></div></div>
    <?php if (!$recent): ?><div class="card-body muted">No leave recorded this month.</div><?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Date</th><th>Employee</th><th>Leave type</th><th>Kind</th><th class="num">Duration</th><th>Paid / Unpaid</th></tr></thead>
        <tbody><?php foreach ($recent as $r): ?>
            <tr><td class="nowrap"><?= format_date($r['attendance_date'], 'D, d M') ?></td><td><a href="<?= e(url('/employees/' . $r['employee_id'], ['tab' => 'leave'])) ?>"><?= e($r['full_name']) ?></a></td>
                <td><?= e($r['leave_type'] ?? 'Unpaid Leave') ?></td><td><?= e(AttendanceStatus::meta($r['status'])['label']) ?></td>
                <td class="num"><?= $r['status'] === 'half_day_leave' ? '0.5' : '1' ?></td>
                <td><?php if ((float) $r['paid_leave_days'] > 0): ?><span class="badge badge-green"><?= e(days($r['paid_leave_days'])) ?> paid</span> <?php endif; ?><?php if ((float) $r['unpaid_days'] > 0): ?><span class="badge badge-red"><?= e(days($r['unpaid_days'])) ?> unpaid</span><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<dialog class="modal" id="adjust-dialog">
    <form method="post" action="<?= e(url('/leaves/adjust')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="employee_id"><input type="hidden" name="period" value="<?= e($period->key()) ?>">
        <div class="modal-head"><h2>Adjust leave — <span data-text="employee_name"></span></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <p class="muted">Adds or removes paid leave days for <?= e($period->label()) ?> only. Use steps of 0.5 (e.g. 1, -0.5).</p>
            <div class="field"><label for="adj">Adjustment (days)</label><input id="adj" name="adjustment" type="number" step="0.5" min="-31" max="31" required></div>
            <div class="field"><label for="note">Reason</label><input id="note" name="note" required maxlength="255" placeholder="e.g. Compensatory leave for weekend work"></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save adjustment</button></div>
    </form>
</dialog>
