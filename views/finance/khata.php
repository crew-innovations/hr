<?php
/** @var array $accounts @var array|null $open @var array $entries @var bool $canAddOpen @var array|null $editing @var array $users @var string $base */
$ccy = 'PKR'; // owner drawings are always tracked in PKR
$money = static fn ($n) => number_format((float) $n, 2);
$cur = static fn ($n) => $ccy . ' ' . number_format((float) $n, 2);
$canManage = can('finance.manage');
$e = $editing ?? [];
?>
<div class="page-head"><h1>Owner Drawings</h1></div>
<div class="alert alert-info mt-2"><?= icon('info') ?><div>Think of this as each owner's personal <b>advance / loan (udhaar)</b> from the company — money taken for personal use that is owed back. It is <b>not a company expense</b>, so it is kept completely separate and never changes the income or expense totals. <b>Withdraw</b> = money taken (udhaar increases); <b>Deposit</b> = money returned (udhaar reduces). The <b>balance</b> is what the owner still owes the company. Always in <b>PKR</b>.</div></div>

<div class="card" style="margin:12px 0">
    <table class="table"><thead><tr><th>Owner</th><th style="text-align:right">Withdrawn</th><th style="text-align:right">Returned</th><th style="text-align:right">Balance (owes)</th><th></th></tr></thead><tbody>
        <?php if (!$accounts): ?><tr><td colspan="5" class="muted">No owner added yet<?= $canManage ? ' — add one below.' : '.' ?></td></tr><?php endif; ?>
        <?php foreach ($accounts as $a): ?>
            <tr<?= $open && (int) $open['id'] === (int) $a['id'] ? ' style="background:var(--surface-2,#f8fafc)"' : '' ?>>
                <td><b><?= e($a['name']) ?></b><?= $a['user_name'] ? '<div class="small muted">login: ' . e($a['user_name']) . '</div>' : '' ?></td>
                <td style="text-align:right"><?= e($money($a['withdrawn'])) ?></td>
                <td style="text-align:right"><?= e($money($a['returned'])) ?></td>
                <td style="text-align:right"><b style="color:<?= $a['balance'] > 0.001 ? '#dc2626' : '#16a34a' ?>"><?= e($cur($a['balance'])) ?></b></td>
                <td style="text-align:right;white-space:nowrap">
                    <a class="btn btn-xs" href="<?= e(url('/finance/khata?open=' . (int) $a['id'])) ?>">Open</a>
                    <?php if ($canManage): ?><a class="btn btn-xs" href="<?= e(url('/finance/khata?edit=' . (int) $a['id'])) ?>">Edit</a><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table>
</div>

<div style="display:grid;grid-template-columns:1fr 340px;gap:16px;align-items:start">
    <div>
        <?php if ($open): ?>
            <?php if ($canAddOpen): ?>
            <div class="card card-body" style="margin-bottom:12px">
                <h2 style="margin-top:0">Add to <?= e($open['name']) ?>'s khata</h2>
                <form method="post" action="<?= e(url('/finance/khata/' . (int) $open['id'] . '/entry')) ?>"><?= csrf_field() ?>
                    <div class="form-grid-3" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px">
                        <div class="field"><label>Type</label><select name="kind"><option value="withdraw">Withdraw (took money)</option><option value="deposit">Deposit (returned money)</option></select></div>
                        <div class="field"><label>Amount (<?= e($ccy) ?>)</label><input name="amount" type="number" step="0.01" min="0" required></div>
                        <div class="field"><label>Date</label><input name="entry_date" type="date" value="<?= e(date('Y-m-d')) ?>" required></div>
                    </div>
                    <div class="field"><label>Note</label><input name="note" maxlength="500" placeholder="e.g. personal use"></div>
                    <button class="btn btn-primary" type="submit">Add entry</button>
                </form>
            </div>
            <?php endif; ?>
            <div class="card">
                <div class="card-head" style="display:flex;justify-content:space-between;align-items:center"><h2><?= e($open['name']) ?> — history</h2><a class="small" href="<?= e(url('/finance/khata')) ?>">All owners</a></div>
                <table class="table"><thead><tr><th>Date</th><th>Type</th><th>Note</th><th style="text-align:right">Amount</th><th></th></tr></thead><tbody>
                    <?php if (!$entries): ?><tr><td colspan="5" class="muted">No entries yet.</td></tr><?php endif; ?>
                    <?php foreach ($entries as $en): ?>
                        <tr>
                            <td class="small"><?= e(format_date($en['entry_date'], 'd M Y')) ?><?= $en['by_name'] ? '<div class="muted">by ' . e($en['by_name']) . '</div>' : '' ?></td>
                            <td><?= $en['kind'] === 'deposit' ? '<span class="badge badge-green">Deposit</span>' : '<span class="badge badge-amber">Withdraw</span>' ?></td>
                            <td class="small"><?= e($en['note'] ?: '') ?></td>
                            <td style="text-align:right"><b style="color:<?= $en['kind'] === 'deposit' ? '#16a34a' : '#dc2626' ?>"><?= $en['kind'] === 'deposit' ? '−' : '+' ?><?= e($money($en['amount'])) ?></b></td>
                            <td style="text-align:right"><?php if ($canManage): ?><form class="inline-form" method="post" action="<?= e(url('/finance/khata/entries/' . (int) $en['id'] . '/delete')) ?>" data-confirm="Remove this entry?"><?= csrf_field() ?><button class="btn btn-xs">✕</button></form><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody></table>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($canManage): ?>
    <div class="card card-body">
        <h2 style="margin-top:0"><?= $editing ? 'Edit owner' : 'Add an owner' ?></h2>
        <form method="post" action="<?= e(url('/finance/khata')) ?>"><?= csrf_field() ?>
            <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
            <div class="field"><label for="o-name">Name *</label><input id="o-name" name="name" value="<?= e((string) ($e['name'] ?? '')) ?>" required maxlength="190" placeholder="e.g. Imran (CEO)"></div>
            <div class="field"><label for="o-user">Linked login <span class="muted small">(lets them add their own entries)</span></label>
                <select id="o-user" name="user_id"><option value="">— none —</option>
                    <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"<?= (int) ($e['user_id'] ?? 0) === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
            <input type="hidden" name="active" value="0">
            <label class="check" style="margin:6px 0"><input type="checkbox" name="active" value="1"<?= (int) ($e['active'] ?? 1) === 1 ? ' checked' : '' ?>> Active</label>
            <button class="btn btn-primary btn-block" type="submit"><?= $editing ? 'Update' : 'Add owner' ?></button>
            <?php if ($editing): ?><a class="btn btn-block" href="<?= e(url('/finance/khata')) ?>" style="margin-top:6px">Cancel</a><?php endif; ?>
        </form>
    </div>
    <?php endif; ?>
</div>
