<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/leaves')) ?>">Leaves</a> / Types</div><h1>Leave types</h1><p>"Paid" types draw from the monthly paid leave balance; "unpaid" types always deduct salary.</p></div>
    <?php if (can('leaves.manage')): ?><div class="page-actions"><button class="btn btn-primary" type="button" data-open-dialog="type-dialog" data-form-action="<?= e(url('/leaves/types')) ?>" data-fill-name="" data-fill-code="" data-fill-sort-order="0" data-fill-min-notice-hours="12" data-fill-backdate-days="0" data-fill-pay="balance" data-checks='{"is_active":true,"requestable":true}'><?= icon('plus', 'icon icon-sm') ?> Add leave type</button></div><?php endif; ?>
</div>
<div class="card"><div class="table-wrap"><table class="table">
    <thead><tr><th>Name</th><th>Code</th><th>Pay</th><th>Employee requests</th><th class="num">Times used</th><th>Status</th><th></th></tr></thead>
    <tbody><?php foreach ($types as $t): ?>
        <tr><td class="strong"><?= e($t['name']) ?></td><td><?= e($t['code']) ?></td>
            <td><?= $t['always_paid'] ? '<span class="badge badge-purple">Paid — exception (balance not used)</span>' : ($t['uses_balance'] ? '<span class="badge badge-green">Paid (uses balance)</span>' : '<span class="badge badge-orange">Unpaid</span>') ?></td>
            <td class="small"><?= !$t['requestable'] ? 'HR only' : ($t['min_notice_hours'] !== null ? (int) $t['min_notice_hours'] . ' h notice' : 'Any time' . ((int) $t['backdate_days'] ? ', up to ' . (int) $t['backdate_days'] . ' days back' : '')) ?></td>
            <td class="num"><?= (int) $t['used_count'] ?></td><td><?= $t['is_active'] ? status_badge('active') : status_badge('disabled') ?></td>
            <td class="actions"><?php if (can('leaves.manage')): ?>
                <button class="btn btn-xs" type="button" data-open-dialog="type-dialog" data-form-action="<?= e(url('/leaves/types/' . $t['id'])) ?>" data-fill-name="<?= e($t['name']) ?>" data-fill-code="<?= e($t['code']) ?>" data-fill-sort-order="<?= (int) $t['sort_order'] ?>"
                    data-fill-min-notice-hours="<?= e((string) $t['min_notice_hours']) ?>" data-fill-backdate-days="<?= (int) $t['backdate_days'] ?>" data-fill-pay="<?= $t['always_paid'] ? 'exception' : ($t['uses_balance'] ? 'balance' : 'unpaid') ?>" data-checks='<?= e(json_encode(['is_active' => (bool) $t['is_active'], 'requestable' => (bool) $t['requestable']])) ?>'>Edit</button><?php endif; ?></td></tr>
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
            <div class="form-grid">
                <div class="field"><label for="lt_notice">Minimum notice (hours)</label><input id="lt_notice" name="min_notice_hours" type="number" min="0" max="720" placeholder="Empty = any time"><div class="help">Before the working day starts. Casual leave: 12. Leave empty for sick leave.</div></div>
                <div class="field"><label for="lt_back">May be requested up to (days back)</label><input id="lt_back" name="backdate_days" type="number" min="0" max="60" value="0"><div class="help">Only for "any time" types, e.g. sick leave: 7.</div></div>
            </div>
            <div class="field"><label for="lt_pay">Pay</label><select id="lt_pay" name="pay">
                <option value="balance">Paid — uses the monthly paid leave balance (unpaid when the balance runs out)</option>
                <option value="exception">Paid — exception, does NOT use the balance (bad weather, personal matter…; HR gives a reason)</option>
                <option value="unpaid">Unpaid — salary is deducted</option></select></div>
            <label class="check mt-1"><input type="checkbox" name="requestable" value="1" checked> Employees can request it from the portal</label>
            <label class="check mt-1"><input type="checkbox" name="is_active" value="1" checked> Active</label>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</dialog>
