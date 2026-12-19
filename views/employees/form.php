<?php
$isNew = empty($employee['id']);
$v = fn (string $k, $default = '') => old($k, $employee[$k] ?? $default);
$action = $isNew ? url('/employees') : url('/employees/' . $employee['id']);
$field = function (string $name, string $label, string $type = 'text', array $attrs = []) use ($v): string {
    $extra = '';
    foreach ($attrs as $k => $val) {
        $extra .= ' ' . $k . '="' . e($val) . '"';
    }
    return '<div class="field"><label for="' . $name . '">' . e($label) . '</label><input type="' . $type . '" id="' . $name . '" name="' . $name . '" value="' . e($v($name)) . '" class="' . has_error($name) . '"' . $extra . '>' . error_for($name) . '</div>';
};
$select = function (string $name, string $label, array $options, bool $blank = false) use ($v): string {
    $html = '<div class="field"><label for="' . $name . '">' . e($label) . '</label><select id="' . $name . '" name="' . $name . '" class="' . has_error($name) . '">';
    if ($blank) {
        $html .= '<option value="">— Select —</option>';
    }
    foreach ($options as $value => $text) {
        $html .= '<option value="' . e($value) . '"' . selected($value, $v($name)) . '>' . e($text) . '</option>';
    }
    return $html . '</select>' . error_for($name) . '</div>';
};
?>
<div class="page-head">
    <div>
        <div class="breadcrumb"><a href="<?= e(url('/employees')) ?>">Employees</a> / <?= $isNew ? 'New' : e($employee['full_name']) ?></div>
        <h1><?= $isNew ? 'Add employee' : (empty($employee['joining_date']) ? 'Employment details — ' : 'Edit ') . e($employee['full_name']) ?></h1>
    </div>
</div>
<?php if (!$isNew && empty($employee['joining_date'])): ?>
    <div class="alert alert-info"><?= icon('info') ?><div><b>Last step of onboarding.</b> Fill in the <b>joining date</b>, department, designation, employment type<?= can('employees.salary') ? ' and <b>salary</b>' : '' ?>, then save. The employee's app unlocks as soon as the joining date is saved.</div></div>
<?php endif; ?>

