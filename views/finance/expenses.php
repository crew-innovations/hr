<?php
/** @var \App\Support\Period $period @var array $expenses @var array $byCategory @var float $total @var array $currencies @var array $categories @var array $owners @var string $base */
$money = static fn ($n) => number_format((float) $n, 2);
$cur = static fn ($n) => $base . ' ' . number_format((float) $n, 2);
$label = static fn ($c) => ucwords(str_replace('_', ' ', (string) $c));
$prev = $period->previous()->key();
$next = $period->next()->key();
?>
<div class="page-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
    <h1>Expenses — <?= e($period->label()) ?></h1>
    <div class="small">
        <a class="btn btn-xs" href="<?= e(url('/finance/expenses?period=' . $prev)) ?>"><?= icon('chevron-left', 'icon icon-sm') ?> <?= e($prev) ?></a>
        <a class="btn btn-xs" href="<?= e(url('/finance/expenses?period=' . $next)) ?>"><?= e($next) ?> <?= icon('chevron-right', 'icon icon-sm') ?></a>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 340px;gap:16px;align-items:start">
    <div>
        <div class="card stat" style="margin-bottom:12px"><div class="stat-label">Total expenses this month</div><div class="stat-value"><?= e($cur($total)) ?></div></div>

        <?php if ($byCategory): ?>
            <div class="card" style="margin-bottom:12px">
                <div class="card-head"><h2>By category</h2></div>
                <table class="table"><tbody>
                    <?php foreach ($byCategory as $cat => $amt): ?>
                        <tr><td><?= e($label($cat)) ?></td><td style="text-align:right"><?= e($cur($amt)) ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table>
            </div>
        <?php endif; ?>

        <div class="card"><table class="table"><thead><tr><th>Date</th><th>Category</th><th>Paid to</th><th style="text-align:right">Amount</th><th style="text-align:right">In <?= e($base) ?></th><th></th></tr></thead><tbody>
            <?php if (!$expenses): ?><tr><td colspan="6" class="muted">No expenses recorded this month.</td></tr><?php endif; ?>
            <?php foreach ($expenses as $p): ?>
                <tr>
                    <td class="small"><?= e(format_date($p['paid_on'], 'd M')) ?></td>
                    <td><span class="badge badge-gray"><?= e($label($p['category'] ?: 'other')) ?></span></td>
                    <td class="small"><?= e($p['counter'] ?: ($p['note'] ?: '—')) ?><?= $p['method'] ? '<div class="muted">' . e($p['method']) . '</div>' : '' ?></td>
                    <td style="text-align:right"><b><?= e($p['currency'] . ' ' . $money($p['amount'])) ?></b></td>
                    <td style="text-align:right" class="small muted"><?= e($money($p['base_amount'])) ?></td>
                    <td style="text-align:right"><?php if (can('finance.manage')): ?><form class="inline-form" method="post" action="<?= e(url('/finance/payments/' . $p['id'] . '/delete')) ?>" data-confirm="Delete this expense?"><?= csrf_field() ?><button class="btn btn-xs"><?= icon('trash', 'icon icon-sm') ?></button></form><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody></table></div>
    </div>

    <?php if (can('finance.manage')): ?>
    <div class="card card-body">
        <h2 style="margin-top:0">Record an expense</h2>
        <p class="small muted">Money going out — rent, bills, cleaning, food, renovation, etc. Defaults to <b>PKR</b>; you can pick another currency if an expense was paid in it.</p>
        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px">
            <?php foreach (['rent' => 'Rent', 'electricity' => 'Electricity', 'internet' => 'Internet', 'renovation' => 'Renovation', 'supplies' => 'Supplies'] as $qk => $qlabel): ?>
                <button type="button" class="btn btn-xs quick-cat" data-cat="<?= e($qk) ?>"><?= e($qlabel) ?></button>
            <?php endforeach; ?>
        </div>
        <form method="post" action="<?= e(url('/finance/expenses')) ?>"><?= csrf_field() ?>
            <?php if ($owners): ?>
            <div class="field"><label for="e-owner">Owner salary <span class="muted small">(optional — for a CEO's monthly pay)</span></label>
                <select id="e-owner"><option value="">— not an owner salary —</option><?php foreach ($owners as $o): ?><option value="<?= e($o['name']) ?>"><?= e($o['name']) ?></option><?php endforeach; ?></select>
                <div class="small muted">Pick an owner to log their salary as an expense by name; the amount can differ each month.</div></div>
            <?php endif; ?>
            <div class="field"><label for="e-cat">Category</label>
                <select id="e-cat" name="category"><?php foreach ($categories as $cat): ?><option value="<?= e($cat) ?>"<?= $cat === 'other' ? ' selected' : '' ?>><?= e($label($cat)) ?></option><?php endforeach; ?></select></div>
            <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                <div class="field"><label for="e-cur">Currency</label><select id="e-cur" name="currency"><?php foreach ($currencies as $cc): ?><option value="<?= e($cc) ?>"<?= $cc === 'PKR' ? ' selected' : '' ?>><?= e($cc) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="e-amt">Amount</label><input id="e-amt" name="amount" type="number" step="0.01" min="0" required></div>
            </div>
            <div class="field"><label for="e-rate">Exchange rate to <?= e($base) ?> <span class="muted small">(blank = auto / 1 if same)</span></label><input id="e-rate" name="rate" type="number" step="0.00000001" min="0" placeholder="auto"></div>
            <div class="field"><label for="e-date">Date</label><input id="e-date" name="paid_on" type="date" value="<?= e(date('Y-m-d')) ?>" required></div>
            <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                <div class="field"><label for="e-to">Paid to</label><input id="e-to" name="counter" maxlength="80" placeholder="Landlord / vendor"></div>
                <div class="field"><label for="e-method">Method</label><input id="e-method" name="method" maxlength="40" placeholder="Bank / cash"></div>
            </div>
            <div class="field"><label for="e-note">Note</label><input id="e-note" name="note" maxlength="500"></div>
            <button class="btn btn-primary btn-block" type="submit">Save expense</button>
        </form>
    </div>
    <?php endif; ?>
</div>
<script>
document.addEventListener('click', function (e) {
    var b = e.target.closest('.quick-cat'); if (!b) return;
    var sel = document.getElementById('e-cat'); if (sel) sel.value = b.getAttribute('data-cat');
    var amt = document.getElementById('e-amt'); if (amt) amt.focus();
});
var ownerSel = document.getElementById('e-owner');
if (ownerSel) ownerSel.addEventListener('change', function () {
    var name = ownerSel.value;
    if (!name) return;
    var cat = document.getElementById('e-cat'); if (cat) cat.value = 'salary';
    var to = document.getElementById('e-to'); if (to) to.value = name;
    var amt = document.getElementById('e-amt'); if (amt) amt.focus();
});
</script>
