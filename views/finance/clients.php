<?php
/** @var array $clients @var array|null $editing @var bool $showForm @var array $currencies */
$canManage = can('finance.manage');
$e = $editing ?? [];
$val = static fn (string $k) => e((string) ($e[$k] ?? ''));
$open = $showForm || $editing;
?>
<div class="page-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
    <h1>Clients</h1>
    <?php if ($canManage && !$open): ?><a class="btn btn-primary" href="<?= e(url('/finance/clients?add=1')) ?>"><?= icon('plus', 'icon icon-sm') ?> Add client</a><?php endif; ?>
</div>
<p class="small muted" style="margin:2px 2px 12px"><?= icon('shield', 'icon icon-sm') ?> Client details are stored <b>encrypted</b>. You usually only need a <b>name</b> (and a company if it's different).</p>

<?php if ($canManage && $open): ?>
<div class="card card-body" style="margin-bottom:14px;max-width:640px">
    <h2 style="margin-top:0"><?= $editing ? 'Edit client' : 'Add client' ?></h2>
    <form method="post" action="<?= e(url('/finance/clients')) ?>"><?= csrf_field() ?>
        <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
        <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <div class="field"><label for="c-name">Client name *</label><input id="c-name" name="name" value="<?= $val('name') ?>" required maxlength="190" placeholder="Person or company you bill" autofocus></div>
            <div class="field"><label for="c-company">Company <span class="muted small">(optional)</span></label><input id="c-company" name="company" value="<?= $val('company') ?>" maxlength="190" placeholder="Leave blank if same as name"></div>
            <div class="field"><label for="c-currency">They pay in</label>
                <select id="c-currency" name="currency"><option value="">— choose currency —</option><?php foreach ($currencies as $cc): ?><option value="<?= e($cc) ?>"<?= ($e['currency'] ?? '') === $cc ? ' selected' : '' ?>><?= e($cc) ?></option><?php endforeach; ?></select></div>
        </div>
        <details<?= ($e['email'] ?? $e['phone'] ?? $e['country'] ?? $e['tax_number'] ?? $e['address'] ?? '') ? ' open' : '' ?> style="margin:6px 0 10px">
            <summary class="small" style="cursor:pointer;color:var(--primary,#4f46e5)">More details (email, phone, address, tax no.)</summary>
            <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:10px">
                <div class="field"><label for="c-email">Email</label><input id="c-email" name="email" type="email" value="<?= $val('email') ?>" maxlength="190"></div>
                <div class="field"><label for="c-phone">Phone</label><input id="c-phone" name="phone" value="<?= $val('phone') ?>" maxlength="40"></div>
                <div class="field"><label for="c-country">Country</label><input id="c-country" name="country" value="<?= $val('country') ?>" maxlength="80"></div>
                <div class="field"><label for="c-tax">Tax / registration no.</label><input id="c-tax" name="tax_number" value="<?= $val('tax_number') ?>" maxlength="60"></div>
            </div>
            <div class="field"><label for="c-address">Address</label><textarea id="c-address" name="address" rows="2" maxlength="500"><?= $val('address') ?></textarea></div>
        </details>
        <div style="display:flex;gap:8px"><button class="btn btn-primary" type="submit"><?= $editing ? 'Update client' : 'Save client' ?></button>
            <a class="btn" href="<?= e(url('/finance/clients')) ?>">Cancel</a></div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <table class="table"><thead><tr><th>Name / Company</th><th>Pays in</th><th>Contact</th><th></th></tr></thead><tbody>
        <?php if (!$clients): ?><tr><td colspan="4" class="muted">No clients yet<?= $canManage ? ' — click "Add client" above.' : '.' ?></td></tr><?php endif; ?>
        <?php foreach ($clients as $c): ?>
            <tr>
                <td><b><?= e($c['name']) ?></b><?= !empty($c['company']) && $c['company'] !== $c['name'] ? '<div class="small muted">' . e($c['company']) . '</div>' : '' ?><?= $c['country'] ? '<div class="small muted">' . e($c['country']) . ($c['tax_number'] ? ' · Tax ' . e($c['tax_number']) : '') . '</div>' : ($c['tax_number'] ? '<div class="small muted">Tax ' . e($c['tax_number']) . '</div>' : '') ?></td>
                <td><?= e($c['currency'] ?? '—') ?></td>
                <td class="small"><?= e($c['email'] ?? '') ?><?= $c['phone'] ? '<br>' . e($c['phone']) : '' ?></td>
                <td style="text-align:right;white-space:nowrap">
                    <?php if ($canManage): ?>
                    <a class="btn btn-xs" href="<?= e(url('/finance/clients?edit=' . (int) $c['id'])) ?>">Edit</a>
                    <form class="inline-form" method="post" action="<?= e(url('/finance/clients/' . $c['id'] . '/delete')) ?>" data-confirm="Remove this client?"><?= csrf_field() ?><button class="btn btn-xs" title="Remove"><?= icon('trash', 'icon icon-sm') ?></button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table>
</div>
