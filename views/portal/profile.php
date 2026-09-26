<?php $e = $employee; ?>
<div class="page-head"><div><h1>My profile</h1><p>Contact HR to correct any details.</p></div></div>
<div class="card"><div class="card-body grid grid-2">
    <dl class="dl"><dt>Name</dt><dd><?= e($e['full_name']) ?></dd><dt>Employee ID</dt><dd><?= e($e['employee_code']) ?></dd><dt>Email</dt><dd><?= e($e['email'] ?? '—') ?></dd><dt>Phone</dt><dd><?= e($e['phone'] ?? '—') ?></dd><dt>Address</dt><dd><?= e($e['address'] ?? '—') ?></dd></dl>
    <dl class="dl"><dt>Department</dt><dd><?= e($e['department'] ?? '—') ?></dd><dt>Designation</dt><dd><?= e($e['designation'] ?? '—') ?></dd><dt>Joined</dt><dd><?= format_date($e['joining_date']) ?></dd><dt>Bank</dt><dd><?= e($e['bank_name'] ?? '—') ?></dd>
        <dt>Account</dt><dd><?= $e['iban'] || $e['account_number'] ? '•••• ' . e(substr((string) ($e['iban'] ?: $e['account_number']), -4)) : '—' ?></dd></dl>
</div></div>
