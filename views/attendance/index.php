<?php
use App\Models\AttendanceStatus;
/** @var App\Support\Period $period @var App\Services\CalendarService $calendar */
$holidays = $calendar->holidays($period);
$today = date('Y-m-d');
$editable = can('attendance.edit') && !$locked;
$defaultDate = $period->contains($today) ? $today : $period->start()->format('Y-m-d');
$query = array_filter(['department_id' => $filters['department_id'], 'employee_id' => $filters['employee_id'], 'search' => $filters['search'], 'status' => $filters['status']]);
$config = [
    'markUrl' => url('/attendance/mark'),
    'leaveTypes' => array_map(fn ($l) => ['id' => (int) $l['id'], 'name' => $l['name'], 'uses_balance' => (bool) $l['uses_balance'], 'always_paid' => (bool) $l['always_paid']], $leaveTypes),
    'statuses' => [],
];
foreach (AttendanceStatus::ALL as $st => $m) {
    $config['statuses'][$st] = ['code' => $m['code'], 'label' => $m['label'], 'short' => $m['short'], 'tone' => $m['tone'], 'leave' => $m['leaveHalves'] > 0, 'hint' => AttendanceStatus::HINTS[$st]];
}
?>
<div class="page-head">
    <div><h1>Attendance</h1><p>Monthly attendance sheet · click a day to mark or change it</p></div>
    <div class="page-actions">
        <?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/attendance', 'query' => $query]) ?>
        <a class="btn" href="<?= e(url('/attendance/day')) ?>"><?= icon('list', 'icon icon-sm') ?> Daily sheet</a>
        <a class="btn" href="<?= e(url('/attendance/sign-ins')) ?>"><?= icon('fingerprint', 'icon icon-sm') ?> Sign-in log</a>
        <?php if (can('attendance.import')): ?><a class="btn" href="<?= e(url('/attendance/import')) ?>"><?= icon('upload', 'icon icon-sm') ?> Import</a><?php endif; ?>
        <?php if ($editable): ?><form method="post" action="<?= e(url('/attendance/run-absentees')) ?>" style="display:inline" data-confirm="Mark everyone who has not signed in today (after the sign-in close time) as Absent now?"><?= csrf_field() ?><button class="btn" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Mark absentees now</button></form>
        <button class="btn btn-primary" type="button" data-open-dialog="bulk-dialog"><?= icon('calendar-check', 'icon icon-sm') ?> Bulk update</button><?php endif; ?>
    </div>
</div>

<?php if ($locked): ?>
    <div class="alert alert-warning"><?= icon('lock') ?><div><strong>This payroll has already been finalized.</strong> Changing attendance may affect the finalized payroll, so <?= e($period->label()) ?> is read-only.
        <?php if (can('payroll.reopen')): ?> An authorised user can <a href="<?= e(url('/payroll', ['period' => $period->key()])) ?>">reopen the payroll</a> to make corrections (the action is audited).<?php endif; ?></div></div>
<?php endif; ?>

