<?php
$days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
?>
<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/settings')) ?>">Settings</a> / <?= e($groups[$group][0]) ?></div><h1><?= e($groups[$group][0]) ?> settings</h1><p><?= e($groups[$group][1]) ?></p></div></div>
<div class="card">
    <nav class="tabs"><?php foreach ($groups as $k => [$l]): ?><a href="<?= e(url('/settings/' . $k)) ?>" class="<?= $k === $group ? 'active' : '' ?>"><?= e($l) ?></a><?php endforeach; ?></nav>
    <?php if ($group === 'sign_in' && $otherNetworks): ?>
    <div class="card-body network-alert" id="other-networks">
        <div class="alert alert-warning" style="margin:0"><?= icon('alert') ?><div style="flex:1">
            <b>Employees could not sign in from a network that is not in the office list.</b> If the office internet was restarted, the office probably has a new address: choose <b>Use as office network</b>.
            <div class="table-wrap mt-2"><table class="table table-compact">
                <thead><tr><th>Network (IP)</th><th>Who tried</th><th class="num">Tries</th><th>Last try</th><th></th></tr></thead>
                <tbody><?php foreach ($otherNetworks as $n): ?>
                    <tr><td><code><?= e($n['ip']) ?></code><?= $n['ip'] === $currentIp ? ' <span class="badge badge-blue">your network now</span>' : '' ?></td>
                        <td class="small"><?= e($n['employees']) ?></td><td class="num"><?= (int) $n['attempts'] ?></td><td class="small nowrap"><?= e(format_datetime($n['last_at'])) ?></td>
                        <td class="actions nowrap">
                            <form method="post" action="<?= e(url('/settings/office-network')) ?>" style="display:inline" data-confirm="Make <?= e($n['ip']) ?> the office network? The old single addresses are removed."><?= csrf_field() ?><input type="hidden" name="ip" value="<?= e($n['ip']) ?>"><input type="hidden" name="mode" value="replace"><button class="btn btn-xs btn-primary" type="submit">Use as office network</button></form>
                            <form method="post" action="<?= e(url('/settings/office-network')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="ip" value="<?= e($n['ip']) ?>"><input type="hidden" name="mode" value="add"><button class="btn btn-xs" type="submit" title="Keep the old addresses too (e.g. a second office connection)">Add</button></form>
                        </td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <div class="small muted">Only use a network you recognise. People working from home or on mobile data also appear here.</div>
        </div></div>
    </div>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/settings/' . $group)) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="card-body">
            <?php if (in_array($group, ['payroll', 'attendance', 'leave'], true)): ?>
                <div class="alert alert-info"><?= icon('info') ?><div>Changes apply to payrolls calculated from now on. Finalized payrolls keep the settings they were calculated with; open payrolls are flagged for recalculation.</div></div>
            <?php endif; ?>
            <?php if ($group === 'sign_in' && $behindProxy): ?>
                <div class="alert alert-error"><?= icon('alert') ?><div><b>A CDN or proxy seems to be in front of this site</b>: it reports a different visitor address (<code><?= e($proxy['forwarded_for'] ?: $proxy['cf_ip']) ?></code>) from the one the server sees (<code><?= e($proxy['remote']) ?></code>).
                    In Hostinger go to <b>Performance → CDN</b> for hr.crewinnovations.tech, make sure it is <b>off</b>, wait 10 minutes and reload this page. If you just turned it off, it can take a few minutes to take effect.</div></div>
            <?php endif; ?>
            <?php if ($group === 'sign_in'): ?>
                <div class="alert alert-info"><?= icon('info') ?><div style="flex:1"><b>Your current IP address is <code><?= e($currentIp) ?></code>.</b> Open this page on a device connected to the <b>office Wi-Fi</b> and add the IP shown here. Home and mobile-data connections will then be refused.
                    <?php if (!$currentAllowed): ?><br><button class="btn btn-xs mt-1" type="button" data-append-ip="<?= e($currentIp) ?>">Add <?= e($currentIp) ?> to the list</button><?php else: ?><br><span class="badge badge-green mt-1">✓ This network is already in the list</span><?php endif; ?>
                    <?php foreach ($resolvedHosts as $host => $ips): ?><br><span class="small"><?= icon('check-circle', 'icon icon-sm') ?> <code><?= e($host) ?></code> points to <code><?= e($ips ? implode(', ', $ips) : 'nothing yet') ?></code> right now (checked every 5 minutes).</span><?php endforeach; ?>
                    <details class="small mt-1"<?= !$resolvedHosts ? '' : '' ?>><summary><b>Office internet address changes when the router restarts?</b></summary>
                        <p class="mt-1">Most home and small-office connections get a new address after a restart. Two ways to stop this breaking sign-in:</p>
                        <ol>
                            <li><b>Automatic (recommended):</b> turn on <b>Dynamic DNS (DDNS)</b> in your router (TP-Link, Huawei, ZTE… usually under <i>Network → Dynamic DNS</i>; free names from No-IP or DynDNS) and type that name, e.g. <code>crewoffice.ddns.net</code>, in the list below. The router keeps the name up to date and sign-in follows it automatically.</li>
                            <li><b>Ask your internet provider for a static IP</b> (PTCL, Nayatel, StormFiber and others offer it for a small monthly fee).</li>
                        </ol>
                        <p>Until then, whenever an employee is blocked because of a new address, HR gets a notification and can switch the office network with one click on this page.</p>
                    </details>
                    <details class="small mt-1"><summary>Connection details (for troubleshooting)</summary>
                        Server sees: <code><?= e($proxy['remote']) ?></code> · X-Forwarded-For: <code><?= e($proxy['forwarded_for'] ?: '—') ?></code> · X-Real-IP: <code><?= e($proxy['real_ip'] ?: '—') ?></code><?= $proxy['cf_ip'] ? ' · CF: <code>' . e($proxy['cf_ip']) . '</code>' : '' ?> · Used for sign-in: <b><code><?= e($proxy['detected']) ?></code></b>
                    </details></div></div>
            <?php endif; ?>
            <?php if ($group === 'integrations'): ?>
                <div class="alert alert-info"><?= icon('info') ?><div><b>Connect Slack in 2 minutes:</b> in Slack open <b>Apps → Incoming Webhooks</b> (or create an app at api.slack.com/apps → Incoming Webhooks), choose a channel such as <b>#attendance</b> and paste the webhook URL below.
                    For direct messages to employees (“You are late today”), add a <b>bot token</b> with the <code>chat:write</code> scope and enter each employee's <b>Slack member ID</b> on their profile (Slack → profile → ⋮ → Copy member ID).
                    Messages are sent in the background every minute, so Slack never slows down sign-in.</div></div>
            <?php endif; ?>
            <?php if ($group === 'email'): ?>
                <div class="alert alert-info"><?= icon('info') ?><div><b>Hostinger Email:</b> host <code>smtp.hostinger.com</code>, port <code>465</code>, encryption <code>SSL/TLS</code>, username = the full mailbox address (e.g. hr@crewinnovations.tech) and its password.</div></div>
            <?php endif; ?>
            <?php if ($group === 'remote' && $gdrive): ?>
                <div class="alert <?= $gdrive->connected() ? 'alert-success' : 'alert-info' ?>"><?= icon($gdrive->connected() ? 'check-circle' : 'info') ?><div style="flex:1">
                    <b>Google Drive storage</b> — store screenshots in your own Google account (free 15 GB). See <b>docs/REMOTE_STORAGE.md</b> for the full setup.
                    <?php if ($gdrive->connected()): ?>
                        <div class="mt-1"><span class="badge badge-green">✓ Connected</span> New screenshots go to your Drive (folder <b>Crew Screenshots</b>). Set <b>Where screenshots are stored</b> below to <b>Google Drive</b> and save.</div>
                        <form method="post" action="<?= e(url('/settings/gdrive/disconnect')) ?>" class="mt-2" data-confirm="Disconnect Google Drive? New screenshots will go back to this server."><?= csrf_field() ?><button class="btn btn-sm btn-danger" type="submit">Disconnect Google Drive</button></form>
                    <?php else: ?>
                        <ol class="mt-1 small" style="margin:6px 0 0 18px">
                            <li>In Google Cloud Console enable the <b>Google Drive API</b> and create an <b>OAuth client (Web application)</b>.</li>
                            <li>Add this exact <b>Authorised redirect URI</b>: <code style="word-break:break-all"><?= e($gdrive->redirectUri()) ?></code></li>
                            <li>Paste the client ID and secret in the fields below and press <b>Save settings</b>.</li>
                            <li>Then come back and press <b>Connect Google Drive</b>.</li>
                        </ol>
                        <?php if ($gdrive->configured()): ?>
                            <a class="btn btn-sm btn-primary mt-2" href="<?= e(url('/settings/gdrive/connect')) ?>"><?= icon('link', 'icon icon-sm') ?> Connect Google Drive</a>
                        <?php else: ?>
                            <div class="small muted mt-1">Enter the client ID and secret below and save first.</div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div></div>
            <?php endif; ?>
            <div class="form-grid">
            <?php foreach ($definitions as $key => $def):
                if (!empty($def['hidden'])) { continue; }
                $value = old($key, $values[$key]);
                $wide = in_array($def['type'], ['text', 'iplist'], true) || $key === 'weekend_days';
                ?>
                <div class="field<?= $wide ? ' span-2' : '' ?>">
                    <?php if ($def['type'] === 'bool'): ?>
                        <label class="check" style="margin-top:26px"><input type="checkbox" name="<?= e($key) ?>" value="1"<?= checked((string) $value === '1') ?>> <?= e($def['label']) ?></label>
                    <?php else: ?>
                        <label for="<?= e($key) ?>"><?= e($def['label']) ?></label>
                        <?php if ($def['type'] === 'select'): ?>
                            <select id="<?= e($key) ?>" name="<?= e($key) ?>"><?php foreach ($def['options'] as $ov => $ol): ?><option value="<?= e($ov) ?>"<?= selected($ov, $value) ?>><?= e($ol) ?></option><?php endforeach; ?></select>
                        <?php elseif ($def['type'] === 'iplist'): ?>
                            <textarea id="<?= e($key) ?>" name="<?= e($key) ?>" rows="3" placeholder="e.g. 203.0.113.25" class="<?= has_error($key) ?>" style="font-family:monospace"><?= e($value) ?></textarea>
                        <?php elseif ($def['type'] === 'text'): ?>
                            <textarea id="<?= e($key) ?>" name="<?= e($key) ?>" rows="<?= $key === 'payslip_email_body' ? 11 : 3 ?>"><?= e($value) ?></textarea>
                        <?php elseif ($def['type'] === 'weekdays'):
                            $selectedDays = array_map('intval', explode(',', (string) $value)); ?>
                            <div style="display:flex;gap:14px;flex-wrap:wrap"><?php foreach ($days as $n => $l): ?><label class="check"><input type="checkbox" name="weekend_days[]" value="<?= $n ?>"<?= checked(in_array($n, $selectedDays, true)) ?>> <?= $l ?></label><?php endforeach; ?></div>
                        <?php elseif ($def['type'] === 'file'): ?>
                            <div style="display:flex;gap:14px;align-items:center"><img src="<?= e(url('/branding/logo')) ?>?v=<?= e(substr(md5((string) $values[$key]), 0, 6)) ?>" alt="Current logo" style="height:48px;border:1px solid var(--border);border-radius:8px;padding:4px;background:#fff">
                                <input type="file" id="<?= e($key) ?>" name="<?= e($key) ?>" accept="image/png,image/jpeg,image/webp"></div>
                            <?php if ($values[$key]): ?><label class="check mt-1"><input type="checkbox" name="remove_<?= e($key) ?>" value="1"> Use the default logo</label><?php endif; ?>
                        <?php elseif ($def['type'] === 'password'): ?>
                            <?php $isSet = $key === 'smtp_password' ? $passwordSet : !empty($secretSet[$key]); ?>
                            <input type="password" id="<?= e($key) ?>" name="<?= e($key) ?>" autocomplete="new-password" class="<?= has_error($key) ?>" placeholder="<?= $isSet ? '•••••••• (saved — type to replace)' : 'Not set' ?>">
                            <?php if ($isSet && $key !== 'smtp_password'): ?><label class="check mt-1 small"><input type="checkbox" name="clear_<?= e($key) ?>" value="1"> Remove</label><?php endif; ?>
                        <?php else: ?>
                            <input type="<?= $def['type'] === 'int' || $def['type'] === 'days' ? 'number' : ($def['type'] === 'time' ? 'time' : ($def['type'] === 'email' ? 'email' : 'text')) ?>"
                                <?= $def['type'] === 'days' ? 'step="0.5" min="0" max="31"' : '' ?> <?= $def['type'] === 'int' ? 'step="1" min="0"' : '' ?>
                                id="<?= e($key) ?>" name="<?= e($key) ?>" value="<?= e($value) ?>" class="<?= has_error($key) ?>"<?= $key === 'office_location' ? ' placeholder="e.g. 31.418715, 73.079109" inputmode="decimal"' : '' ?>>
                        <?php endif; ?>
                        <?php if ($key === 'office_location'):
                            $officeLoc = App\Services\WebAttendanceService::parseLocation((string) $value); ?>
                            <div class="mt-1" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                                <button class="btn btn-sm" type="button" data-fill-location="office_location"><?= icon('map-pin', 'icon icon-sm') ?> Use my current location</button>
                                <?php if ($officeLoc): ?><a class="btn btn-sm" target="_blank" rel="noopener noreferrer" href="https://www.google.com/maps?q=<?= e($officeLoc[0] . ',' . $officeLoc[1]) ?>">Check on map</a><?php endif; ?>
                                <span class="small muted" data-location-status></span>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?= error_for($key) ?>
                    <?php if (!empty($def['help'])): ?><div class="help"><?= e($def['help']) ?></div><?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save settings</button></div>
    </form>
