<?php
/** @var \App\Support\Period $period @var array $summary @var array $trend @var array $recentInvoices @var array $recentPayments @var string $base */
$money = static fn ($n) => number_format((float) $n, 2);
$cur = static fn ($n) => $base . ' ' . number_format((float) $n, 2);
$prev = $period->previous()->key();
$next = $period->next()->key();
?>
<div class="page-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
    <h1>Finance — <?= e($period->label()) ?></h1>
    <div class="small">
        <a class="btn btn-xs" href="<?= e(url('/finance?period=' . $prev)) ?>"><?= icon('chevron-left', 'icon icon-sm') ?> <?= e($prev) ?></a>
        <a class="btn btn-xs" href="<?= e(url('/finance?period=' . $next)) ?>"><?= e($next) ?> <?= icon('chevron-right', 'icon icon-sm') ?></a>
    </div>
</div>

<div class="stat-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px">
    <div class="card stat"><div class="stat-label">Incoming this month</div><div class="stat-value" style="color:#16a34a"><?= e($cur($summary['incoming'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Outgoing (payments)</div><div class="stat-value"><?= e($cur($summary['outgoing'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Payroll (salaries)</div><div class="stat-value"><?= e($cur($summary['payroll'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Net</div><div class="stat-value" style="color:<?= $summary['net'] >= 0 ? '#16a34a' : '#dc2626' ?>"><?= e($cur($summary['net'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Outstanding (receivable)</div><div class="stat-value"><?= e($cur($summary['outstanding'])) ?></div>
        <?php if (!empty($summary['outstanding_by_currency'])): ?>
            <div class="small muted" style="margin-top:4px;line-height:1.5">
                <?php foreach ($summary['outstanding_by_currency'] as $o): if ((float) $o['due'] <= 0) { continue; } ?>
                    <div><?= e($o['currency'] . ' ' . $money($o['due'])) ?><?= $o['base_due'] === null ? ' <span style="color:#dc2626">· no ' . e($base) . ' rate yet</span>' : '' ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<p class="small muted" style="margin:6px 2px 16px">Totals are shown in your base currency (<?= e($base) ?>). Net = incoming − outgoing − payroll. Pending invoices in a currency with no saved rate are listed in their own currency until you record a payment (with its rate) or save a rate.</p>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start">
    <div class="card">
        <div class="card-head"><h2>Incoming by currency</h2></div>
        <table class="table"><thead><tr><th>Currency</th><th>Received</th><th>In <?= e($base) ?></th><th>#</th></tr></thead><tbody>
            <?php if (!$summary['by_currency_in']): ?><tr><td colspan="4" class="muted">No incoming payments this month.</td></tr><?php endif; ?>
            <?php foreach ($summary['by_currency_in'] as $r): ?>
                <tr><td><b><?= e($r['currency']) ?></b></td><td><?= e($r['currency'] . ' ' . $money($r['amount'])) ?></td><td><?= e($money($r['base_amount'])) ?></td><td><?= (int) $r['n'] ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
    <div class="card">
        <div class="card-head"><h2>Incoming by counter</h2></div>
        <table class="table"><thead><tr><th>Counter</th><th>In <?= e($base) ?></th><th>#</th></tr></thead><tbody>
            <?php if (!$summary['by_counter']): ?><tr><td colspan="3" class="muted">—</td></tr><?php endif; ?>
            <?php foreach ($summary['by_counter'] as $r): ?>
                <tr><td><?= e($r['counter']) ?></td><td><?= e($money($r['base_amount'])) ?></td><td><?= (int) $r['n'] ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
</div>

<div class="card" style="margin-top:16px">
    <div class="card-head" style="display:flex;justify-content:space-between"><h2>Last 6 months (<?= e($base) ?>)</h2></div>
    <table class="table"><thead><tr><th>Month</th><th>Incoming</th><th>Outgoing</th></tr></thead><tbody>
        <?php foreach ($trend as $t): ?>
            <tr><td><?= e($t['period']) ?></td><td style="color:#16a34a"><?= e($money($t['incoming'])) ?></td><td><?= e($money($t['outgoing'])) ?></td></tr>
        <?php endforeach; ?>
    </tbody></table>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start;margin-top:16px">
    <div class="card">
        <div class="card-head" style="display:flex;justify-content:space-between"><h2>Recent invoices</h2><a class="small" href="<?= e(url('/finance/invoices')) ?>">All →</a></div>
        <table class="table"><tbody>
            <?php if (!$recentInvoices): ?><tr><td class="muted">No invoices yet. <a href="<?= e(url('/finance/invoices/new')) ?>">Create one</a>.</td></tr><?php endif; ?>
            <?php foreach ($recentInvoices as $i): ?>
                <tr><td><a href="<?= e(url('/finance/invoices/' . $i['id'])) ?>"><b><?= e($i['invoice_number']) ?></b></a><div class="small muted"><?= e($i['client_name']) ?></div></td>
                    <td style="text-align:right"><?= e($i['currency'] . ' ' . $money($i['total'])) ?><div class="small"><?= status_badge($i['status'] === 'paid' ? 'paid' : ($i['status'] === 'void' ? 'cancelled' : ($i['status'] === 'partial' ? 'processing' : 'pending')), ucfirst($i['status'])) ?></div></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
    <div class="card">
        <div class="card-head" style="display:flex;justify-content:space-between"><h2>Recent payments</h2><a class="small" href="<?= e(url('/finance/payments')) ?>">All →</a></div>
        <table class="table"><tbody>
            <?php if (!$recentPayments): ?><tr><td class="muted">No payments yet.</td></tr><?php endif; ?>
            <?php foreach ($recentPayments as $p): ?>
                <tr><td><?= $p['direction'] === 'in' ? '<span class="badge badge-green">IN</span>' : '<span class="badge badge-gray">OUT</span>' ?>
                    <?= e($p['currency'] . ' ' . $money($p['amount'])) ?><div class="small muted"><?= e($p['client_name'] ?? ($p['category'] ?? '')) ?> · <?= e(format_date($p['paid_on'], 'd M')) ?></div></td>
                    <td style="text-align:right" class="small muted"><?= e($base . ' ' . $money($p['base_amount'])) ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
</div>
