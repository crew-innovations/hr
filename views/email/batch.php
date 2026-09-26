<?php $done = $progress['pending'] + $progress['sending'] === 0; ?>
<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/email-logs')) ?>">Email logs</a> / Batch #<?= (int) $batch['id'] ?></div><h1><?= e($batch['description'] ?? 'Email batch') ?></h1><p>Created <?= format_datetime($batch['created_at']) ?></p></div>
</div>
<div class="card mb-3" data-email-batch data-process-url="<?= e(url('/email/batches/' . $batch['id'] . '/process')) ?>" data-autostart="<?= $autostart && !$done ? '1' : '0' ?>">
    <div class="card-body">
        <div style="display:flex;justify-content:space-between;margin-bottom:10px"><strong data-progress-label><?= $done ? 'Finished' : ($autostart ? 'Starting…' : 'Queued — the cron job will send these, or keep this page open') ?></strong><span class="muted" data-progress-summary>Sent: <?= (int) $progress['sent'] ?> · Failed: <?= (int) $progress['failed'] ?> · Pending: <?= (int) ($progress['pending'] + $progress['sending']) ?></span></div>
        <div class="progress"><div style="width:<?= $progress['total'] ? round(($progress['sent'] + $progress['failed']) / $progress['total'] * 100) : 100 ?>%"></div></div>
        <p class="help mt-2">Emails are sent <?= (int) setting('email_batch_size', 5) ?> at a time. You can leave this page — remaining emails are sent by the scheduled task.</p>
        <div class="mt-2">
            <form class="inline-form <?= $progress['failed'] > 0 ? '' : 'hidden' ?>" data-retry method="post" action="<?= e(url('/email/batches/' . $batch['id'] . '/retry')) ?>"><?= csrf_field() ?><button class="btn btn-sm" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Retry failed</button></form>
            <a class="btn btn-sm <?= $done ? '' : 'hidden' ?>" data-done href="<?= e(url('/email/batches/' . $batch['id'])) ?>">Refresh results</a>
            <?php if (!$done && !$autostart && can('payslips.email')): ?><a class="btn btn-sm btn-primary" href="<?= e(url('/email/batches/' . $batch['id'], ['start' => 1])) ?>">Send now</a><?php endif; ?>
        </div>
    </div>
</div>
<div class="card">
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Email</th><th>Status</th><th>Attempts</th><th>Sent</th><th>Error</th><th></th></tr></thead>
        <tbody><?php foreach ($logs as $l): ?>
            <tr><td><?= e($l['to_name']) ?></td><td><?= e($l['to_email']) ?></td><td><?= status_badge($l['status']) ?></td><td><?= (int) $l['attempts'] ?></td><td class="small"><?= format_datetime($l['sent_at']) ?></td><td class="small" style="color:var(--red);max-width:320px"><?= e($l['error_message'] ?? '') ?></td>
                <td class="actions"><?php if ($l['status'] === 'failed' && can('payslips.email')): ?><form class="inline-form" method="post" action="<?= e(url('/email/logs/' . $l['id'] . '/retry')) ?>"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Retry</button></form><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</div>