</div>
<?php if ($group === 'portal' && $pushStatus): ?>
<div class="card mt-3" id="push-status">
    <div class="card-head"><div><h2><?= icon('bell', 'icon') ?> Phone notifications</h2><p class="small muted"><?= (int) $pushStatus['devices'] ?> device(s) of <?= (int) $pushStatus['users'] ?> user(s) can receive notifications.</p></div>
        <button class="btn btn-sm btn-primary" type="button" data-push-enable data-push-test><?= icon('send', 'icon icon-sm') ?> Turn on &amp; send a test to me</button></div>
    <div class="card-body">
        <div class="push-checks"><?php foreach ($pushStatus['checks'] as $label => $ok): ?><span class="badge badge-<?= $ok ? 'green' : 'red' ?>"><?= $ok ? '✓' : '✗' ?> <?= e($label) ?></span> <?php endforeach; ?></div>
        <?php if ($pushStatus['recent']): ?>
        <div class="table-wrap mt-2"><table class="table table-compact">
            <thead><tr><th>Sent</th><th>To</th><th>Notification</th><th>Result</th></tr></thead>
            <tbody><?php foreach ($pushStatus['recent'] as $m): ?>
                <tr><td class="nowrap small"><?= e(format_datetime($m['created_at'])) ?></td><td class="small"><?= e($m['name']) ?></td><td class="small"><?= e($m['title']) ?></td>
                    <td class="small"><?= $m['status'] === 'sent' ? '<span class="badge badge-green">Delivered</span>' : ($m['status'] === 'pending' ? '<span class="badge badge-amber">Waiting</span>' : '<span class="badge badge-red">Failed</span>') ?><?php if ($m['error']): ?><div class="muted"><?= e($m['error']) ?></div><?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php else: ?><p class="small muted mt-2">No notifications sent to phones yet.</p><?php endif; ?>
        <p class="small muted mt-2">The test is sent straight away and shows what Google / Apple answered. "Delivered" means the phone's push service accepted it; if it still does not appear, notifications for Crew (or Chrome) are turned off on that phone, or battery saver / Do Not Disturb is on.</p>
    </div>
</div>
<?php endif; ?>
<?php if ($group === 'integrations'): ?>
<form class="card mt-3" method="post" action="<?= e(url('/settings/test-slack')) ?>">
    <?= csrf_field() ?>
    <div class="card-head"><div><h2>Send a test message</h2><p>Save the settings first. The test goes to the channel, and to you by DM if your employee profile has a Slack member ID.</p></div>
        <button class="btn" type="submit"><?= icon('send', 'icon icon-sm') ?> Send test</button></div>
</form>
<?php endif; ?>
<?php if ($group === 'email'): ?>
<form class="card mt-3" method="post" action="<?= e(url('/settings/test-email')) ?>">
    <?= csrf_field() ?>
    <div class="card-head"><div><h2>Send a test email</h2><p>Save the settings first, then send a test.</p></div></div>
    <div class="card-body" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
        <div style="flex:1;min-width:240px"><label for="to">Recipient</label><input type="email" id="to" name="to" required value="<?= e(auth_user()['email'] ?? '') ?>"></div>
        <button class="btn" type="submit"><?= icon('send', 'icon icon-sm') ?> Send test</button>
    </div>
</form>
<?php endif; ?>