<form class="card" method="post" action="<?= e($action) ?>" enctype="multipart/form-data" novalidate>
    <?= csrf_field() ?>
    <div class="form-section">
        <div class="form-section-title">Personal information</div>
        <div class="form-section-desc">Basic identity and contact details.</div>
        <div class="form-grid-3">
            <?= $field('full_name', 'Full name *', 'text', ['required' => 'required', 'maxlength' => 150]) ?>
            <?= $field('father_name', "Father's name") ?>
            <?= $field('employee_code', 'Employee ID', 'text', ['maxlength' => 30, 'placeholder' => 'Auto-generated if empty']) ?>
            <?= $field('date_of_birth', 'Date of birth', 'date') ?>
            <?= $field('cnic', 'CNIC / National ID', 'text', ['placeholder' => '35202-1234567-1']) ?>
            <?= $select('gender', 'Gender', ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'], true) ?>
            <?= $field('phone', 'Phone', 'tel') ?>
            <?= $field('email', 'Email (payslips are sent here)', 'email') ?>
            <?php if (!empty($employee['id']) && !empty($employee['photo_path'])): ?>
            <div class="field"><label for="photo">Profile photo</label>
                <div class="photo-current"><img src="<?= e(url('/employees/' . (int) $employee['id'] . '/photo')) ?>" alt="">
                    <div class="small"><b>Added by the employee</b> — nothing to do here.<br><span class="muted">Only choose a file to replace it:</span>
                        <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" data-resize="1024" class="mt-1 <?= has_error('photo') ?>"></div></div><?= error_for('photo') ?></div>
            <?php else: ?>
            <div class="field"><label for="photo">Profile photo <span class="label-hint">(optional — the employee adds it in the app)</span></label><input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" data-resize="1024" class="<?= has_error('photo') ?>"><?= error_for('photo') ?></div>
            <?php endif; ?>
            <div class="field span-3"><label for="address">Address</label><input type="text" id="address" name="address" value="<?= e($v('address')) ?>" maxlength="500"></div>
            <?= $field('emergency_contact_name', 'Emergency contact name') ?>
            <?= $field('emergency_contact_phone', 'Emergency contact phone', 'tel') ?>
            <?= $field('emergency_contact_relation', 'Relation') ?>
        </div>
    </div>

    <div class="form-section">
        <div class="form-section-title">Employment</div>
        <div class="form-section-desc">Role, department and status.</div>
        <div class="form-grid-3">
            <?= $field('joining_date', 'Joining date *', 'date', ['required' => 'required']) ?>
            <?= $select('department_id', 'Department', array_column($departments, 'name', 'id'), true) ?>
            <?php
            $meId = (int) ($employee['id'] ?? 0);
            $managerOpts = [];
            foreach (App\Core\App::db()->fetchAll("SELECT id, full_name, employee_code FROM employees WHERE deleted_at IS NULL AND status = 'active'" . ($meId ? ' AND id <> ' . $meId : '') . ' ORDER BY full_name') as $m) {
                $managerOpts[(string) $m['id']] = $m['full_name'] . ' (' . $m['employee_code'] . ')';
            } ?>
            <div class="field"><label for="manager_id">Reports to (team lead)</label>
                <select id="manager_id" name="manager_id"><option value="">— None —</option>
                    <?php foreach ($managerOpts as $mv => $ml): ?><option value="<?= e($mv) ?>"<?= (string) $v('manager_id') === (string) $mv ? ' selected' : '' ?>><?= e($ml) ?></option><?php endforeach; ?>
                </select>
                <div class="help">Only used when team-lead approval is on (Settings → Portal). This person approves the employee's leave &amp; early-go requests before HR.</div></div>
            <?= $field('designation', 'Designation') ?>
            <?= $select('employment_type', 'Employment type', ['full_time' => 'Full time', 'part_time' => 'Part time', 'contract' => 'Contract', 'intern' => 'Paid intern', 'intern_unpaid' => 'Unpaid intern', 'probation' => 'Probation']) ?>
            <?= $select('status', 'Status', ['active' => 'Active', 'inactive' => 'Inactive', 'resigned' => 'Resigned', 'terminated' => 'Terminated']) ?>
            <?= $field('exit_date', 'Exit date (if left)', 'date') ?>
        </div>
    </div>

    <?php if (($isNew || !empty($needsSalary)) && can('employees.salary')): ?>
    <div class="form-section">
        <div class="form-section-title">Salary</div>
        <div class="form-section-desc">Monthly amounts in <?= e(setting('currency', 'PKR')) ?>. Later changes are kept as salary history.</div>
        <div class="form-grid-3">
            <?php foreach (['basic_salary' => 'Basic salary *', 'bonus' => 'Bonus (monthly)', 'commission' => 'Commission (monthly)', 'other_earnings' => 'Other fixed earnings'] as $k => $label): ?>
                <div class="field"><label for="<?= $k ?>"><?= e($label) ?></label><div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input type="text" inputmode="decimal" id="<?= $k ?>" name="<?= $k ?>" value="<?= e(old($k, $k === 'basic_salary' ? '' : '0')) ?>" class="<?= has_error($k) ?>"></div><?= error_for($k) ?></div>
            <?php endforeach; ?>
            <?= $field('salary_effective_from', 'Effective from', 'date', ['placeholder' => 'Joining date']) ?>
        </div>
        <?= \App\Core\View::partial('partials/allowance_rows', ['types' => $allowanceTypes ?? [], 'lines' => []]) ?>
    </div>
    <?php endif; ?>

    <div class="form-section">
        <div class="form-section-title">Payment details</div>
        <div class="form-section-desc">Shown on payslips (account numbers are masked).</div>
        <div class="form-grid-3">
            <?= $select('payment_method', 'Payment method', ['bank_transfer' => 'Bank Transfer', 'cash' => 'Cash', 'other' => 'Other']) ?>
            <?= $field('bank_name', 'Bank name') ?>
            <?= $field('account_title', 'Account title') ?>
            <?= $field('account_number', 'Account number') ?>
            <?= $field('iban', 'IBAN', 'text', ['maxlength' => 40]) ?>
        </div>
    </div>

    <div class="form-section">
        <div class="form-section-title">Attendance integration</div>
        <div class="form-section-desc">Map the employee to a biometric device for automatic attendance (optional).</div>
        <div class="form-grid-3">
            <?= $select('attendance_provider', 'Attendance source', ['web' => 'Portal sign-in (office Wi-Fi + selfie)', 'remote' => 'Remote (time tracker on PC)', 'manual' => 'Manual entry by HR', 'csv' => 'CSV / Excel import', 'biometric' => 'Biometric device']) ?>
            <?php $shiftOpts = ['' => 'Company default hours']; foreach (App\Core\App::get(App\Services\ShiftService::class)->all(true) as $sh) { $shiftOpts[(string) $sh['id']] = $sh['name'] . ' (' . App\Core\App::get(App\Services\ShiftService::class)->label($sh) . ')'; } ?>
            <div class="field"><label for="shift_id">Work shift</label><select id="shift_id" name="shift_id"><?php foreach ($shiftOpts as $sv => $sl): ?><option value="<?= e($sv) ?>"<?= (string) old('shift_id', $e['shift_id'] ?? '') === (string) $sv ? ' selected' : '' ?>><?= e($sl) ?></option><?php endforeach; ?></select><div class="help">Custom hours, weekly-off and (for remote) required hours. Manage under <a href="<?= e(url('/shifts')) ?>">Shifts</a>.</div></div>
            <?= $field('biometric_id', 'Biometric employee ID', 'text', ['placeholder' => 'ID enrolled on the device, e.g. 102']) ?>
            <?= $select('biometric_device_id', 'Biometric device', array_column($devices, 'name', 'id'), true) ?>
            <?= $field('slack_user_id', 'Slack member ID (optional)', 'text', ['placeholder' => 'e.g. U04ABC123 — for “you are late” DMs']) ?>
            <div class="field"><label for="monthly_paid_leave">Paid leave per month</label><input type="number" id="monthly_paid_leave" name="monthly_paid_leave" value="<?= e($v('monthly_paid_leave')) ?>" step="0.5" min="0" max="31" class="<?= has_error('monthly_paid_leave') ?>" placeholder="Company default"><?= error_for('monthly_paid_leave') ?><div class="help">Leave empty to use the company default (<?= e(setting('monthly_paid_leave', '2')) ?>/month). Set e.g. <b>1</b> to give this employee only one paid leave a month. Applies from the next month's allocation.</div></div>
            <div class="field span-3"><label for="allowed_distractions">Apps this person may use (not flagged, not recorded)</label><input type="text" id="allowed_distractions" name="allowed_distractions" value="<?= e($v('allowed_distractions')) ?>" class="<?= has_error('allowed_distractions') ?>" placeholder="e.g. whatsapp — comma separated"><?= error_for('allowed_distractions') ?><div class="help">Remote time-tracker only. Words here are never counted as a distraction for this employee (no idle time, <b>and no screen clip</b>). Leave empty for the normal rules.</div></div>
            <div class="field span-3"><label for="active_apps">Apps that count as work — but still recorded</label><input type="text" id="active_apps" name="active_apps" value="<?= e($v('active_apps')) ?>" class="<?= has_error('active_apps') ?>" placeholder="e.g. whatsapp — comma separated"><?= error_for('active_apps') ?><div class="help">Remote time-tracker only. Time on these apps counts as <b>active work</b> (not idle), even with no keyboard/mouse — but the screen clip <b>keeps recording</b>. Example: a support agent on WhatsApp — type <b>whatsapp</b> here (and keep WhatsApp in Settings → Remote work distraction words so it still records).</div></div>
            <div class="field span-3"><label for="notes">Internal notes</label><textarea id="notes" name="notes" rows="3"><?= e($v('notes')) ?></textarea></div>
        </div>
    </div>

    <?php if (App\Core\App::settings()->bool('srm_enabled')): ?>
    <div class="form-section">
        <div class="form-section-title">Sales system (SRM) access</div>
        <div class="form-section-desc">For business developers who use the Crew SRM. They sign in to the SRM with the <b>same email and password</b> as HR, and their office hours (the Work shift above, else company hours) set their SRM target deadline.</div>
        <div class="form-grid-3">
            <div class="field"><label class="check"><input type="checkbox" name="srm_access" value="1"<?= checked($v('srm_access')) ?>> <span><b>SRM person</b> — give this employee SRM access</span></label></div>
            <?= $select('srm_role', 'SRM role', ['TEAM_MEMBER' => 'Team member', 'ADMIN' => 'Admin']) ?>
            <?= $field('srm_email', 'SRM email (if different)', 'email', ['placeholder' => 'leave blank = same as HR login email']) ?>
            <div class="field span-3"><div class="help">Use <b>SRM email</b> only when this person's SRM account uses a different address (e.g. a Gmail for Google Sheets) — pick their existing SRM account from <a href="<?= e(url('/settings/srm')) ?>">Settings → SRM integration</a> ("SRM accounts with no HR employee") and enter that email here so no duplicate account is made. Never set the SRM Super Admin here — that account stays managed inside the SRM.</div></div>
        </div>
    </div>
    <?php endif; ?>

    <div class="form-section">
        <div class="form-section-title">Reimbursements (out-of-pocket)</div>
        <div class="form-section-desc">Lets this employee log money they spend from their own pocket for the company (tea, food for the team, small supplies). Each entry goes to HR for approval; once approved it shows as what the company owes them until HR marks it paid.</div>
        <div class="field"><label class="check"><input type="checkbox" name="reimbursement_access" value="1"<?= checked($v('reimbursement_access')) ?>> <span><b>Allow reimbursements</b> — this employee can add out-of-pocket expenses in the app</span></label></div>
    </div>

    <?php if ($isNew && can('employees.edit')): ?>
    <div class="form-section">
        <label class="check"><input type="checkbox" name="send_invite" value="1"<?= checked(old('send_invite')) ?>> <span><b>Also create an employee login</b> and email a temporary password (the employee then completes their profile).</span></label>
    </div>
    <?php endif; ?>
    <div class="form-actions">
        <a class="btn" href="<?= e(url($isNew ? '/employees' : '/employees/' . $employee['id'])) ?>">Cancel</a>
        <button class="btn btn-primary" type="submit"><?= $isNew ? 'Create employee' : 'Save changes' ?></button>
    </div>
</form>
