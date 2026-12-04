<?php
/** @var \App\Support\Period $period @var array $payees @var array|null $editing @var array|null $openPayee @var array $openPayouts @var array $categories @var string $base */
$money = static fn ($n) => number_format((float) $n, 2);
$catLabel = static fn ($c) => ucwords(str_replace('_', ' ', (string) $c));
$cur = static fn ($n) => $base . ' ' . number_format((float) $n, 2);
$prev = $period->previous()->key();
$next = $period->next()->key();
$canManage = can('finance.manage');
$e = $editing ?? [];
$val = static fn (string $k, $d = '') => e((string) ($e[$k] ?? $d));
?>
<div class="page-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
    <h1>Salaries &amp; payouts — <?= e($period->label()) ?></h1>
    <div class="small">
        <a class="btn btn-xs" href="<?= e(url('/finance/salaries?period=' . $prev)) ?>"><?= icon('chevron-left', 'icon icon-sm') ?> <?= e($prev) ?></a>
        <a class="btn btn-xs" href="<?= e(url('/finance/salaries?period=' . $next)) ?>"><?= e($next) ?> <?= icon('chevron-right', 'icon icon-sm') ?></a>
    </div>
</div>
<div class="alert alert-info mt-2"><?= icon('info') ?><div>For people paid <b>outside</b> the normal payroll run — the CEO, a cleaner who takes his pay bit by bit, or an ex-employee still owed money. Set an expected monthly amount if it's fixed; leave it blank for ad-hoc. Every payment here is counted as an outgoing <b>salary</b> expense. All amounts are in <?= e($base) ?>.</div></div>

<div class="card" style="margin:12px 0">
    <table class="table"><thead><tr><th>Person</th><th style="text-align:right">Expected / month</th><th style="text-align:right">Paid this month</th><th style="text-align:right">Balance</th><?php if ($canManage): ?><th>Quick pay</th><?php endif; ?><th></th></tr></thead><tbody>
        <?php if (!$payees): ?><tr><td colspan="6" class="muted">No one added yet. Add a person below (e.g. CEO, Cleaner).</td></tr><?php endif; ?>
        <?php foreach ($payees as $p): $owed = $p['balance']; ?>
            <tr<?= (int) $p['active'] !== 1 ? ' style="opacity:.55"' : '' ?>>
                <td><b><?= e($p['name']) ?></b><?= $p['role'] ? '<div class="small muted">' . e($p['role']) . '</div>' : '' ?><?= (int) $p['active'] !== 1 ? ' <span class="badge badge-gray">inactive</span>' : '' ?></td>
                <td style="text-align:right"><?= $p['monthly_amount'] !== null ? e($money($p['monthly_amount'])) : '<span class="muted">—</span>' ?></td>
                <td style="text-align:right"><b><?= e($money($p['paid_period'])) ?></b></td>
                <td style="text-align:right"><?php if ($owed === null): ?><span class="muted">—</span><?php elseif ($owed > 0.001): ?><span style="color:#dc2626">owes <?= e($money($owed)) ?></span><?php elseif ($owed < -0.001): ?><span style="color:#16a34a">+<?= e($money(-$owed)) ?></span><?php else: ?><span style="color:#16a34a">settled</span><?php endif; ?></td>
                <?php if ($canManage): ?>
                <td>
                    <?php if ((int) $p['active'] === 1): ?>
                    <form method="post" action="<?= e(url('/finance/salaries/' . (int) $p['id'] . '/pay')) ?>" style="display:flex;gap:4px;align-items:center"><?= csrf_field() ?>
                        <input type="hidden" name="paid_on" value="<?= e(date('Y-m-d')) ?>">
                        <input name="amount" type="number" step="0.01" min="0" placeholder="e.g. 1000" required style="width:100px">
                        <button class="btn btn-primary btn-xs" type="submit">Pay</button>
                    </form>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
                <td style="text-align:right;white-space:nowrap">
                    <a class="btn btn-xs" href="<?= e(url('/finance/salaries?open=' . (int) $p['id'] . '&period=' . $period->key())) ?>">History</a>
                    <?php if ($canManage): ?>
                        <a class="btn btn-xs" href="<?= e(url('/finance/salaries?edit=' . (int) $p['id'])) ?>">Edit</a>
                        <form class="inline-form" method="post" action="<?= e(url('/finance/salaries/' . (int) $p['id'] . '/toggle')) ?>"><?= csrf_field() ?><button class="btn btn-xs"><?= (int) $p['active'] === 1 ? 'Deactivate' : 'Activate' ?></button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table>
