<?php $d = $defaults; $ok = !in_array(false, array_map(fn ($r) => $r['ok'] || in_array($r['detail'], ['recommended', 'optional — CSV works without it'], true), $requirements), true); ?>
<div class="card" style="max-width:760px;width:100%">
    <div class="card-head"><div style="display:flex;gap:12px;align-items:center"><img src="<?= e(asset('img/logo.png')) ?>" alt="" style="height:40px"><div><h2>Install Crew HR</h2><p>One-time setup. The installer disables itself when finished.</p></div></div></div>
    <div class="card-body">
        <h3 class="mb-2">1. Server requirements</h3>
        <table class="table table-compact"><tbody><?php foreach ($requirements as $r): ?>
            <tr><td><?= e($r['label']) ?></td><td class="small muted"><?= e($r['detail']) ?></td><td class="num"><?= $r['ok'] ? status_badge('completed', 'OK') : ($r['detail'] === 'recommended' || str_starts_with($r['detail'], 'optional') ? status_badge('pending', 'Missing') : status_badge('failed', 'Missing')) ?></td></tr>
        <?php endforeach; ?></tbody></table>
        <?php if (!$envWritable): ?><div class="alert alert-warning mt-2"><?= icon('alert') ?><div>The application folder is not writable, so <code>.env</code> cannot be created automatically. You'll be shown its content to upload manually.</div></div><?php endif; ?>
        <?php if (!empty($envContent)): ?>
            <div class="alert alert-info mt-2"><?= icon('info') ?><div style="flex:1">Create <code>.env</code> in the application root with:<textarea readonly rows="12" style="font-family:monospace;font-size:12px;margin-top:8px"><?= e($envContent) ?></textarea></div></div>
        <?php endif; ?>
        <?= error_for('requirements') ?>
    </div>
    <form method="post" action="<?= e(url('/install')) ?>" autocomplete="off">
        <?= csrf_field() ?>
        <div class="form-section">
            <div class="form-section-title">2. Database</div>
            <div class="form-section-desc">Create a MySQL database and user in hPanel → Databases first.</div>
            <div class="form-grid">
                <div class="field"><label for="db_host">Host</label><input id="db_host" name="db_host" required value="<?= e(old('db_host', $d['db_host'])) ?>" class="<?= has_error('db_host') ?>"><?= error_for('db_host') ?></div>
                <div class="field"><label for="db_port">Port</label><input id="db_port" name="db_port" required value="<?= e(old('db_port', $d['db_port'])) ?>"></div>
                <div class="field"><label for="db_database">Database name</label><input id="db_database" name="db_database" required value="<?= e(old('db_database', $d['db_database'])) ?>" class="<?= has_error('db_database') ?>"><?= error_for('db_database') ?></div>
                <div class="field"><label for="db_username">Database user</label><input id="db_username" name="db_username" required value="<?= e(old('db_username', $d['db_username'])) ?>" class="<?= has_error('db_username') ?>"><?= error_for('db_username') ?></div>
                <div class="field span-2"><label for="db_password">Database password</label><input id="db_password" type="password" name="db_password" autocomplete="new-password"></div>
            </div>
        </div>
        <div class="form-section">
            <div class="form-section-title">3. Company</div>
            <div class="form-grid">
                <div class="field"><label for="company_name">Company name</label><input id="company_name" name="company_name" required value="<?= e(old('company_name', 'CREW INNOVATIONS')) ?>"></div>
                <div class="field"><label for="company_address">Address</label><input id="company_address" name="company_address" value="<?= e(old('company_address', 'Faisalabad, Pakistan')) ?>"></div>
                <div class="field span-2"><label for="app_url">Application URL</label><input id="app_url" name="app_url" required value="<?= e(old('app_url', $d['app_url'])) ?>" class="<?= has_error('app_url') ?>"><?= error_for('app_url') ?></div>
            </div>
        </div>
        <div class="form-section">
            <div class="form-section-title">4. Administrator account</div>
            <div class="form-grid">
                <div class="field"><label for="admin_name">Full name</label><input id="admin_name" name="admin_name" required value="<?= e(old('admin_name')) ?>" class="<?= has_error('admin_name') ?>"><?= error_for('admin_name') ?></div>
                <div class="field"><label for="admin_email">Email</label><input id="admin_email" type="email" name="admin_email" required value="<?= e(old('admin_email')) ?>" class="<?= has_error('admin_email') ?>"><?= error_for('admin_email') ?></div>
                <div class="field"><label for="admin_password">Password</label><input id="admin_password" type="password" name="admin_password" required autocomplete="new-password" class="<?= has_error('admin_password') ?>"><?= error_for('admin_password') ?><div class="help">10+ characters, letters and numbers.</div></div>
                <div class="field"><label for="admin_password_confirmation">Confirm password</label><input id="admin_password_confirmation" type="password" name="admin_password_confirmation" required autocomplete="new-password"></div>
            </div>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit" <?= $ok ? '' : 'disabled' ?>>Install</button></div>
    </form>
</div>
