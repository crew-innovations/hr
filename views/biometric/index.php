<div class="page-head"><div><h1>Biometric integration</h1><p>Manufacturer-independent: devices push punches to the API or are pulled over HTTP. Punches become daily attendance.</p></div>
    <div class="page-actions">
        <form class="inline-form" method="post" action="<?= e(url('/biometric/process')) ?>"><?= csrf_field() ?><button class="btn" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Process pending punches (<?= (int) $pending ?>)</button></form>
        <button class="btn btn-primary" type="button" data-open-dialog="device-dialog" data-form-action="<?= e(url('/biometric/devices')) ?>" data-fill-name="" data-fill-device-identifier="" data-fill-api-url="" data-fill-location=""><?= icon('plus', 'icon icon-sm') ?> Add device</button>
    </div></div>

<?php if ($newKey): ?>
<div class="alert alert-success"><?= icon('key') ?><div style="flex:1"><strong>New API key — copy it now, it will not be shown again.</strong>
    <div style="display:flex;gap:8px;margin-top:8px"><input type="text" id="new-key" readonly value="<?= e($newKey) ?>" style="font-family:monospace"><button class="btn" type="button" data-copy="new-key">Copy</button></div></div></div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-head"><h2>Devices</h2></div>
    <?php if (!$devices): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'fingerprint', 'title' => 'No biometric devices yet', 'text' => 'The machine has not been selected yet — that is fine. Register it here when it arrives; attendance keeps working manually and via CSV until then.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Device</th><th>Device ID</th><th>Mode</th><th class="num">Employees</th><th>Last sync</th><th>Status</th><th></th></tr></thead>
        <tbody><?php foreach ($devices as $d): ?>
            <tr><td class="strong"><?= e($d['name']) ?><div class="small muted"><?= e($d['location'] ?? '') ?></div></td><td><code><?= e($d['device_identifier']) ?></code></td>
                <td><?= $d['driver'] === 'push_api' ? 'Push to API' : 'Pull (HTTP JSON) every ' . (int) $d['sync_frequency_minutes'] . ' min' ?></td><td class="num"><?= (int) $d['employees'] ?></td>
                <td class="small"><?= format_datetime($d['last_sync_at']) ?><div class="muted"><?= e($d['last_sync_status'] ?? '') ?></div></td><td><?= status_badge($d['status']) ?></td>
                <td class="actions">
                    <?php if ($d['driver'] === 'pull_http_json'): ?><form class="inline-form" method="post" action="<?= e(url('/biometric/devices/' . $d['id'] . '/sync')) ?>"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Sync now</button></form><?php endif; ?>
                    <button class="btn btn-xs" type="button" data-open-dialog="device-dialog" data-form-action="<?= e(url('/biometric/devices/' . $d['id'])) ?>" data-fill-name="<?= e($d['name']) ?>" data-fill-device-identifier="<?= e($d['device_identifier']) ?>" data-fill-driver="<?= e($d['driver']) ?>" data-fill-api-url="<?= e($d['api_url'] ?? '') ?>" data-fill-location="<?= e($d['location'] ?? '') ?>" data-fill-status="<?= e($d['status']) ?>" data-fill-sync-frequency-minutes="<?= (int) $d['sync_frequency_minutes'] ?>">Edit</button></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<div class="grid grid-2">
    <div class="card">
        <div class="card-head"><div><h2>API keys</h2><p>For devices or sync agents calling the API</p></div><button class="btn btn-sm" type="button" data-open-dialog="key-dialog"><?= icon('plus', 'icon icon-sm') ?> New key</button></div>
        <?php if (!$keys): ?><div class="card-body muted">No API keys. The API rejects every request without a valid key.</div><?php else: ?>
        <table class="table table-compact"><thead><tr><th>Name</th><th>Key</th><th>Last used</th><th></th></tr></thead><tbody>
            <?php foreach ($keys as $k): ?><tr><td><?= e($k['name']) ?><div class="small muted"><?= e($k['scopes']) ?><?= $k['device_name'] ? ' · ' . e($k['device_name']) : '' ?></div></td><td><code><?= e($k['key_prefix']) ?>…</code></td>
                <td class="small"><?= format_datetime($k['last_used_at']) ?></td>
                <td class="actions"><?php if ($k['revoked_at']): ?><span class="badge badge-gray">Revoked</span><?php else: ?><form class="inline-form" method="post" action="<?= e(url('/biometric/keys/' . $k['id'] . '/revoke')) ?>" data-confirm="Revoke this key? Devices using it will stop syncing."><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Revoke</button></form><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>
    </div>
    <div class="card">
        <div class="card-head"><h2>API endpoints</h2></div>
        <div class="card-body small text-2">
            <p>Send the key as <code>Authorization: Bearer &lt;key&gt;</code> or <code>X-API-Key</code>. HTTPS only.</p>
            <p><b>POST</b> <code><?= e($baseUrl) ?>/api/biometric/logs</code> — raw punches<br><code>{"device_id":"OFFICE-DOOR-1","logs":[{"user_id":"102","timestamp":"2026-09-26 08:57:00","type":"in"}]}</code></p>
            <p><b>POST</b> <code><?= e($baseUrl) ?>/api/attendance/import</code> — daily records<br><code>{"records":[{"employee_id":"CI-0001","date":"2026-09-26","status":"P","check_in":"08:57","check_out":"17:31"}]}</code></p>
            <p><b>POST</b> <code><?= e($baseUrl) ?>/api/attendance/sync</code> — convert pending punches to attendance (also runs automatically via cron).</p>
            <p>Map each employee's <b>Biometric employee ID</b> on their profile. Unmatched IDs are listed below.</p>
        </div>
    </div>
