<div class="page-head"><div><h1>Leave requests</h1><p>Leave, late-arrival, leave-early and fix-attendance requests sent from the employee portal.</p></div></div>
<div class="card">
    <nav class="tabs">
        <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'all' => 'All'] as $k => $l): ?>
            <a href="<?= e(url('/leave-requests', ['status' => $k])) ?>" class="<?= $status === $k ? 'active' : '' ?>"><?= e($l) ?><?= $k !== 'all' && !empty($counts[$k]) ? ' (' . (int) $counts[$k] . ')' : '' ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$rows): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'leave', 'title' => $status === 'pending' ? 'No pending requests' : 'Nothing here', 'text' => 'Employees send leave requests and late notices from their portal.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Request</th><th>Dates</th><th>Reason</th><th>Balance</th><th>Status</th><th></th></tr></thead>
        <tbody><?php foreach ($rows as $r): $b = $balances[$r['employee_id']] ?? null; ?>
            <tr>
                <td><a class="strong" href="<?= e(url('/employees/' . $r['employee_id'])) ?>"><?= e($r['full_name']) ?></a><div class="small muted"><?= e($r['employee_code']) ?> · <?= e($r['department'] ?? '') ?></div></td>
                <td><?php if ($r['kind'] === 'early_leave'): ?><span class="badge badge-purple">Leave early</span><div class="small muted">At <?= e(substr((string) $r['leave_at'], 0, 5)) ?></div>
                    <?php elseif ($r['kind'] === 'correction'): $t = static fn ($v) => $v ? date('h:i A', strtotime((string) $v)) : '—'; ?><span class="badge badge-green">Fix attendance</span>
                        <div class="small">Asks: <?= $r['corr_check_in'] ? 'in <b>' . e($t($r['corr_check_in'])) . '</b> ' : '' ?><?= $r['corr_check_out'] ? 'out <b>' . e($t($r['corr_check_out'])) . '</b>' : '' ?></div>
                        <div class="small muted">Recorded: <?= $r['rec_status'] ? e(App\Models\AttendanceStatus::meta($r['rec_status'])['label']) . ' · in ' . e($t($r['rec_in'])) . ' · out ' . e($t($r['rec_out'])) : 'nothing' ?></div>
                        <div class="small" style="margin-top:3px">Check:
                            <a href="<?= e(url('/attendance/sign-ins', ['employee_id' => $r['employee_id']])) ?>" target="_blank" rel="noopener">sign-ins &amp; location</a> ·
                            <a href="<?= e(url('/attendance/day', ['date' => $r['start_date']])) ?>" target="_blank" rel="noopener">day sheet</a>
                            <?php if ($r['attendance_provider'] === 'remote'): ?> · <a href="<?= e(url('/tracker', ['date' => $r['start_date'], 'employee_id' => $r['employee_id']])) ?>" target="_blank" rel="noopener">tracked work</a><?php endif; ?>
                            <?php if (!empty($r['proof_path'])): ?> · <a href="<?= e(url('/leave-requests/' . $r['id'] . '/proof')) ?>" target="_blank" rel="noopener"><?= icon('file', 'icon icon-sm') ?> proof</a><?php endif; ?>
                        </div>
                    <?php elseif ($r['kind'] === 'remote_day'): ?><span class="badge badge-teal">Work from home</span><div class="small muted">Time tracker on PC</div>
                    <?php elseif ($r['kind'] === 'late_arrival'): ?><span class="badge badge-amber">Late arrival</span><div class="small muted">Expected ~<?= e(substr((string) $r['expected_arrival'], 0, 5)) ?></div>
                    <?php else: ?><span class="badge badge-blue"><?= e($r['leave_type_name'] ?? 'Leave') ?></span><div class="small muted"><?= $r['day_part'] === 'half' ? 'Half day' : e(days($r['working_days'])) . ' working day(s)' ?><?= $r['uses_balance'] ? '' : ' · unpaid' ?></div><?php endif; ?></td>
                <td class="nowrap"><?= e(format_date($r['start_date'], 'D, d M')) ?><?= $r['end_date'] !== $r['start_date'] ? '<br>→ ' . e(format_date($r['end_date'], 'D, d M')) : '' ?><div class="small muted">sent <?= e(format_datetime($r['created_at'])) ?></div></td>
                <td class="small" style="max-width:280px"><?= e($r['reason']) ?><?php if ($r['review_note']): ?><div class="muted">HR: <?= e($r['review_note']) ?></div><?php endif; ?></td>
                <td class="small"><?= $b ? e(days($b['remaining'])) . ' left of ' . e(days($b['available'])) : '—' ?></td>
                <td><?= status_badge($r['status'] === 'approved' ? 'completed' : ($r['status'] === 'rejected' ? 'failed' : ($r['status'] === 'cancelled' ? 'cancelled' : 'pending')), ucfirst($r['status'])) ?><?php if ($r['reviewer']): ?><div class="small muted"><?= e($r['reviewer']) ?></div><?php endif; ?></td>
                <td class="actions">
                    <?php $mgrPending = ($teamOn ?? false) && ($r['manager_status'] ?? null) === 'pending'; ?>
                    <?php if (($teamOn ?? false) && !empty($r['manager_status'])): ?>
                        <div class="small" style="margin-bottom:4px"><?= icon('users', 'icon icon-sm') ?>
                            <?php if ($r['manager_status'] === 'pending'): ?><span class="badge badge-amber">Team lead: pending</span>
                            <?php elseif ($r['manager_status'] === 'approved'): ?><span class="badge badge-green">Team lead ✓</span>
                            <?php else: ?><span class="badge badge-red">Team lead rejected</span><?php endif; ?>
                            <?php if (!empty($r['manager_name'])): ?><span class="muted"><?= e($r['manager_name']) ?></span><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($mgrPending): ?>
                        <span class="small muted">Waiting for the team lead — you can act once they approve.</span>
                    <?php elseif ($r['status'] === 'pending' && can('leave_requests.manage')): ?>
                        <?php if ($r['kind'] === 'correction'): ?>
                            <button class="btn btn-xs btn-success" type="button" data-open-dialog="fix-dialog" data-form-action="<?= e(url('/leave-requests/' . $r['id'] . '/approve')) ?>" data-fill-employee-name="<?= e($r['full_name']) ?>"><?= icon('check', 'icon icon-sm') ?> Approve…</button>
                        <?php else: ?>
                            <form class="inline-form" method="post" action="<?= e(url('/leave-requests/' . $r['id'] . '/approve')) ?>"><?= csrf_field() ?><button class="btn btn-xs btn-success" type="submit"><?= icon('check', 'icon icon-sm') ?> Approve</button></form>
                        <?php endif; ?>
                        <?php if ($r['kind'] === 'leave'): ?><button class="btn btn-xs" type="button" title="Paid, and does not use the 2-day monthly balance" data-open-dialog="exception-dialog" data-form-action="<?= e(url('/leave-requests/' . $r['id'] . '/approve')) ?>" data-fill-employee-name="<?= e($r['full_name']) ?>" data-fill-exception-reason="">Approve as exception</button><?php endif; ?>
                        <button class="btn btn-xs btn-danger" type="button" data-open-dialog="reject-dialog" data-form-action="<?= e(url('/leave-requests/' . $r['id'] . '/reject')) ?>" data-fill-employee-name="<?= e($r['full_name']) ?>">Reject</button>
                    <?php endif; ?>
                    <?php if (can('leave_requests.manage') && !$mgrPending && ($r['status'] !== 'approved' || $r['kind'] === 'remote_day')): ?>
                        <form class="inline-form" method="post" action="<?= e(url('/leave-requests/' . $r['id'] . '/delete')) ?>" data-confirm="Delete this request permanently? (Use for test or mistaken requests.)"><?= csrf_field() ?><button class="btn btn-xs" type="submit" title="Delete permanently"><?= icon('trash', 'icon icon-sm') ?></button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
