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
        <h1><?= $isNew ? 'Add employee' : 'Edit ' . e($employee['full_name']) ?></h1>
    </div>
</div>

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
            <div class="field"><label for="photo">Profile photo <span class="label-hint">(JPG/PNG/WEBP, max 2 MB)</span></label><input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" class="<?= has_error('photo') ?>"><?= error_for('photo') ?></div>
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
            <?= $field('designation', 'Designation') ?>
            <?= $select('employment_type', 'Employment type', ['full_time' => 'Full time', 'part_time' => 'Part time', 'contract' => 'Contract', 'intern' => 'Intern', 'probation' => 'Probation']) ?>
            <?= $select('status', 'Status', ['active' => 'Active', 'inactive' => 'Inactive', 'resigned' => 'Resigned', 'terminated' => 'Terminated']) ?>
            <?= $field('exit_date', 'Exit date (if left)', 'date') ?>
        </div>
    </div>

    <?php if ($isNew && can('employees.salary')): ?>
    <div class="form-section">
        <div class="form-section-title">Salary</div>
        <div class="form-section-desc">Monthly amounts in <?= e(setting('currency', 'PKR')) ?>. Later changes are kept as salary history.</div>
        <div class="form-grid-3">
            <?php foreach (['basic_salary' => 'Basic salary *', 'allowances' => 'Allowances', 'bonus' => 'Bonus (monthly)', 'commission' => 'Commission (monthly)', 'other_earnings' => 'Other earnings'] as $k => $label): ?>
                <div class="field"><label for="<?= $k ?>"><?= e($label) ?></label><div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input type="text" inputmode="decimal" id="<?= $k ?>" name="<?= $k ?>" value="<?= e(old($k, $k === 'basic_salary' ? '' : '0')) ?>" class="<?= has_error($k) ?>"></div><?= error_for($k) ?></div>
            <?php endforeach; ?>
            <?= $field('salary_effective_from', 'Effective from', 'date', ['placeholder' => 'Joining date']) ?>
        </div>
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
            <?= $select('attendance_provider', 'Attendance source', ['web' => 'Portal sign-in (office Wi-Fi + selfie)', 'manual' => 'Manual entry by HR', 'csv' => 'CSV / Excel import', 'biometric' => 'Biometric device']) ?>
            <?= $field('biometric_id', 'Biometric employee ID', 'text', ['placeholder' => 'ID enrolled on the device, e.g. 102']) ?>
            <?= $select('biometric_device_id', 'Biometric device', array_column($devices, 'name', 'id'), true) ?>
            <?= $field('slack_user_id', 'Slack member ID (optional)', 'text', ['placeholder' => 'e.g. U04ABC123 — for “you are late” DMs']) ?>
            <div class="field span-3"><label for="notes">Internal notes</label><textarea id="notes" name="notes" rows="3"><?= e($v('notes')) ?></textarea></div>
        </div>
    </div>

    <?php if ($isNew && can('employees.edit')): ?>
    <div class="form-section">
        <label class="check"><input type="checkbox" name="send_invite" value="1"<?= checked(old('send_invite', setting('invite_new_employees', '1'))) ?>> <span><b>Create a portal login and email an invitation</b> — the employee sets a password, then completes their profile (documents, photo, live selfie).</span></label>
        <div class="help" style="margin-left:25px">Requires an email address. You only need to fill in name, email, joining date, role and salary — the employee adds the rest.</div>
    </div>
    <?php endif; ?>
    <div class="form-actions">
        <a class="btn" href="<?= e(url($isNew ? '/employees' : '/employees/' . $employee['id'])) ?>">Cancel</a>
        <button class="btn btn-primary" type="submit"><?= $isNew ? 'Create employee' : 'Save changes' ?></button>
    </div>
</form>
