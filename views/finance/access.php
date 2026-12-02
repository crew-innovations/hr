<?php /** @var array $staff @var array $assigned @var array $clients */ ?>
<div class="page-head"><h1>Invoice staff — client access</h1></div>
<div class="alert alert-info mt-2"><?= icon('info') ?><div>An <b>accounts person</b> is a user whose role has <b>only</b> the "Accounts person: make invoices for assigned clients" permission (set it under <a href="<?= e(url('/users')) ?>">Users &amp; Roles</a>). They sign in with 2FA, can make invoices <b>only</b> for the clients you tick below, and never see the money dashboard, turnover, payments or other clients. They can be an employee login too.</div></div>

<?php if (!$staff): ?>
    <div class="card card-body muted">No accounts-only users yet. Create a role with just the "Accounts person" finance permission and assign it to a user (e.g. an employee), then come back to pick their clients.</div>
<?php endif; ?>

<?php foreach ($staff as $u): $mine = $assigned[(int) $u['id']] ?? []; ?>
    <div class="card card-body" style="margin-bottom:14px">
        <form method="post" action="<?= e(url('/finance/access')) ?>"><?= csrf_field() ?>
            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <div>
                    <b><?= e($u['name']) ?></b> <span class="small muted"><?= e($u['employee_name'] ? $u['employee_name'] . ' · ' : '') ?><?= e($u['email']) ?></span>
                    <?php if ((int) ($u['totp_enabled'] ?? 0) === 1): ?><span class="badge badge-green" style="margin-left:6px">2FA on</span><?php else: ?><span class="badge badge-gray" style="margin-left:6px">2FA not set</span><?php endif; ?>
                </div>
                <button class="btn btn-primary btn-xs" type="submit">Save</button>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:6px;margin-top:10px">
                <?php if (!$clients): ?><span class="small muted">No clients yet.</span><?php endif; ?>
                <?php foreach ($clients as $c): ?>
                    <label class="check"><input type="checkbox" name="client_ids[]" value="<?= (int) $c['id'] ?>"<?= in_array((int) $c['id'], $mine, true) ? ' checked' : '' ?>> <?= e($c['name']) ?></label>
                <?php endforeach; ?>
            </div>
        </form>
        <?php if ((int) ($u['totp_enabled'] ?? 0) === 1): ?>
            <form method="post" action="<?= e(url('/finance/access/' . (int) $u['id'] . '/reset-2fa')) ?>" style="margin-top:8px" onsubmit="return confirm('Reset 2FA for <?= e(addslashes($u['name'])) ?>? They will scan a new QR the next time they open finance.')"><?= csrf_field() ?>
                <button class="btn btn-ghost btn-xs" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Reset their 2FA</button>
            </form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
