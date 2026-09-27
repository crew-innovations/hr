<?php
use App\Models\AttendanceStatus;
$editable = can('attendance.edit') && !$locked;
$prev = date('Y-m-d', strtotime($date . ' -1 day'));
$next = date('Y-m-d', strtotime($date . ' +1 day'));
?>
<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/attendance')) ?>">Attendance</a> / Daily sheet</div>
        <h1><?= e(date('l, d F Y', strtotime($date))) ?></h1>
        <p><?= $holiday ? 'Public holiday: ' . e($holiday) : ($isWorking ? 'Working day' : 'Weekly off day') ?> · <?= count($rows) ?> employee(s)</p></div>
    <div class="page-actions">
        <div class="btn-group">
            <a class="btn btn-sm" href="<?= e(url('/attendance/day', ['date' => $prev, 'department_id' => $departmentId])) ?>" aria-label="Previous day"><?= icon('chevron-left', 'icon icon-sm') ?></a>
            <form method="get" action="<?= e(url('/attendance/day')) ?>" style="display:contents"><input type="date" name="date" value="<?= e($date) ?>" data-autosubmit style="height:32px;width:160px;border-radius:0;margin-left:-1px" aria-label="Date"><?php if ($departmentId): ?><input type="hidden" name="department_id" value="<?= (int) $departmentId ?>"><?php endif; ?></form>
            <a class="btn btn-sm" href="<?= e(url('/attendance/day', ['date' => $next, 'department_id' => $departmentId])) ?>" aria-label="Next day"><?= icon('chevron-right', 'icon icon-sm') ?></a>
        </div>
        <a class="btn btn-sm" href="<?= e(url('/attendance', ['period' => substr($date, 0, 7)])) ?>">Monthly sheet</a>
        <?php if ($editable): ?><button class="btn btn-sm btn-primary" type="button" data-open-dialog="manual-dialog" data-fill-employee-id="" data-fill-date="<?= e(min($date, date('Y-m-d'))) ?>" data-fill-check-in="" data-fill-check-out="" data-fill-status="auto" data-fill-reason=""><?= icon('plus', 'icon icon-sm') ?> Add attendance manually</button><?php endif; ?>
    </div>
</div>

<?php if ($locked): ?>
    <div class="alert alert-warning"><?= icon('lock') ?><div><strong>This payroll has already been finalized.</strong> Changing attendance may affect the finalized payroll. <?= can('payroll.reopen') ? 'Reopen the payroll first to make corrections.' : '' ?></div></div>
<?php endif; ?>

<form class="card" method="post" action="<?= e(url('/attendance/day')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="date" value="<?= e($date) ?>">
    <div class="filters" style="justify-content:space-between">
        <div class="f"><label for="dept">Department</label>
            <select id="dept" form="dept-filter" name="department_id" data-autosubmit><option value="">All departments</option>
                <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($d['id'], $departmentId) ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <?php if ($editable && $rows): ?>
        <div class="page-actions">
            <button class="btn btn-sm" type="button" data-fill-all="present"><?= icon('check', 'icon icon-sm') ?> Set unmarked to Present</button>
            <button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Save attendance</button>
        </div>
        <?php endif; ?>
    </div>
    <?php if (!$rows): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'users', 'title' => 'No employees for this date', 'text' => 'Only employees employed on this date are listed.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th style="width:230px">Status</th><th style="width:190px">Leave type</th><th>Remarks</th><th>In / Out</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $id = (int) $r['id']; ?>
            <tr>
                <td><div class="person" style="min-width:0"><div><a class="name" href="<?= e(url('/employees/' . $id)) ?>"><?= e($r['full_name']) ?></a><span class="sub"><?= e($r['employee_code']) ?> · <?= e($r['department'] ?? '—') ?></span></div></div></td>
                <td>
                    <select name="status[<?= $id ?>]" <?= $editable ? '' : 'disabled' ?> data-day-status aria-label="Status for <?= e($r['full_name']) ?>">
                        <option value="">— Not marked —</option>
                        <?php foreach (AttendanceStatus::ALL as $st => $m): ?><option value="<?= $st ?>"<?= selected($st, $r['status']) ?> title="<?= e(AttendanceStatus::HINTS[$st]) ?>"><?= e($m['code'] . ' — ' . $m['label']) ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($r['status'] && AttendanceStatus::isLeave($r['status']) && (float) $r['unpaid_days'] > 0): ?><div class="help" style="color:var(--red)"><?= e(days($r['unpaid_days'])) ?> day unpaid (no balance)</div><?php endif; ?>
                </td>
                <td><select name="leave_type[<?= $id ?>]" <?= $editable ? '' : 'disabled' ?> aria-label="Leave type"><option value="">—</option>
                    <?php foreach ($leaveTypes as $lt): ?><option value="<?= (int) $lt['id'] ?>"<?= selected($lt['id'], $r['leave_type_id']) ?>><?= e($lt['name']) ?></option><?php endforeach; ?></select></td>
                <td><input type="text" name="remarks[<?= $id ?>]" value="<?= e($r['remarks'] ?? '') ?>" maxlength="255" <?= $editable ? '' : 'disabled' ?> aria-label="Remarks"></td>
                <td class="nowrap"><span class="muted"><?= $r['check_in'] ? e(substr($r['check_in'], 0, 5) . ' – ' . ($r['check_out'] ? substr((string) $r['check_out'], 0, 5) : '…')) : '—' ?></span>
                    <?php if ($editable && $date <= date('Y-m-d')): ?><button class="btn btn-xs" type="button" title="Enter sign-in / sign-out times" data-open-dialog="manual-dialog" data-fill-employee-id="<?= $id ?>" data-fill-date="<?= e($date) ?>"
                        data-fill-check-in="<?= e(substr((string) $r['check_in'], 0, 5)) ?>" data-fill-check-out="<?= e(substr((string) $r['check_out'], 0, 5)) ?>" data-fill-status="auto" data-fill-reason=""><?= icon('clock', 'icon icon-sm') ?> Times</button><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if ($editable): ?><div class="form-actions"><button class="btn btn-primary" type="submit">Save attendance</button></div><?php endif; ?>
    <?php endif; ?>
</form>
<form id="dept-filter" method="get" action="<?= e(url('/attendance/day')) ?>"><input type="hidden" name="date" value="<?= e($date) ?>"></form>
<?php if ($editable): ?><?= \App\Core\View::partial('attendance/_manual_dialog', []) ?><?php endif; ?>
