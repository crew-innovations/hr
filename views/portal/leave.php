<?php
$typeHints = [];
foreach ($types as $t) {
    $typeHints[$t['id']] = $t['min_notice_hours'] !== null
        ? 'Request at least ' . (int) $t['min_notice_hours'] . ' hours before the working day starts (' . $workStart . ').'
        : 'Can be requested any time' . ((int) $t['backdate_days'] > 0 ? ', up to ' . (int) $t['backdate_days'] . ' days back.' : '.');
}
$tomorrow = date('Y-m-d', strtotime('+1 day'));
?>
<div class="tiles">
    <div class="tile"><div class="t-label">Paid leave left</div><div class="t-value" style="color:var(--primary)"><?= e(days($leave['remaining'])) ?></div><div class="t-sub">of <?= e(days($leave['available'])) ?> this month</div></div>
    <div class="tile"><div class="t-label">Used / unpaid</div><div class="t-value"><?= e(days($leave['used'])) ?> <span class="small muted">/ <?= e(days($leave['unpaid'])) ?></span></div><div class="t-sub">this month</div></div>
</div>

<div class="card mt-3">
    <nav class="tabs" style="padding:0 8px">
        <a href="<?= e(url('/portal/leave?tab=apply')) ?>" class="<?= $tab === 'apply' ? 'active' : '' ?>">Request leave</a>
        <a href="<?= e(url('/portal/leave?tab=late')) ?>" class="<?= $tab === 'late' ? 'active' : '' ?>">I'll be late</a>
        <a href="<?= e(url('/portal/leave?tab=early')) ?>" class="<?= $tab === 'early' ? 'active' : '' ?>">Leave early</a>
        <a href="<?= e(url('/portal/leave?tab=fix')) ?>" class="<?= $tab === 'fix' ? 'active' : '' ?>">Fix attendance</a>
        <?php if (!empty($remoteAllowed)): ?><a href="<?= e(url('/portal/leave?tab=remote')) ?>" class="<?= $tab === 'remote' ? 'active' : '' ?>">Work from home</a><?php endif; ?>
        <a href="<?= e(url('/portal/leave?tab=history')) ?>" class="<?= $tab === 'history' ? 'active' : '' ?>">My requests</a>
    </nav>

    <?php if (!$enabled && $tab !== 'history'): ?>
        <div class="card-body muted">Leave requests are turned off. Please contact HR.</div>
    <?php elseif ($tab === 'apply'): ?>
        <form method="post" action="<?= e(url('/portal/leave')) ?>" class="card-body">
            <?= csrf_field() ?>
            <div class="field"><label for="leave_type_id">Leave type</label>
                <select id="leave_type_id" name="leave_type_id" required data-hints='<?= e(json_encode($typeHints)) ?>'>
                    <?php foreach ($types as $t): ?><option value="<?= (int) $t['id'] ?>"<?= selected($t['id'], old('leave_type_id')) ?>><?= e($t['name']) ?><?= $t['uses_balance'] ? '' : ' (unpaid)' ?></option><?php endforeach; ?>
                </select>
                <div class="help" data-type-hint><?= e($typeHints[$types[0]['id'] ?? 0] ?? '') ?></div><?= error_for('leave_type_id') ?></div>
            <div class="field"><label>Duration</label>
                <div class="seg"><label><input type="radio" name="day_part" value="full" <?= old('day_part', 'full') === 'full' ? 'checked' : '' ?>>Full day(s)</label><label><input type="radio" name="day_part" value="half" <?= old('day_part') === 'half' ? 'checked' : '' ?>>Half day</label></div></div>
            <div class="form-grid">
                <div class="field"><label for="start_date">From</label><input type="date" id="start_date" name="start_date" required value="<?= e(old('start_date', $tomorrow)) ?>" class="<?= has_error('start_date') ?>"></div>
                <div class="field" data-show-when="day_part=full"><label for="end_date">To</label><input type="date" id="end_date" name="end_date" value="<?= e(old('end_date', $tomorrow)) ?>" class="<?= has_error('end_date') ?>"></div>
            </div>
            <?= error_for('start_date') ?><?= error_for('end_date') ?>
            <div class="field mt-2"><label for="reason">Reason</label><textarea id="reason" name="reason" rows="3" required maxlength="1000" class="<?= has_error('reason') ?>"><?= e(old('reason')) ?></textarea><?= error_for('reason') ?></div>
            <p class="help">Paid leave comes from your monthly balance; anything beyond it is unpaid. Weekends and holidays are not counted.</p>
            <button class="btn btn-primary btn-block" type="submit"><?= icon('send', 'icon icon-sm') ?> Send request</button>
        </form>
    <?php elseif ($tab === 'late'): ?>
        <form method="post" action="<?= e(url('/portal/leave/late')) ?>" class="card-body">
            <?= csrf_field() ?>
            <p class="text-2">Running late? Tell HR <b>before <?= e(date('h:i A', strtotime($workStart))) ?></b>. A late sign-in on that day then counts as a <b>paid half day</b> (Half Day Leave from your balance) instead of Half Day Absent.</p>
            <div class="form-grid">
                <div class="field"><label for="date">Date</label><input type="date" id="date" name="date" required value="<?= e(old('date', date('H:i') < $workStart ? date('Y-m-d') : $tomorrow)) ?>" class="<?= has_error('date') ?>"><?= error_for('date') ?></div>
                <div class="field"><label for="expected_arrival">Expected arrival</label><input type="time" id="expected_arrival" name="expected_arrival" required value="<?= e(old('expected_arrival', '11:00')) ?>"><?= error_for('expected_arrival') ?></div>
            </div>
            <div class="field"><label for="late_reason">Reason</label><textarea id="late_reason" name="reason" rows="3" required maxlength="1000"><?= e(old('reason')) ?></textarea><?= error_for('reason') ?></div>
            <button class="btn btn-primary btn-block" type="submit"><?= icon('send', 'icon icon-sm') ?> Notify HR</button>
        </form>
    <?php elseif ($tab === 'early'): ?>
        <form method="post" action="<?= e(url('/portal/leave/early')) ?>" class="card-body">
            <?= csrf_field() ?>
            <p class="text-2">Need to leave before <b><?= e(date('h:i A', strtotime($workEnd))) ?></b>? Ask HR here first. Only when HR <b>approves</b> can you sign out early and stay <b>Present</b>. Signing out early without approval counts as <b>Half Day Absent</b>.<?php if (!empty($saturdayHours)): ?> Saturday hours: <?= e($saturdayHours) ?>.<?php endif; ?></p>
            <div class="form-grid">
                <div class="field"><label for="early_date">Date</label><input type="date" id="early_date" name="date" required value="<?= e(old('date', date('Y-m-d'))) ?>" class="<?= has_error('date') ?>"><?= error_for('date') ?></div>
                <div class="field"><label for="leave_at">I need to leave at</label><input type="time" id="leave_at" name="leave_at" required value="<?= e(old('leave_at', '16:00')) ?>" class="<?= has_error('leave_at') ?>"><?= error_for('leave_at') ?></div>
            </div>
            <div class="field"><label for="early_reason">Reason</label><textarea id="early_reason" name="reason" rows="3" required maxlength="1000" placeholder="e.g. Doctor's appointment at 5 PM"><?= e(old('reason')) ?></textarea><?= error_for('reason') ?></div>
            <button class="btn btn-primary btn-block" type="submit"><?= icon('send', 'icon icon-sm') ?> Ask HR</button>
        </form>
    <?php elseif ($tab === 'remote' && !empty($remoteAllowed)): ?>
        <form method="post" action="<?= e(url('/portal/leave/remote')) ?>" class="card-body">
            <?= csrf_field() ?>
            <p class="text-2">Need to work from home on a day? Ask HR here. When HR <b>approves</b>, open Crew on your <b>computer</b> (Google Chrome or Microsoft Edge) that day and use the <b>Time tracker</b>: share your entire screen and press Start work. Screenshots are taken at random moments and only active time counts (a full day needs <?= intdiv(App\Core\App::get(App\Services\TimeTrackerService::class)->fullDayMinutes(date('Y-m-d')), 60) ?> hours).</p>
            <div class="form-grid">
                <div class="field"><label for="remote_date">Date</label><input type="date" id="remote_date" name="date" required min="<?= e(date('Y-m-d')) ?>" value="<?= e(old('date', date('Y-m-d', strtotime('+1 day')))) ?>" class="<?= has_error('date') ?>"><?= error_for('date') ?></div>
            </div>
            <div class="field"><label for="remote_reason">Reason</label><textarea id="remote_reason" name="reason" rows="3" required maxlength="1000" placeholder="e.g. Waiting at home for a repair visit"><?= e(old('reason')) ?></textarea><?= error_for('reason') ?></div>
            <button class="btn btn-primary btn-block" type="submit"><?= icon('send', 'icon icon-sm') ?> Ask HR</button>
        </form>
    <?php elseif ($tab === 'fix'): ?>
        <form method="post" action="<?= e(url('/portal/leave/fix')) ?>" class="card-body" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <p class="text-2">Forgot to sign out, or could not sign in because of a phone problem? Tell HR the correct times. Nothing changes until HR <b>approves</b>; then the normal rules apply to those times (late after <?= e(date('h:i A', strtotime($workStart . ' +' . (int) App\Core\App::settings()->int('grace_minutes', 15) . ' minutes'))) ?>, leaving before the office ends counts as leaving early). You can ask for the last <?= (int) $fixDays ?> days.</p>
            <?php if ($fixRecord): ?><div class="alert alert-info" style="margin-bottom:12px">Recorded for <?= e(format_date($fixDate, 'D, d M')) ?>: <b><?= e(App\Models\AttendanceStatus::meta($fixRecord['status'])['label']) ?></b><?= $fixRecord['check_in'] ? ' · in ' . e(date('h:i A', strtotime($fixRecord['check_in']))) : '' ?><?= $fixRecord['check_out'] ? ' · out ' . e(date('h:i A', strtotime($fixRecord['check_out']))) : ' · no sign-out' ?></div><?php endif; ?>
            <div class="form-grid">
                <div class="field"><label for="fix_date">Date</label><input type="date" id="fix_date" name="date" required max="<?= e(date('Y-m-d')) ?>" min="<?= e(date('Y-m-d', strtotime('-' . (int) $fixDays . ' days'))) ?>" value="<?= e(old('date', $fixDate)) ?>" class="<?= has_error('date') ?>" data-reload-param="date"><?= error_for('date') ?></div>
                <div class="field"><label for="fix_in">I signed in at</label><input type="time" id="fix_in" name="check_in" value="<?= e(old('check_in', ($fixRecord['check_in'] ?? '') ? substr((string) $fixRecord['check_in'], 0, 5) : '')) ?>" class="<?= has_error('check_in') ?>"><?= error_for('check_in') ?><span class="help">Leave as it is if the sign-in was right.</span></div>
                <div class="field"><label for="fix_out">I signed out / left at</label><input type="time" id="fix_out" name="check_out" value="<?= e(old('check_out', ($fixRecord['check_out'] ?? '') ? substr((string) $fixRecord['check_out'], 0, 5) : '')) ?>" class="<?= has_error('check_out') ?>"><?= error_for('check_out') ?><?php if (!empty($nightShift)): ?><div class="help">Night shift: for the date you started, enter your <b>next-morning</b> sign-out time (e.g. 04:58 AM).</div><?php endif; ?></div>
            </div>
            <div class="field"><label for="fix_reason">What happened?</label><textarea id="fix_reason" name="reason" rows="3" required maxlength="1000" placeholder="e.g. I forgot to sign out, I left at 5:10 PM"><?= e(old('reason')) ?></textarea><?= error_for('reason') ?></div>
            <div class="field"><label for="fix_proof">Proof <span class="label-hint">(optional)</span></label><input type="file" id="fix_proof" name="proof" accept="image/jpeg,image/png,image/webp,application/pdf"><span class="help">A screenshot or photo that supports your request (image or PDF).</span><?= error_for('proof') ?></div>
            <button class="btn btn-primary btn-block" type="submit"><?= icon('send', 'icon icon-sm') ?> Send to HR</button>
        </form>
    <?php else: ?>
        <?php if (!$requests): ?><div class="card-body muted">No requests yet.</div><?php endif; ?>
        <?php foreach ($requests as $r): ?>
            <div class="list-item">
                <span class="li-main">
                    <span class="li-title"><?= e(match ($r['kind']) { 'late_arrival' => 'Late arrival · ~' . substr((string) $r['expected_arrival'], 0, 5), 'early_leave' => 'Leave early · ' . substr((string) $r['leave_at'], 0, 5), 'remote_day' => 'Work from home', 'correction' => 'Fix attendance · ' . trim(($r['corr_check_in'] ? 'in ' . substr((string) $r['corr_check_in'], 0, 5) : '') . ' ' . ($r['corr_check_out'] ? 'out ' . substr((string) $r['corr_check_out'], 0, 5) : '')), default => ($r['leave_type_name'] ?? 'Leave') . ' · ' . days($r['working_days']) . ' day' }) ?></span>
                    <span class="li-sub"><?= e(format_date($r['start_date'], 'D, d M')) ?><?= $r['end_date'] !== $r['start_date'] ? ' – ' . e(format_date($r['end_date'], 'D, d M')) : '' ?> · <?= e(mb_strimwidth($r['reason'], 0, 70, '…')) ?>
                        <?php if ($r['review_note']): ?><br>HR: <?= e($r['review_note']) ?><?php endif; ?></span>
                </span>
                <?= status_badge($r['status'] === 'approved' ? 'completed' : ($r['status'] === 'rejected' ? 'failed' : ($r['status'] === 'cancelled' ? 'cancelled' : 'pending')), ucfirst($r['status'])) ?>
                <?php if ($r['status'] === 'pending'): ?><form method="post" action="<?= e(url('/portal/leave/' . $r['id'] . '/cancel')) ?>" data-confirm="Cancel this request?"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Cancel</button></form><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($history): ?>
            <div class="card-head" style="border-top:1px solid var(--border)"><h2>Leave taken</h2></div>
            <?php foreach (array_slice($history, 0, 20) as $h): ?>
                <div class="list-item"><span class="li-main"><span class="li-title"><?= e(format_date($h['attendance_date'], 'D, d M Y')) ?> · <?= e($h['leave_type'] ?? 'Unpaid Leave') ?></span><span class="li-sub"><?= $h['status'] === 'half_day_leave' ? 'Half day' : 'Full day' ?></span></span>
                    <?= (float) $h['paid_leave_days'] > 0 ? '<span class="badge badge-green">' . e(days($h['paid_leave_days'])) . ' paid</span>' : '' ?> <?= (float) $h['unpaid_days'] > 0 ? '<span class="badge badge-red">' . e(days($h['unpaid_days'])) . ' unpaid</span>' : '' ?></div>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
