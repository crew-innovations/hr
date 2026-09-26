<?php $query = array_filter(['status' => $status, 'search' => $search]); ?>
<div class="page-head"><div><h1>Email logs</h1><p>Every payslip email and its delivery status.</p></div></div>
<div class="card">
    <form class="filters" method="get" action="<?= e(url('/email-logs')) ?>">
        <div class="f-grow"><label for="search">Search</label><input type="search" id="search" name="search" value="<?= e($search) ?>" placeholder="Name, email or subject"></div>
        <div class="f"><label for="status">Status</label><select id="status" name="status" data-autosubmit><option value="">All</option><?php foreach (['pending', 'sending', 'sent', 'failed'] as $s): ?><option value="<?= $s ?>"<?= selected($s, $status) ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select></div>
        <div><button class="btn" type="submit">Filter</button></div>
    </form>
    <?php if (!$logs): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'mail', 'title' => 'No emails yet', 'text' => 'Payslip emails appear here once sent from a finalized payroll.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Payroll</th><th>Subject</th><th>Status</th><th>Sent</th><th>Sent by</th><th>Attachment</th><th></th></tr></thead>
        <tbody><?php foreach ($logs as $l): ?>
            <tr><td><span class="strong"><?= e($l['to_name']) ?></span><div class="small muted"><?= e($l['to_email']) ?></div></td>
                <td class="nowrap"><?= e(period_label($l['period'] ?? null)) ?></td>
                <td class="small"><?= e($l['subject']) ?><?php if ($l['error_message']): ?><div style="color:var(--red)"><?= e($l['error_message']) ?></div><?php endif; ?></td>
                <td><?= status_badge($l['status']) ?> <span class="small muted"><?= (int) $l['attempts'] ?>×</span></td>
                <td class="small nowrap"><?= format_datetime($l['sent_at']) ?></td>
                <td class="small"><?= e($l['sent_by'] ?? 'System') ?></td>
                <td class="small"><?php if ($l['payroll_item_id'] && can('payslips.view')): ?><a href="<?= e(url('/payslips/' . $l['payroll_item_id'] . '/download')) ?>"><?= e($l['attachment_name']) ?></a><?php else: ?><?= e($l['attachment_name'] ?? '') ?><?php endif; ?></td>
                <td class="actions"><?php if ($l['status'] === 'failed' && can('payslips.email')): ?><form class="inline-form" method="post" action="<?= e(url('/email/logs/' . $l['id'] . '/retry')) ?>"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Retry</button></form><?php endif; ?>
                    <?php if ($l['batch_id']): ?><a class="btn btn-xs" href="<?= e(url('/email/batches/' . $l['batch_id'])) ?>">Batch</a><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?= \App\Core\View::partial('partials/pagination', ['page' => $page, 'perPage' => 30, 'total' => $total, 'query' => $query, 'path' => '/email-logs']) ?>
    <?php endif; ?>
</div>
