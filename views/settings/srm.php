<?php
/** @var bool $enabled @var string $baseUrl @var string $keyMasked @var bool $hasKey @var string $webhookUrl
 * @var array $pilotIds @var array $employees @var ?array $readiness @var array $log @var array $days */
$pilot = array_flip(array_map('intval', $pilotIds));
$fmt = static fn ($t) => $t ? e(date('d M H:i', strtotime((string) $t))) : '';
?>
<div class="page-head"><h1>Crew SRM integration</h1></div>
<p class="muted" style="max-width:720px">Links the HR portal with the Crew SRM (sales system): one login for both, and the SRM's daily-target attendance applied to HR. Everything here is off until you switch it on, and it only affects the employees you add to the <b>SRM employees</b> list below (your business developers).</p>

<div class="fin-split">
    <div class="card card-body">
        <form method="post" action="<?= e(url('/settings/srm')) ?>"><?= csrf_field() ?>
            <label class="switch-row" style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
                <input type="checkbox" name="srm_enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                <span><b>Use the SRM</b> — when off, nothing runs (no sign-out gate, no sync, no jobs); the webhook answers 200 and stores nothing.</span>
            </label>
            <div class="field"><label for="srm_base_url">SRM API base URL</label>
                <input id="srm_base_url" name="srm_base_url" value="<?= e($baseUrl) ?>" maxlength="190"></div>
            <div class="field"><label for="srm_api_key">API key <span class="muted small">(starts with srmhr_; stored encrypted, shown masked)</span></label>
                <input id="srm_api_key" name="srm_api_key" autocomplete="off" placeholder="<?= $hasKey ? e($keyMasked) . ' — leave to keep' : 'paste the srmhr_… key' ?>"></div>
            <div class="field"><label>Webhook URL <span class="muted small">(paste this into the SRM)</span></label>
                <input value="<?= e($webhookUrl) ?>" readonly onclick="this.select()"></div>

            <h3 style="margin:16px 0 6px">SRM employees (business developers)</h3>
            <p class="small muted">Tick the people who use the SRM. Only these are synced and gated — everyone else is ignored.</p>
            <div class="table-scroll" style="max-height:260px;overflow:auto;border:1px solid var(--border,#eee);border-radius:8px;padding:8px">
                <?php foreach ($employees as $emp): ?>
                    <label style="display:flex;align-items:center;gap:8px;padding:3px 0">
                        <input type="checkbox" name="pilot_ids[]" value="<?= (int) $emp['id'] ?>" <?= isset($pilot[(int) $emp['id']]) ? 'checked' : '' ?>>
                        <span><?= e($emp['full_name']) ?> <span class="muted small"><?= e($emp['employee_code']) ?></span></span>
                    </label>
                <?php endforeach; ?>
                <?php if (!$employees): ?><span class="muted small">No active employees.</span><?php endif; ?>
            </div>
            <button class="btn btn-primary btn-block" type="submit" style="margin-top:12px">Save settings</button>
        </form>
        <div style="display:flex;gap:8px;margin-top:10px">
            <form method="post" action="<?= e(url('/settings/srm/test')) ?>"><?= csrf_field() ?><button class="btn">Test connection</button></form>
            <form method="post" action="<?= e(url('/settings/srm/sync-now')) ?>"><?= csrf_field() ?><button class="btn">Sync now</button></form>
        </div>
    </div>

    <div class="card card-body">
        <h2 style="margin-top:0">SRM login readiness</h2>
        <?php if ($readiness === null): ?>
            <p class="small muted">Turn the module on and set the API key to see how many passwords have reached the SRM.</p>
        <?php else: ?>
            <p style="font-size:22px;margin:4px 0"><b><?= (int) $readiness['sent'] ?></b> of <b><?= (int) $readiness['total'] ?></b> employees have sent their password to the SRM.</p>
            <?php if ($readiness['waiting']): ?>
                <p class="small"><b>Still waiting:</b> <?= e(implode(', ', array_slice($readiness['waiting'], 0, 40))) ?>.</p>
                <p class="small muted">To finish: ask these people to sign in to HR once, or reset their password. The SRM sign-in page switches to email + password by itself once everyone (except the Super Admin) has sent theirs.</p>
            <?php else: ?>
                <p class="small" style="color:var(--green,#128a3a)">All set — the SRM uses the HR email + password.</p>
            <?php endif; ?>
            <?php foreach ($readiness['problems'] as $p): ?><p class="small" style="color:#b23"><?= e($p) ?></p><?php endforeach; ?>
        <?php endif; ?>

        <h3 style="margin:16px 0 6px">Recent sync log</h3>
        <div class="table-scroll" style="max-height:220px;overflow:auto"><table class="table"><thead><tr><th>When</th><th>Action</th><th>Result</th></tr></thead><tbody>
            <?php foreach ($log as $l): ?>
                <tr><td class="small"><?= $fmt($l['created_at']) ?></td><td class="small"><?= e($l['action']) ?><?= $l['email'] ? '<div class="muted">' . e($l['email']) . '</div>' : '' ?></td>
                    <td class="small"><?= $l['ok'] ? '<span class="badge badge-green">ok</span>' : '<span class="badge badge-gray">' . e((string) ($l['error_code'] ?: 'fail')) . '</span>' ?><?= $l['message'] ? '<div class="muted">' . e((string) $l['message']) . '</div>' : '' ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$log): ?><tr><td colspan="3" class="muted small">No activity yet.</td></tr><?php endif; ?>
        </tbody></table></div>
    </div>