</div>

<?php if ($unmatched): ?>
<div class="card mt-3"><div class="card-head"><div><h2>Unmatched device IDs</h2><p>Punches whose biometric ID is not mapped to an employee</p></div></div>
    <table class="table table-compact"><thead><tr><th>Biometric ID</th><th class="num">Punches</th><th>Last punch</th></tr></thead><tbody>
        <?php foreach ($unmatched as $u): ?><tr><td><code><?= e($u['biometric_user_id']) ?></code></td><td class="num"><?= (int) $u['c'] ?></td><td><?= format_datetime($u['last']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>

<div class="card mt-3"><div class="card-head"><h2>Recent punches</h2></div>
    <?php if (!$recent): ?><div class="card-body muted">No punches received yet.</div><?php else: ?>
    <table class="table table-compact"><thead><tr><th>Time</th><th>Biometric ID</th><th>Employee</th><th>Device</th><th>Type</th><th>Processed</th></tr></thead><tbody>
        <?php foreach ($recent as $r): ?><tr><td class="nowrap"><?= format_datetime($r['punch_time']) ?></td><td><?= e($r['biometric_user_id']) ?></td><td><?= e($r['full_name'] ?? '—') ?></td><td><?= e($r['device_name'] ?? '—') ?></td><td><?= e($r['punch_type']) ?></td><td><?= $r['processed_at'] ? status_badge('completed', 'Yes') : status_badge('pending', 'Pending') ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
</div>

<dialog class="modal" id="device-dialog">
    <form method="post" action="<?= e(url('/biometric/devices')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Biometric device</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="field"><label for="dv_name">Device name</label><input id="dv_name" name="name" required placeholder="Office Door 1"></div>
                <div class="field"><label for="dv_id">Device ID / serial</label><input id="dv_id" name="device_identifier" required></div>
                <div class="field"><label for="dv_driver">Mode</label><select id="dv_driver" name="driver"><option value="push_api">Device pushes to our API</option><option value="pull_http_json">We pull from device HTTP API</option></select></div>
                <div class="field"><label for="dv_status">Status</label><select id="dv_status" name="status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                <div class="field span-2" data-show-when="driver=pull_http_json"><label for="dv_url">Device API URL</label><input id="dv_url" name="api_url" type="url" placeholder="https://device.local/api/logs"></div>
                <div class="field" data-show-when="driver=pull_http_json"><label for="dv_key">Device API key</label><input id="dv_key" name="api_key" type="password" autocomplete="new-password" placeholder="Stored encrypted"></div>
                <div class="field"><label for="dv_freq">Sync every (minutes)</label><input id="dv_freq" name="sync_frequency_minutes" type="number" min="5" max="1440" value="60"></div>
                <div class="field span-2"><label for="dv_loc">Location</label><input id="dv_loc" name="location"></div>
            </div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save device</button></div>
    </form>
</dialog>
<dialog class="modal" id="key-dialog">
    <form method="post" action="<?= e(url('/biometric/keys')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>New API key</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="field"><label for="k_name">Name</label><input id="k_name" name="name" required placeholder="e.g. Office door sync agent"></div>
            <div class="field"><label for="k_dev">Bind to device (optional)</label><select id="k_dev" name="device_id"><option value="">— Any device —</option><?php foreach ($devices as $d): ?><option value="<?= (int) $d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
            <?php foreach ($scopes as $s => $l): ?><label class="check mt-1"><input type="checkbox" name="scopes[]" value="<?= e($s) ?>" checked> <?= e($l) ?></label><?php endforeach; ?>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Create key</button></div>
    </form>
</dialog>
