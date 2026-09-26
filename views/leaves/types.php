<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/leaves')) ?>">Leaves</a> / Types</div><h1>Leave types</h1><p>"Paid" types draw from the monthly paid leave balance; "unpaid" types always deduct salary.</p></div>
    <?php if (can('leaves.manage')): ?><div class="page-actions"><button class="btn btn-primary" type="button" data-open-dialog="type-dialog" data-form-action="<?= e(url('/leaves/types')) ?>" data-fill-name="" data-fill-code="" data-fill-sort-order="0"><?= icon('plus', 'icon icon-sm') ?> Add leave type</button></div><?php endif; ?>
</div>
<div class="card"><div class="table-wrap"><table class="table">
    <thead><tr><th>Name</th><th>Code</th><th>Pay</th><th class="num">Times used</th><th>Status</th><th></th></tr></thead>
    <tbody><?php foreach ($types as $t): ?>
        <tr><td class="strong"><?= e($t['name']) ?></td><td><?= e($t['code']) ?></td>
            <td><?= $t['uses_balance'] ? '<span class="badge badge-green">Paid (uses balance)</span>' : '<span class="badge badge-orange">Unpaid</span>' ?></td>
            <td class="num"><?= (int) $t['used_count'] ?></td><td><?= $t['is_active'] ? status_badge('active') : status_badge('disabled') ?></td>
            <td class="actions"><?php if (can('leaves.manage')): ?>
                <form class="inline-form" method="post" action="<?= e(url('/leaves/types/' . $t['id'])) ?>">
                    <?= csrf_field() ?><input type="hidden" name="name" value="<?= e($t['name']) ?>"><input type="hidden" name="code" value="<?= e($t['code']) ?>"><input type="hidden" name="sort_order" value="<?= (int) $t['sort_order'] ?>">
                    <?php if ($t['uses_balance']): ?><input type="hidden" name="uses_balance" value="1"><?php endif; ?>
                    <?php if (!$t['is_active']): ?><input type="hidden" name="is_active" value="1"><?php endif; ?>
                    <button class="btn btn-xs" type="submit"><?= $t['is_active'] ? 'Disable' : 'Enable' ?></button>
                </form><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody>
</table></div></div>

<dialog class="modal" id="type-dialog">
    <form method="post" action="<?= e(url('/leaves/types')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Leave type</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="field"><label for="lt_name">Name</label><input id="lt_name" name="name" required maxlength="100"></div>
                <div class="field"><label for="lt_code">Code</label><input id="lt_code" name="code" required maxlength="20" placeholder="e.g. ML"></div>
            </div>
            <div class="field"><label for="lt_order">Sort order</label><input id="lt_order" name="sort_order" type="number" value="0"></div>
            <label class="check"><input type="checkbox" name="uses_balance" value="1" checked> Paid — uses the monthly paid leave balance</label>
            <label class="check mt-1"><input type="checkbox" name="is_active" value="1" checked> Active</label>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</dialog>
