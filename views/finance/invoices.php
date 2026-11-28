<?php /** @var string $status @var array $invoices */
$money = static fn ($n) => number_format((float) $n, 2);
$tabs = ['all' => 'All', 'draft' => 'Draft', 'sent' => 'Sent', 'partial' => 'Partial', 'paid' => 'Paid', 'void' => 'Void'];
?>
<div class="page-head" style="display:flex;justify-content:space-between;align-items:center"><h1>Invoices</h1>
    <div>
        <?php if (($full ?? false) && can('finance.manage')): ?><a class="btn" href="<?= e(url('/finance/access')) ?>"><?= icon('users', 'icon icon-sm') ?> Staff access</a><?php endif; ?>
        <?php if (can('finance.manage') || can('finance.invoices')): ?><a class="btn btn-primary" href="<?= e(url('/finance/invoices/new')) ?>"><?= icon('plus', 'icon icon-sm') ?> New invoice</a><?php endif; ?>
    </div>
</div>
<div class="tabs" style="margin-bottom:12px">
    <?php foreach ($tabs as $k => $l): ?><a class="tab <?= $status === $k ? 'active' : '' ?>" href="<?= e(url('/finance/invoices?status=' . $k)) ?>"><?= e($l) ?></a><?php endforeach; ?>
</div>
<div class="card"><table class="table"><thead><tr><th>Number</th><th>Client</th><th>Issued</th><th>Due</th><th>Total</th><th>Paid</th><th>Status</th></tr></thead><tbody>
    <?php if (!$invoices): ?><tr><td colspan="7" class="muted">No invoices.</td></tr><?php endif; ?>
    <?php foreach ($invoices as $i): ?>
        <tr>
            <td><a href="<?= e(url('/finance/invoices/' . $i['id'])) ?>"><b><?= e($i['invoice_number']) ?></b></a></td>
            <td><?= e($i['client_name']) ?></td>
            <td><?= e(format_date($i['issue_date'], 'd M Y')) ?></td>
            <td><?= $i['due_date'] ? e(format_date($i['due_date'], 'd M Y')) : '—' ?></td>
            <td><?= e($i['currency'] . ' ' . $money($i['total'])) ?></td>
            <td><?= e($money($i['amount_paid'])) ?></td>
            <td><?= status_badge($i['status'] === 'paid' ? 'paid' : ($i['status'] === 'void' ? 'cancelled' : ($i['status'] === 'partial' ? 'processing' : ($i['status'] === 'sent' ? 'sent' : 'pending'))), ucfirst($i['status'])) ?></td>
        </tr>
    <?php endforeach; ?>
</tbody></table></div>
