<?php
/** "Add attendance manually" dialog (HR). Open with data-open-dialog="manual-dialog" and data-fill-* attributes. */
use App\Models\AttendanceStatus;
$employees = $employees ?? \App\Controllers\AttendanceController::manualEmployees();
$fixedEmployee = $fixedEmployee ?? null;
?>
<dialog class="modal" id="manual-dialog">
    <form method="post" action="<?= e(url('/attendance/manual')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Add attendance manually</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <p class="small muted" style="margin-top:0">Use this when an employee could not sign in or out from the app (phone, camera or Wi-Fi problem, forgot to sign out). The entry is logged with your name and reason, and the employee is notified.</p>
            <?php if ($fixedEmployee): ?>
                <input type="hidden" name="employee_id" value="<?= (int) $fixedEmployee['id'] ?>">
                <div class="field"><label>Employee</label><div class="strong"><?= e($fixedEmployee['full_name']) ?></div></div>
            <?php else: ?>
                <div class="field"><label for="mn_employee">Employee</label><select id="mn_employee" name="employee_id" required><option value="">Choose…</option>
                    <?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e($emp['full_name'] . ' (' . $emp['employee_code'] . ')') ?></option><?php endforeach; ?></select></div>
            <?php endif; ?>
            <div class="form-grid-3">
                <div class="field"><label for="mn_date">Date</label><input type="date" id="mn_date" name="date" required max="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d')) ?>"></div>
                <div class="field"><label for="mn_in">Sign-in time</label><input type="time" id="mn_in" name="check_in"></div>
                <div class="field"><label for="mn_out">Sign-out time</label><input type="time" id="mn_out" name="check_out"></div>
            </div>
            <div class="field"><label for="mn_status">Attendance</label>
                <select id="mn_status" name="status" required>
                    <option value="auto">Automatic — same rules as the app</option>
                    <?php foreach (AttendanceStatus::ALL as $st => $m): ?><option value="<?= $st ?>"><?= e($m['code'] . ' — ' . $m['label']) ?></option><?php endforeach; ?>
                </select>
                <div class="help">Automatic: on time = Present, late = Half Day Absent (paid half day if a late notice was sent). Choose a status yourself to override the late rule, e.g. <b>Present</b> if the employee was on time but the app failed.</div></div>
            <div class="field"><label for="mn_reason">Reason</label><input id="mn_reason" name="reason" required maxlength="255" placeholder="e.g. Phone camera not working — confirmed arrival at reception"></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save attendance</button></div>
    </form>
</dialog>
