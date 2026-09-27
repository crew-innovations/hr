<?php if (!$items): ?>
    <div class="card"><?= \App\Core\View::partial('partials/empty', ['icon' => 'file', 'title' => 'No payslips yet', 'text' => 'Payslips appear after the monthly payroll is finalized.']) ?></div>
<?php else: ?>
<div class="card">
    <?php foreach ($items as $i): ?>
        <a class="list-item" href="<?= e(url('/portal/payslips/' . $i['id'] . '/download')) ?>">
            <span class="stat-icon tone-green"><?= icon('file') ?></span>
            <span class="li-main"><span class="li-title"><?= e(period_label($i['period'])) ?></span><span class="li-sub">Gross <?= e(money($i['gross_earnings'])) ?> · Deductions <?= e(money($i['total_deductions'])) ?> · <?= e(days($i['days_paid'])) ?> days paid</span></span>
            <span class="strong"><?= e(money($i['net_salary'])) ?></span><?= icon('download', 'icon icon-sm') ?>
        </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<h2 class="section" id="advances">Salary advances</h2>
<div class="card">
    <?php if (!$advances): ?><div class="card-body muted">You have no salary advances.</div><?php endif; ?>
    <?php foreach ($advances as $a): ?>
        <div class="list-item"><span class="li-main"><span class="li-title"><?= e(money($a['amount'])) ?> · <?= e(format_date($a['advance_date'])) ?></span>
            <span class="li-sub">Settled <?= e(money($a['settled'])) ?> · Next deduction <?= (float) $a['next_settlement'] > 0 ? e(money($a['next_settlement'])) : '—' ?></span></span>
            <span class="strong"><?= e(money($a['remaining'])) ?></span> <?= status_badge($a['status']) ?></div>
    <?php endforeach; ?>
</div>

<?php if (!empty($hasAllowances)): ?>
<h2 class="section">Allowances</h2>
<div class="card"><a class="list-item" href="<?= e(url('/portal/allowances')) ?>"><span class="stat-icon tone-purple"><?= icon('receipt') ?></span><span class="li-main"><span class="li-title">My allowances &amp; claims</span><span class="li-sub">Submit receipts and track approvals</span></span><?= icon('chevron-right', 'icon icon-sm') ?></a></div>
<?php endif; ?>
