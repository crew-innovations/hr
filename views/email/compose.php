<?php $locked = true; ?>
<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/payslips', ['period' => $run['period']])) ?>">Payslips</a> / Send</div><h1>Send payslips — <?= e(period_label($run['period'])) ?></h1>
        <p>Each employee receives their own payslip PDF as an attachment. Emails are sent in small batches.</p></div>
    <div class="page-actions"><form method="get" action="<?= e(url('/payslips/send')) ?>"><select name="period" data-autosubmit aria-label="Payroll month"><?php foreach ($runs as $r): ?><option value="<?= e($r['period']) ?>"<?= selected($r['period'], $run['period']) ?>><?= e(period_label($r['period'])) ?></option><?php endforeach; ?></select></form></div>
</div>
<?php if (!$mailReady): ?><div class="alert alert-warning"><?= icon('alert') ?><div>Email is not configured yet. <?php if (can('settings.manage')): ?><a href="<?= e(url('/settings/email')) ?>">Configure SMTP</a> before sending.<?php else: ?>Ask an administrator to configure SMTP.<?php endif; ?></div></div><?php endif; ?>
<?php if ($mailDriver === 'log'): ?><div class="alert alert-info"><?= icon('info') ?><div>Mail transport is set to <b>Log only</b> — messages are written to the application log and NOT delivered.</div></div><?php endif; ?>

<form method="post" action="<?= e(url('/payslips/send')) ?>">
    <?= csrf_field() ?><input type="hidden" name="run_id" value="<?= (int) $run['id'] ?>">
    <div class="grid grid-main">
        <div class="card">
            <div class="card-head"><h2>Send to</h2></div>
            <div class="card-body">
                <div class="grid grid-2" style="gap:10px">
                    <?php foreach (['employee' => ['Specific employee', 'One payslip'], 'selected' => ['Selected employees', 'Pick from the list'], 'department' => ['Department', 'Everyone in a department'], 'all' => ['Entire company', 'All finalized payslips (' . count($items) . ')']] as $k => [$l, $d]): ?>
                        <label class="card" style="padding:12px 14px;cursor:pointer;margin:0"><span class="check"><input type="radio" name="scope" value="<?= $k ?>" <?= ($preselect ? 'employee' : 'all') === $k ? 'checked' : '' ?>> <?= e($l) ?></span><span class="small muted" style="display:block;margin-left:25px;font-weight:400"><?= e($d) ?></span></label>
                    <?php endforeach; ?>
                </div>
                <div class="field mt-3" data-show-when="scope=employee"><label for="item_id">Employee</label><select id="item_id" name="item_id">
                    <?php foreach ($items as $i): ?><option value="<?= (int) $i['id'] ?>"<?= selected($i['id'], $preselect) ?>><?= e($i['employee_name'] . ' — ' . ($i['employee_email'] ?: 'no email')) ?></option><?php endforeach; ?></select></div>
                <div class="field mt-3" data-show-when="scope=department"><label for="department">Department</label><select id="department" name="department">
                    <?php foreach ($departments as $d): ?><option value="<?= e($d) ?>"><?= e($d) ?></option><?php endforeach; ?></select></div>
                <div class="mt-3" data-show-when="scope=selected">
                    <div class="table-wrap" style="max-height:320px;border:1px solid var(--border);border-radius:8px"><table class="table table-compact">
                        <thead><tr><th class="check-col"><input type="checkbox" data-check-all="item_ids[]" aria-label="Select all"></th><th>Employee</th><th>Email</th><th>Status</th></tr></thead>
                        <tbody><?php foreach ($items as $i): ?><tr><td><input type="checkbox" name="item_ids[]" value="<?= (int) $i['id'] ?>" <?= $i['employee_email'] ? '' : 'disabled' ?> aria-label="Select <?= e($i['employee_name']) ?>"></td><td><?= e($i['employee_name']) ?></td><td class="small"><?= e($i['employee_email'] ?: 'No email') ?></td><td><?= $i['emailed_at'] ? '<span class="badge badge-green">Sent</span>' : '' ?></td></tr><?php endforeach; ?></tbody>
                    </table></div>
                    <p class="small muted mt-1"><span data-selected-count="item_ids[]">0</span> selected</p>
                </div>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h2>Attachment</h2></div>
            <div class="card-body small text-2">
                <p><?= icon('file', 'icon icon-sm') ?> <b>Payslip_EmployeeName_<?= e((new DateTimeImmutable($run['period'] . '-01'))->format('F_Y')) ?>.pdf</b></p>
                <p>Payslips are generated automatically if missing. Employees without an email address are skipped.</p>
                <p>Variables: <code>{{employee_name}}</code> <code>{{employee_id}}</code> <code>{{payroll_month}}</code> <code>{{net_salary}}</code> <code>{{company_name}}</code></p>
            </div>
        </div>
    </div>
    <div class="card mt-3">
        <div class="card-head"><h2>Message</h2></div>
        <div class="card-body">
            <div class="field"><label>To</label><input type="text" value="Each employee's own email address" disabled></div>
            <div class="field"><label for="subject">Subject</label><input id="subject" name="subject" required maxlength="255" value="<?= e(old('subject', $subject)) ?>"></div>
            <div class="field"><label for="body">Email body</label><textarea id="body" name="body" rows="11" required><?= e(old('body', $body)) ?></textarea></div>
        </div>
        <div class="form-actions"><a class="btn" href="<?= e(url('/payslips', ['period' => $run['period']])) ?>">Cancel</a><button class="btn btn-primary" type="submit" <?= $mailReady ? '' : 'disabled' ?>><?= icon('send', 'icon icon-sm') ?> Queue &amp; send</button></div>
    </div>
</form>