<div class="card">
    <form class="filters" method="get" action="<?= e(url('/attendance')) ?>">
        <input type="hidden" name="period" value="<?= e($period->key()) ?>">
        <div class="f-grow"><label for="search">Employee</label><input type="search" id="search" name="search" value="<?= e($filters['search']) ?>" placeholder="Name or employee ID"></div>
        <div class="f"><label for="department_id">Department</label><select id="department_id" name="department_id" data-autosubmit><option value="">All departments</option>
            <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($d['id'], $filters['department_id']) ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="f"><label for="status">Has status</label><select id="status" name="status" data-autosubmit><option value="">Any</option>
            <?php foreach (AttendanceStatus::ALL as $st => $m): ?><option value="<?= $st ?>"<?= selected($st, $filters['status']) ?>><?= e($m['label']) ?></option><?php endforeach; ?></select></div>
        <div><button class="btn" type="submit">Filter</button></div>
    </form>
    <div class="att-legend">
        <?php foreach (AttendanceStatus::ALL as $st => $m): ?><span title="<?= e(AttendanceStatus::HINTS[$st]) ?>"><span class="code code-<?= $m['tone'] ?>"><?= $m['code'] ?></span><?= e($m['label']) ?></span><?php endforeach; ?>
        <span><span class="code code-gray">*</span> partly/fully unpaid leave</span>
    </div>
    <?php if (!$grid['employees']): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'users', 'title' => 'No employees to show', 'text' => 'Add employees or change the filters to see the attendance sheet.', 'actionUrl' => can('employees.create') ? '/employees/create' : null, 'actionLabel' => 'Add Employee']) ?>
    <?php else: ?>
    <div class="att-wrap" data-attendance-grid>
        <table class="att">
            <thead><tr>
                <th class="emp">Employee</th>
                <?php foreach ($period->dates() as $date):
                    $weekend = $calendar->isWeekend($date) || isset($holidays[$date]); ?>
                    <th class="<?= $weekend ? 'wk' : '' ?><?= $date === $today ? ' today' : '' ?>" title="<?= e($holidays[$date] ?? '') ?>"><?= (int) substr($date, 8) ?><small><?= e(substr(date('D', strtotime($date)), 0, 2)) ?></small></th>
                <?php endforeach; ?>
                <th title="Present days">P</th><th title="Paid leave used">PL</th><th title="Unpaid days (absent, unpaid leave, half-day absent)">UP</th><th title="Paid leave balance remaining">Bal</th>
            </tr></thead>
            <tbody>
            <?php foreach ($grid['employees'] as $emp):
                $recs = $grid['records'][(int) $emp['id']] ?? [];
                $present = 0; $paid = 0; $unpaid = 0;
                foreach ($recs as $r) {
                    $present += AttendanceStatus::meta($r['status'])['workedHalves'];
                    $paid += App\Support\Days::toHalves($r['paid_leave_days']);
                    $unpaid += App\Support\Days::toHalves($r['unpaid_days']);
                }
                ?>
                <tr>
                    <td class="emp"><a class="name" href="<?= e(url('/employees/' . $emp['id'], ['tab' => 'attendance', 'period' => $period->key()])) ?>"><?= e($emp['full_name']) ?></a><span class="sub"><?= e($emp['employee_code']) ?><?= $emp['department'] ? ' · ' . e($emp['department']) : '' ?></span></td>
                    <?php foreach ($period->dates() as $date):
                        $r = $recs[$date] ?? null;
                        $outside = $date < $emp['joining_date'] || ($emp['exit_date'] && $date > $emp['exit_date']);
                        $weekend = $calendar->isWeekend($date) || isset($holidays[$date]);
                        $m = $r ? AttendanceStatus::meta($r['status']) : null;
                        $partUnpaid = $r && AttendanceStatus::isLeave($r['status']) && (float) $r['unpaid_days'] > 0;
                        ?>
                        <td class="<?= $weekend ? 'wk' : '' ?>">
                            <?php if ($outside): ?><span class="cell na" title="Not employed on this date"></span>
                            <?php else: ?>
                            <button type="button" class="cell" <?= $editable ? '' : 'disabled' ?>
                                data-employee="<?= (int) $emp['id'] ?>" data-date="<?= e($date) ?>" data-name="<?= e($emp['full_name']) ?>"
                                data-date-label="<?= e(date('l, d F Y', strtotime($date))) ?><?= isset($holidays[$date]) ? ' · ' . e($holidays[$date]) : '' ?>"
                                data-status="<?= e($r['status'] ?? '') ?>" data-leave-type="<?= e($r['leave_type_id'] ?? '') ?>" data-remarks="<?= e($r['remarks'] ?? '') ?>"
                                title="<?= e($m ? $m['label'] . ($r['leave_type_name'] ? ' — ' . $r['leave_type_name'] : '') . ($partUnpaid ? ' — ' . days($r['unpaid_days']) . ' unpaid' : '') . ($r['remarks'] ? ' — ' . $r['remarks'] : '') : (isset($holidays[$date]) ? $holidays[$date] : 'Not marked')) ?>">
                                <?php if ($m): ?><span class="code code-<?= $m['tone'] ?>"><?= e($m['code']) ?><?= $partUnpaid ? '*' : '' ?></span><?php endif; ?>
                            </button>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    <td class="sum"><?= e(days(App\Support\Days::fromHalves($present))) ?></td>
                    <td class="sum"><?= e(days(App\Support\Days::fromHalves($paid))) ?></td>
                    <td class="sum" style="<?= $unpaid ? 'color:var(--red)' : '' ?>"><?= e(days(App\Support\Days::fromHalves($unpaid))) ?></td>
                    <td class="sum" data-balance="<?= (int) $emp['id'] ?>"><?= e(days($balances[(int) $emp['id']]['remaining'] ?? '0')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
<script type="application/json" id="attendance-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<?php if ($editable): ?>
<dialog class="modal" id="bulk-dialog">
    <form method="post" action="<?= e(url('/attendance/bulk')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Bulk update attendance</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="field"><label for="b_from">From</label><input type="date" id="b_from" name="from" value="<?= e($defaultDate) ?>" required></div>
                <div class="field"><label for="b_to">To</label><input type="date" id="b_to" name="to" value="<?= e($defaultDate) ?>" required></div>
            </div>
            <div class="field"><label for="b_status">Status</label><select id="b_status" name="status">
                <?php foreach (AttendanceStatus::ALL as $st => $m): ?><option value="<?= $st ?>"><?= e($m['label']) ?></option><?php endforeach; ?></select>
                <div class="help">Half Day Absent deducts 0.5 day; Half Day Leave uses 0.5 paid leave. Weekends and holidays are skipped automatically.</div></div>
            <div class="field" data-show-when="status=leave,half_day_leave"><label for="b_lt">Leave type</label><select id="b_lt" name="leave_type_id">
                <?php foreach ($leaveTypes as $lt): ?><option value="<?= (int) $lt['id'] ?>"><?= e($lt['name']) ?><?= $lt['uses_balance'] || $lt['always_paid'] ? '' : ' (unpaid)' ?></option><?php endforeach; ?></select></div>
            <div class="field"><label>Apply to</label>
                <label class="check"><input type="radio" name="scope" value="all" checked> All active employees</label>
                <label class="check mt-1"><input type="radio" name="scope" value="department"> A department</label>
                <label class="check mt-1"><input type="radio" name="scope" value="selected"> Selected employees</label></div>
            <div class="field" data-show-when="scope=department"><select name="department_id" aria-label="Department"><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
            <div class="field" data-show-when="scope=selected">
                <div style="max-height:180px;overflow:auto;border:1px solid var(--border);border-radius:8px;padding:8px">
                    <label class="check mb-2"><input type="checkbox" data-check-all="employee_ids[]"> <b>Select all</b></label>
                    <?php foreach ($employeeOptions as $o): ?><label class="check" style="margin:4px 0"><input type="checkbox" name="employee_ids[]" value="<?= (int) $o['id'] ?>"> <?= e($o['full_name']) ?> <span class="muted small"><?= e($o['employee_code']) ?></span></label><?php endforeach; ?>
                </div>
            </div>
            <div class="field"><label for="b_remarks">Remarks / reason</label><input id="b_remarks" name="remarks" maxlength="255" list="exception-reasons-bulk" placeholder="Required for Exception Leave, e.g. Bad weather"><datalist id="exception-reasons-bulk"><option value="Bad weather"><option value="Personal matter"><option value="Office closed"><option value="Extra leave approved by management"></datalist><div class="help"><b>Exception Leave</b> is paid and does not use the monthly balance — e.g. a bad-weather day for everyone.</div></div>
            <label class="check"><input type="checkbox" name="overwrite" value="1"> Overwrite days that are already marked</label>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Apply</button></div>
    </form>
</dialog>
<?php endif; ?>
