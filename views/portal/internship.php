<?php /** Unpaid interns see this instead of payslips. @var array $employee */ ?>
<div class="card">
    <div class="card-body">
        <div class="list-item" style="padding:0 0 12px"><span class="stat-icon tone-green"><?= icon('briefcase') ?></span>
            <span class="li-main"><span class="li-title">Unpaid internship</span><span class="li-sub">Your internship is unpaid, so there are no salary slips.</span></span></div>
        <dl class="dl" style="grid-template-columns:140px 1fr">
            <dt>Started on</dt><dd><?= e(format_date($employee['joining_date'])) ?></dd>
            <?php if (!empty($employee['exit_date'])): ?><dt>Ends on</dt><dd><?= e(format_date($employee['exit_date'])) ?></dd><?php endif; ?>
            <dt>Department</dt><dd><?= e($employee['department'] ?? '—') ?></dd>
            <dt>Role</dt><dd><?= e($employee['designation'] ?: 'Intern') ?></dd>
        </dl>
    </div>
</div>
<h2 class="section">Your record</h2>
<div class="card">
    <a class="list-item" href="<?= e(url('/portal/attendance')) ?>"><span class="stat-icon tone-blue"><?= icon('calendar-check') ?></span><span class="li-main"><span class="li-title">My Attendance</span><span class="li-sub">Your days present during the internship</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a>
    <a class="list-item" href="<?= e(url('/portal/profile')) ?>"><span class="stat-icon tone-purple"><?= icon('user') ?></span><span class="li-main"><span class="li-title">My Profile</span><span class="li-sub">Your details and documents</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a>
</div>
<p class="small muted mt-1">Need an internship letter or certificate? Ask HR.</p>