</div>

<div style="display:grid;grid-template-columns:1fr 340px;gap:16px;align-items:start">
    <div>
        <?php if ($openPayee): ?>
            <div class="card">
                <div class="card-head" style="display:flex;justify-content:space-between;align-items:center"><h2><?= e($openPayee['name']) ?> — payment history</h2><a class="small" href="<?= e(url('/finance/salaries?period=' . $period->key())) ?>">Close</a></div>
                <table class="table"><thead><tr><th>Date</th><th>Method</th><th>Note</th><th style="text-align:right">Amount</th><th></th></tr></thead><tbody>
                    <?php if (!$openPayouts): ?><tr><td colspan="5" class="muted">No payments recorded yet.</td></tr><?php endif; ?>
                    <?php foreach ($openPayouts as $p): ?>
                        <tr>
                            <td class="small"><?= e(format_date($p['paid_on'], 'd M Y')) ?></td>
                            <td class="small"><?= e($p['method'] ?: '—') ?></td>
                            <td class="small"><?= e($p['note'] ?: '') ?></td>
                            <td style="text-align:right"><b><?= e($money($p['amount'])) ?></b></td>
                            <td style="text-align:right"><?php if ($canManage): ?><form class="inline-form" method="post" action="<?= e(url('/finance/payments/' . (int) $p['id'] . '/delete')) ?>" data-confirm="Remove this payment?"><?= csrf_field() ?><button class="btn btn-xs">✕</button></form><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody></table>
                <?php if ($canManage): ?>
                <form method="post" action="<?= e(url('/finance/salaries/' . (int) $openPayee['id'] . '/pay')) ?>" class="card-body" style="border-top:1px solid var(--border,#eee)"><?= csrf_field() ?>
                    <div class="form-grid-3" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px">
                        <div class="field"><label>Amount</label><input name="amount" type="number" step="0.01" min="0" required></div>
                        <div class="field"><label>Date</label><input name="paid_on" type="date" value="<?= e(date('Y-m-d')) ?>" required></div>
                        <div class="field"><label>Method</label><input name="method" maxlength="40" placeholder="Cash / bank"></div>
                    </div>
                    <div class="field"><label>Note</label><input name="note" maxlength="500" placeholder="e.g. part payment"></div>
                    <button class="btn btn-primary" type="submit">Record payment</button>
                </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($canManage): ?>
    <div class="card card-body">
        <h2 style="margin-top:0"><?= $editing ? 'Edit person' : 'Add a person' ?></h2>
        <form method="post" action="<?= e(url('/finance/salaries')) ?>"><?= csrf_field() ?>
            <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
            <div class="field"><label for="s-name">Name *</label><input id="s-name" name="name" value="<?= $val('name') ?>" required maxlength="190" placeholder="e.g. Imran (CEO)"></div>
            <div class="field"><label for="s-role">Role / note</label><input id="s-role" name="role" value="<?= $val('role') ?>" maxlength="120" placeholder="CEO / Cleaner / Ex-employee"></div>
            <div class="field"><label for="s-cat">Counts as expense</label>
                <select id="s-cat" name="category"><?php foreach ($categories as $cat): $sel = ($e['category'] ?? 'salary') === $cat; ?><option value="<?= e($cat) ?>"<?= $sel ? ' selected' : '' ?>><?= e($catLabel($cat)) ?></option><?php endforeach; ?></select>
                <div class="small muted">e.g. the cleaner's pay as <b>Cleaning</b>; staff as <b>Salary</b>.</div></div>
            <div class="field"><label for="s-amt">Expected per month <span class="muted small">(blank = ad-hoc)</span></label><input id="s-amt" name="monthly_amount" type="number" step="0.01" min="0" value="<?= $editing && $e['monthly_amount'] !== null ? e(rtrim(rtrim((string) $e['monthly_amount'], '0'), '.')) : '' ?>" placeholder="<?= e($base) ?> amount"></div>
            <div class="field"><label for="s-notes">Notes</label><textarea id="s-notes" name="notes" rows="2" maxlength="500"><?= $val('notes') ?></textarea></div>
            <button class="btn btn-primary btn-block" type="submit"><?= $editing ? 'Update' : 'Add person' ?></button>
            <?php if ($editing): ?><a class="btn btn-block" href="<?= e(url('/finance/salaries')) ?>" style="margin-top:6px">Cancel</a><?php endif; ?>
        </form>
    </div>
    <?php endif; ?>
</div>
