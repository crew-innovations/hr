<?php
/** @var \App\Support\Period $period @var array $summary @var array $trend @var array $recentInvoices @var array $recentPayments @var string $base */
$money = static fn ($n) => number_format((float) $n, 2);
$inCurCode = $summary['incoming_currency'] ?? $base;       // incoming (AED)
$outCurCode = $summary['base'] ?? $base;                    // outgoing / home (PKR)
$inCur = static fn ($n) => $inCurCode . ' ' . number_format((float) $n, 2);
$outCur = static fn ($n) => $outCurCode . ' ' . number_format((float) $n, 2);
$cur = $outCur;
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

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start">
    <div class="card card-body" style="border-top:3px solid #16a34a">
        <div style="display:flex;justify-content:space-between;align-items:center"><h2 style="margin:0;color:#16a34a"><?= icon('trending', 'icon icon-sm') ?> Money IN</h2><a class="small" href="<?= e(url('/finance/payments?direction=in')) ?>">View →</a></div>
        <div class="stat-value" style="font-size:1.8rem;margin:6px 0"><?= e($inCur($summary['incoming'])) ?></div>
        <div class="small muted">Received this month (in <?= e($inCurCode) ?>)</div>
        <div style="margin-top:10px;padding-top:10px;border-top:1px solid var(--border,#eee)">
            <div class="small">Outstanding (still to collect): <b><?= e($inCur($summary['outstanding'])) ?></b></div>
            <?php if (!empty($summary['outstanding_by_currency'])): ?>
                <div class="small muted" style="margin-top:3px;line-height:1.6">
                    <?php foreach ($summary['outstanding_by_currency'] as $o): if ((float) $o['due'] <= 0) { continue; } ?>
                        <div><?= e($o['currency'] . ' ' . $money($o['due'])) ?><?= $o['base_due'] === null ? ' <span style="color:#dc2626">· no ' . e($inCurCode) . ' rate yet</span>' : '' ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="card card-body" style="border-top:3px solid #dc2626">
        <div style="display:flex;justify-content:space-between;align-items:center"><h2 style="margin:0"><?= icon('receipt', 'icon icon-sm') ?> Money OUT</h2><a class="small" href="<?= e(url('/finance/expenses')) ?>">View →</a></div>
        <div class="stat-value" style="font-size:1.8rem;margin:6px 0"><?= e($outCur($summary['outgoing'])) ?></div>
        <div class="small muted">Expenses, salaries &amp; payouts this month (in <?= e($outCurCode) ?>)</div>
        <div style="margin-top:10px;padding-top:10px;border-top:1px solid var(--border,#eee)">
            <div class="small">Of which salaries paid: <b><?= e($outCur($summary['salaries_out'] ?? 0)) ?></b> <span class="muted">(part of the total above)</span></div>
        </div>
    </div>
</div>
<p class="small muted" style="margin:8px 2px 16px">Incoming is kept in <b><?= e($inCurCode) ?></b> (your receiving account) and outgoing in <b><?= e($outCurCode) ?></b> — two separate things, so there is no single "net" figure. Pending invoices with no saved rate are listed in their own currency.</p>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start">
    <div class="card">
        <div class="card-head"><h2>Incoming by currency</h2></div>
        <table class="table"><thead><tr><th>Currency</th><th>Received</th><th>In <?= e($inCurCode) ?></th><th>#</th></tr></thead><tbody>
            <?php if (!$summary['by_currency_in']): ?><tr><td colspan="4" class="muted">No incoming payments this month.</td></tr><?php endif; ?>
            <?php foreach ($summary['by_currency_in'] as $r): ?>
                <tr><td><b><?= e($r['currency']) ?></b></td><td><?= e($r['currency'] . ' ' . $money($r['amount'])) ?></td><td><?= e($money($r['base_amount'])) ?></td><td><?= (int) $r['n'] ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
    <div class="card">
        <div class="card-head"><h2>Incoming by counter</h2></div>
        <table class="table"><thead><tr><th>Counter</th><th>In <?= e($inCurCode) ?></th><th>#</th></tr></thead><tbody>
            <?php if (!$summary['by_counter']): ?><tr><td colspan="3" class="muted">—</td></tr><?php endif; ?>
            <?php foreach ($summary['by_counter'] as $r): ?>
                <tr><td><?= e($r['counter']) ?></td><td><?= e($money($r['base_amount'])) ?></td><td><?= (int) $r['n'] ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
</div>

<div class="card" style="margin-top:16px">
    <div class="card-head" style="display:flex;justify-content:space-between"><h2>Last 6 months</h2></div>
    <table class="table"><thead><tr><th>Month</th><th>Incoming (<?= e($inCurCode) ?>)</th><th>Outgoing (<?= e($outCurCode) ?>)</th></tr></thead><tbody>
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
                    <?= e($p['currency'] . ' ' . $money($p['amount'])) ?><div class="small muted"><?= e($p['client_company'] ?: ($p['client_name'] ?: ($p['payee_name'] ?? ($p['counter'] ?? ($p['category'] ?? ''))))) ?> · <?= e(format_date($p['paid_on'], 'd M')) ?></div></td>
                    <td style="text-align:right" class="small muted"><?= e($base . ' ' . $money($p['base_amount'])) ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
</div>