</div>

<?php if (!empty($diffs)): ?>
<div class="card card-body" style="margin-top:16px">
    <h2 style="margin-top:0">Checks — differences to fix</h2>
    <p class="small muted">The HR record and the SRM disagree on these days. Press Fix to re-apply the SRM result.</p>
    <div class="table-scroll" style="overflow:auto"><table class="table"><thead><tr><th>Date</th><th>Employee</th><th>Issue</th><th></th></tr></thead><tbody>
        <?php foreach ($diffs as $x): ?>
            <tr><td><?= e(date('d M', strtotime((string) $x['date']))) ?></td><td><?= e($x['employee']) ?></td><td class="small"><?= e($x['issue']) ?></td>
                <td style="text-align:right"><form class="inline-form" method="post" action="<?= e(url('/settings/srm/fix')) ?>"><?= csrf_field() ?><input type="hidden" name="srm_day_id" value="<?= e($x['srm_day_id']) ?>"><button class="btn btn-xs">Fix</button></form></td></tr>
        <?php endforeach; ?>
    </tbody></table></div>
</div>
<?php endif; ?>

<?php if ($firstLink !== null && ($firstLink['srm_only'] || $firstLink['hr_only'] || $firstLink['error'])): ?>
<div class="card card-body" style="margin-top:16px">
    <h2 style="margin-top:0">Link check (first-time setup)</h2>
    <?php if ($firstLink['error']): ?><p class="small" style="color:#b23"><?= e($firstLink['error']) ?></p><?php endif; ?>
    <div class="fin-split">
        <div>
            <h3 style="margin:6px 0">SRM accounts with no HR employee</h3>
            <?php if (!$firstLink['srm_only']): ?><p class="small muted">None.</p><?php endif; ?>
            <?php foreach ($firstLink['srm_only'] as $s): ?><div class="small"><?= e($s['name'] ?: $s['email']) ?> <span class="muted"><?= e($s['email']) ?></span><?= !empty($s['protected']) ? ' <span class="badge badge-gray">SRM super admin</span>' : '' ?></div><?php endforeach; ?>
        </div>
        <div>
            <h3 style="margin:6px 0">SRM employees with no SRM account yet</h3>
            <?php if (!$firstLink['hr_only']): ?><p class="small muted">None.</p><?php endif; ?>
            <?php foreach ($firstLink['hr_only'] as $h): ?><div class="small"><?= e($h['name']) ?> <span class="muted"><?= e((string) $h['email']) ?></span></div><?php endforeach; ?>
        </div>
    </div>
    <p class="small muted" style="margin-top:8px">Fix a mismatch by setting the employee's email in HR to their SRM email (or ask the SRM owner). Never create a second SRM account for someone who already has one.</p>
</div>
<?php endif; ?>

<div class="card card-body" style="margin-top:16px">
    <h2 style="margin-top:0">Recent SRM attendance days</h2>
    <div class="table-scroll" style="overflow:auto"><table class="table"><thead><tr><th>Date</th><th>Employee</th><th>Target</th><th>Sent</th><th>Result</th><th>Mark</th><th>Applied to HR</th></tr></thead><tbody>
        <?php foreach ($days as $d): ?>
            <tr><td><?= e(date('d M', strtotime((string) $d['srm_date']))) ?></td>
                <td><?= e($d['full_name'] ?? $d['email']) ?></td>
                <td><?= e((string) $d['target']) ?></td><td><?= e((string) $d['submitted']) ?></td>
                <td><?= e((string) $d['result']) ?><?= $d['warning'] ? ' <span class="badge badge-amber">warn ' . (int) $d['warning'] . '</span>' : '' ?><?= (int) $d['half_day'] ? ' <span class="badge badge-gray">½</span>' : '' ?></td>
                <td><?= e((string) $d['srm_mark']) ?></td>
                <td class="small"><?= (int) $d['applied'] ? 'downgraded' : '—' ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$days): ?><tr><td colspan="7" class="muted small">No SRM days received yet.</td></tr><?php endif; ?>
    </tbody></table></div>
</div>