<div class="alert alert-info mt-3"><?= icon('info') ?><div><b>Approve</b> writes Leave / Half Day Leave into attendance (paid from the balance, remainder unpaid). <b>Reject</b> marks past days without a sign-in as Absent; future days become Absent automatically if the employee doesn't sign in. A rejected late notice turns that day's late sign-in into Half Day Absent. <b>Approve as exception</b> makes the leave paid <i>without</i> using the monthly balance (bad weather, personal matter, extra leave), with a reason.</div></div>
<dialog class="modal" id="exception-dialog">
    <form method="post" action="">
        <?= csrf_field() ?>
        <input type="hidden" name="as_exception" value="1">
        <div class="modal-head"><h2>Approve as exception — <span data-text="employee_name"></span></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <p class="small muted" style="margin-top:0">The leave is <b>paid</b> and does <b>not</b> use the employee's monthly paid-leave balance. Use it for exceptional cases, such as more than 2 leaves needed this month, bad weather or a personal matter.</p>
            <div class="field"><label for="exception_reason">Reason (shown to the employee and on the attendance record)</label>
                <input id="exception_reason" name="exception_reason" required maxlength="200" list="exception-reasons-req" placeholder="e.g. Bad weather">
                <datalist id="exception-reasons-req"><option value="Bad weather"><option value="Personal matter"><option value="Family emergency"><option value="Extra leave approved by management"><option value="Medical — beyond monthly balance"></datalist></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-success" type="submit">Approve as exception</button></div>
    </form>
</dialog>
<dialog class="modal" id="fix-dialog">
    <form method="post" action="">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Approve fix — <span data-text="employee_name"></span></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <p class="small muted" style="margin-top:0">The corrected sign-in / sign-out times are saved. Choose what the day should count as — your choice is applied as-is, so an accepted fix is never pushed back to Half Day Absent.</p>
            <div class="field"><label for="correction_status">Mark the day as</label>
                <select id="correction_status" name="correction_status">
                    <option value="present" selected>Present (full day)</option>
                    <option value="half_day_leave">Half Day Leave (paid half from balance)</option>
                    <option value="half_day_absent">Half Day Absent (deduct half)</option>
                    <option value="auto">Decide from the times (late = half day, left early = half day)</option>
                </select></div>
            <div class="field"><label for="fix_note">Note to the employee (optional)</label><textarea id="fix_note" name="note" maxlength="500" rows="2"></textarea></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-success" type="submit">Approve fix</button></div>
    </form>
</dialog>
<dialog class="modal" id="reject-dialog">
    <form method="post" action="">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Reject request — <span data-text="employee_name"></span></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body"><div class="field"><label for="note">Reason (shown to the employee)</label><textarea id="note" name="note" maxlength="500" rows="3"></textarea></div></div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-danger" type="submit">Reject</button></div>
    </form>
</dialog>
