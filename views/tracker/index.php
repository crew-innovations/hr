<?php
/**
 * HR: remote workers' tracked time and screenshots.
 * @var string $date @var list<array> $rows @var ?array $employee @var list<array> $shots @var list<array> $sessions
 * @var int $fullDay @var int $keepHours @var bool $enabled
 */
use App\Models\AttendanceStatus;

$fmt = static fn (int $s) => intdiv($s, 3600) . 'h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
$time = static fn (?string $t) => $t ? date('h:i A', strtotime($t)) : '—';
$ends = ['stopped' => 'Stopped', 'share_stopped' => 'Stopped sharing', 'closed' => 'App closed', 'office_end' => 'Shift over', 'lost' => 'Connection lost / PC off', 'replaced' => 'Continued on another computer'];
?>
<div class="page-head">
    <div><h1>Remote workers</h1><p>Time, activity and random screenshots captured by the <b>Crew Tracker</b> desktop app on each worker&rsquo;s computer. Screenshots are deleted after <?= (int) $keepHours ?> hours — download the ZIP to keep them.</p></div>
    <div class="page-actions">
        <form method="get" action="<?= e(url('/tracker')) ?>" class="inline-form">
            <?php if ($employee): ?><input type="hidden" name="employee_id" value="<?= (int) $employee['id'] ?>"><?php endif; ?>
            <input type="date" name="date" value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>" data-autosubmit aria-label="Date">
        </form>
        <?php if (can('attendance.edit')): ?><form method="post" action="<?= e(url('/tracker/update-all')) ?>" style="display:inline" data-confirm="Send the latest Crew Tracker to all employees? Their apps update by themselves within about 2 minutes — no reinstall."><?= csrf_field() ?><button class="btn" type="submit" title="Push the newest tracker to everyone"><?= icon('refresh') ?> Update all trackers</button></form><?php endif; ?>
        <a class="btn" href="<?= e(url('/tracker/wfh')) ?>"><?= icon('home') ?> Work from home</a>
        <a class="btn" href="<?= e(url('/tracker/agent-app')) ?>"><?= icon('download') ?> Crew Tracker app</a>
        <a class="btn btn-primary" href="<?= e(url('/tracker/zip', ['date' => $date] + ($employee ? ['employee_id' => $employee['id']] : []))) ?>"><?= icon('download') ?> Download ZIP<?= $employee ? '' : ' (everyone)' ?></a>
    </div>
</div>
<?php if (!$enabled): ?><div class="alert alert-warning">The time tracker is switched off (Settings → Remote work).</div><?php endif; ?>
<?php $storeLabel = ['server' => 'This server', 's3' => 'External storage (S3 / Cloudflare R2)', 'gdrive' => 'Google Drive'][$storageMode ?? 'server'] ?? 'This server'; ?>
<div class="small muted" style="margin:-4px 0 12px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <span>Screenshots are stored in: <b><?= e($storeLabel) ?></b><?php if (($storageMode ?? 'server') === 'server'): ?> · <a href="<?= e(url('/settings/remote')) ?>">change</a><?php else: ?> <span class="badge badge-green">off this server</span><?php endif; ?></span>
    <?php if (can('attendance.edit')): ?><form method="post" action="<?= e(url('/tracker/storage-test')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-xs" type="submit"><?= icon('check-circle', 'icon icon-sm') ?> Test storage now</button></form><?php endif; ?>
</div>
<?php if (!empty($issues)): ?>
<div class="card mb-2" style="border-left:4px solid var(--red,#dc2626)">
    <div class="card-head"><h2><?= icon('alert') ?> Tracker issues (<?= count($issues) ?>)</h2></div>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Employee</th><th>Problem</th><th>How to fix</th><th></th></tr></thead>
        <tbody><?php foreach ($issues as $is): $emp = $is['employee']; ?>
            <tr><td class="strong nowrap"><?= e($emp['full_name']) ?><div class="small muted"><?= $is['at'] ? e(date('d M, h:i A', strtotime($is['at']))) : '' ?></div></td>
                <td class="small" style="max-width:320px;white-space:normal"><?= e($is['problem']) ?></td>
                <td class="small" style="max-width:380px;white-space:normal"><?= e($is['fix']) ?></td>
                <td class="actions nowrap"><?php if (can('attendance.edit')): ?>
                    <form method="post" action="<?= e(url('/tracker/' . $emp['id'] . '/restart')) ?>" style="display:inline" data-confirm="Restart the tracker for <?= e($emp['full_name']) ?>?"><?= csrf_field() ?><button class="btn btn-xs btn-primary" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Restart tracker</button></form>
                    <form method="post" action="<?= e(url('/tracker/' . $emp['id'] . '/resolve')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-xs" type="submit"><?= icon('check', 'icon icon-sm') ?> Resolved</button></form>
                <?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <div class="card-body small muted" style="border-top:1px solid var(--border)">Every problem is also saved in the audit log. "Restart tracker" makes their app start a fresh session by itself; "New token" (below) if their token was lost.</div>
</div>
<?php endif; ?>
<?php if (!empty($newToken)): ?>
<div class="alert alert-success">
    <?= icon('key') ?>
    <div style="flex:1">
        <b>Tracker token for <?= e($newToken['employee']) ?> — copy it now, it is shown only once.</b>
        <p class="small" style="margin:6px 0">Open the <b>Crew Tracker</b> app on <?= e($newToken['employee']) ?>&rsquo;s computer, paste this token and the site address, then press <b>Start</b>. Keep it secret — anyone with it can track as this employee.</p>
        <code style="display:block;word-break:break-all;background:#fff;border:1px solid var(--border);border-radius:6px;padding:8px 10px;font-size:13px"><?= e($newToken['token']) ?></code>
    </div>
</div>
<?php endif; ?>

<?php if (can('attendance.edit') && (!empty($officeAgents) || !empty($officeNoAgent))): ?>
<div class="card mb-2">
    <div class="card-head"><h2><?= icon('camera') ?> Office spot-check <span class="small muted">(silent — tracker can be off; the employee is not shown anything)</span></h2></div>
    <div class="card-body">
        <p class="small muted" style="margin:0 0 10px">For office computers that have the Crew Tracker set up and running in the background. Press <b>Take screenshot</b> — it is captured silently within about a minute and appears under the person&rsquo;s screenshots. Nothing shows on their screen.</p>
        <?php if (!empty($officeAgents)): ?>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Employee</th><th>Background app</th><th></th></tr></thead>
            <tbody><?php foreach ($officeAgents as $oa): $seen = $oa['last_seen_at'] ? strtotime((string) $oa['last_seen_at']) : 0; $live = $seen && (time() - $seen) < 180; ?>
                <tr><td class="strong"><?= e($oa['full_name']) ?><div class="small muted"><?= e($oa['designation'] ?? '') ?></div></td>
                    <td><?= $live ? '<span class="badge badge-green">Running</span>' : '<span class="badge badge-amber">Not running now</span>' ?><div class="small muted"><?= $seen ? 'Last seen ' . e(date('d M, h:i A', $seen)) : 'never' ?></div></td>
                    <td class="actions nowrap">
                        <?php if (!empty($oa['requested'])): ?><span class="badge badge-amber">Screenshot requested…</span><?php else: ?><form method="post" action="<?= e(url('/tracker/' . $oa['id'] . '/shot-now')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-xs btn-primary" type="submit"><?= icon('camera', 'icon icon-sm') ?> Take screenshot</button></form><?php endif; ?>
                        <a class="btn btn-xs" href="<?= e(url('/tracker', ['date' => $date, 'employee_id' => $oa['id']])) ?>"><?= icon('eye', 'icon icon-sm') ?> View</a>
                    </td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <?php if (!empty($officeNoAgent)): ?>
        <form method="post" action="<?= e(url('/tracker/agents')) ?>" class="inline-form" style="margin-top:10px;gap:8px">
            <?= csrf_field() ?>
            <label class="small">Set up an office computer:
                <select name="employee_id" required><option value="">— choose employee —</option>
                    <?php foreach ($officeNoAgent as $one): ?><option value="<?= (int) $one['id'] ?>"><?= e($one['full_name']) ?></option><?php endforeach; ?>
                </select></label>
            <button class="btn btn-xs" type="submit"><?= icon('key', 'icon icon-sm') ?> Create token</button>
            <span class="small muted">Then install Crew Tracker on their PC with that token so it runs in the background.</span>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<div class="card">
    <?php if (!$rows): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'monitor', 'title' => 'No remote workers', 'text' => 'Open an employee → Edit → Attendance source: "Remote (time tracker on PC)".']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Now</th><th>Started</th><th>Last activity</th><th>Active</th><th>Activity %</th><th>Idle</th><th>Screenshots</th><th>Attendance</th><th>Tracker app</th><th></th></tr></thead>
        <tbody><?php foreach ($rows as $r): $t = $r['today']; $pct = min(100, (int) round($t['active_seconds'] / 60 / max(1, $fullDay) * 100)); ?>
            <tr class="<?= $employee && (int) $employee['id'] === (int) $r['id'] ? 'row-selected' : '' ?>">
                <td><a class="strong" href="<?= e(url('/employees/' . $r['id'])) ?>"><?= e($r['full_name']) ?></a><div class="small muted"><?= e($r['designation'] ?? '') ?></div></td>
                <td><?= !empty($r['tracker_hold']) ? '<span class="badge badge-amber" title="HR paused this person">Paused</span> ' : '' ?><?= $t['online'] ? '<span class="badge badge-green">Tracking</span>' : '<span class="badge">Offline</span>' ?></td>
                <td><?= e($time($t['first_start'])) ?></td>
                <td><?= e($time($t['last_beat'])) ?></td>
                <td class="nowrap"><b><?= e($fmt($t['active_seconds'])) ?></b><div class="meter" title="<?= $pct ?>% of a full day"><span style="width:<?= $pct ?>%"></span></div></td>
                <td class="nowrap"><?php $ap = (int) $t['activity_percent']; ?><span class="badge <?= $ap >= 60 ? 'badge-green' : ($ap >= 30 ? 'badge-amber' : 'badge-red') ?>"><?= $ap ?>%</span><div class="small muted">keyboard / mouse</div></td>
                <td class="muted"><?= e($fmt($t['idle_seconds'])) ?></td>
                <td><?php if (!empty($r['last_shot'])): ?><a href="<?= e(url('/tracker', ['date' => $date, 'employee_id' => $r['id']])) ?>" title="<?= (int) $t['screenshots'] ?> screenshot(s) — click to see all"><img src="<?= e(url('/tracker/shots/' . $r['last_shot'])) ?>" alt="" loading="lazy" style="width:72px;height:45px;object-fit:cover;border-radius:4px;border:1px solid var(--border)"></a><div class="small muted"><?= (int) $t['screenshots'] ?> total</div><?php else: ?><?= (int) $t['screenshots'] ?><?php endif; ?></td>
                <td><?= $r['status'] ? '<span class="badge ' . e('badge-' . (AttendanceStatus::meta($r['status'])['tone'] ?? 'gray')) . '">' . e(AttendanceStatus::meta($r['status'])['label']) . '</span>' : '<span class="muted">—</span>' ?></td>
                <td class="nowrap"><?php $ag = $r['agent'] ?? null; if ($ag): ?>
                        <span class="badge badge-green">Set up</span><?php $latestAgent ??= \App\Services\TimeTrackerService::latestAgentVersion(); if ($latestAgent && version_compare((string) ($ag['app_version'] ?? '0'), $latestAgent, '<')): ?> <span class="badge badge-amber" title="Running <?= e($ag['app_version'] ?? '?') ?>; latest is <?= e($latestAgent) ?>. If this does not clear after updating, an old copy is still running (close it / remove the old .exe).">Old app (<?= e($ag['app_version'] ?? '?') ?> → <?= e($latestAgent) ?>)</span>
                            <?php if (can('attendance.edit')): ?><form method="post" action="<?= e(url('/tracker/agents/' . $ag['id'] . '/update-notice')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-xs" type="submit" title="<?= !empty($ag['skip_update_notice']) ? 'Show the update notice in their portal again' : 'Stop showing the update notice in their portal' ?>"><?= !empty($ag['skip_update_notice']) ? 'Ask to update' : "Don't ask to update" ?></button></form><?php endif; ?>
                            <?php if (!empty($ag['skip_update_notice'])): ?><div class="small muted">Update notice off</div><?php endif; ?><?php endif; ?>
                        <?php if (!empty($ag['shot_error'])): ?><div><span class="badge badge-red"><?= str_starts_with((string) $ag['shot_error'], 'Could not start') ? 'Tracker problem' : 'Screenshots failing' ?></span></div><div class="small" style="color:var(--red,#b91c1c);max-width:260px;white-space:normal"><?= e($ag['shot_error']) ?> <span class="muted">(<?= e(date('d M, h:i A', strtotime($ag['shot_error_at']))) ?>)</span></div><?php endif; ?>
                        <div class="small muted">Last seen <?= $ag['last_seen_at'] ? e(date('d M, h:i A', strtotime($ag['last_seen_at']))) : 'never' ?></div>
                    <?php else: ?><span class="badge badge-amber">No token</span><?php endif; ?>
                </td>
                <td class="actions"><a class="btn btn-xs" href="<?= e(url('/tracker', ['date' => $date, 'employee_id' => $r['id']])) ?>"><?= icon('eye', 'icon icon-sm') ?> Screenshots</a>
                    <?php if (can('attendance.edit') && $date === date('Y-m-d')): ?><form method="post" action="<?= e(url('/tracker/' . $r['id'] . '/shot-now')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-xs btn-primary" type="submit" title="Take a screenshot of their screen now"><?= icon('monitor', 'icon icon-sm') ?> Screenshot now</button></form><?php endif; ?>
                    <?php if (can('attendance.edit') && $date === date('Y-m-d')): ?><form method="post" action="<?= e(url('/tracker/' . $r['id'] . '/hold')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="employee_id" value="<?= $employee ? (int) $employee['id'] : '' ?>"><button class="btn btn-xs <?= !empty($r['tracker_hold']) ? 'btn-primary' : '' ?>" type="submit" title="<?= !empty($r['tracker_hold']) ? 'Resume — their time counts again' : 'Mark idle — pause their time (meeting, not replying, …)' ?>"><?= icon(!empty($r['tracker_hold']) ? 'login' : 'clock', 'icon icon-sm') ?> <?= !empty($r['tracker_hold']) ? 'Resume' : 'Mark idle' ?></button></form><?php endif; ?>
                    <?php if (can('attendance.edit')): ?>
                        <form method="post" action="<?= e(url('/tracker/agents')) ?>" style="display:inline"<?= $ag ? ' data-confirm="Create a new token for ' . e($r['full_name']) . '? The current one stops working."' : '' ?>><?= csrf_field() ?><input type="hidden" name="employee_id" value="<?= (int) $r['id'] ?>"><button class="btn btn-xs" type="submit"><?= icon('key', 'icon icon-sm') ?> <?= $ag ? 'New token' : 'Set up app' ?></button></form>
                        <?php if ($ag): ?><form method="post" action="<?= e(url('/tracker/agents/' . $ag['id'] . '/revoke')) ?>" style="display:inline" data-confirm="Revoke the tracker token for <?= e($r['full_name']) ?>?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit"><?= icon('x', 'icon icon-sm') ?></button></form><?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<?php if ($employee): ?>
<div class="card mt-2">
    <div class="card-head"><h2><?= e($employee['full_name']) ?> — <?= e(format_date($date, 'D, d M Y')) ?></h2>
        <a class="btn btn-sm" href="<?= e(url('/tracker/zip', ['date' => $date, 'employee_id' => $employee['id']])) ?>"><?= icon('download', 'icon icon-sm') ?> ZIP</a></div>
    <?php if (!empty($penalties)): $penTotal = array_sum(array_map(fn ($x) => (int) $x['minutes'], $penalties)); ?>
    <div class="card-body" style="border-top:1px solid var(--border);background:#fff7ed">
        <div class="strong" style="color:#b45309"><?= icon('alert', 'icon icon-sm') ?> Penalties today: &minus;<?= (int) $penTotal ?> min <span class="small muted">(HR only — not shown to the employee)</span></div>
        <ul class="small" style="margin:6px 0 0 18px">
            <?php foreach ($penalties as $pen): ?><li>&minus;<?= (int) $pen['minutes'] ?> min — <?= e($pen['reason']) ?> <span class="muted">(<?= e(date('h:i A', strtotime((string) $pen['created_at']))) ?>)</span></li><?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>
    <?php if ($sessions): ?>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Session</th><th>From</th><th>To</th><th>Active</th><th>Idle</th><th>Ended because</th><th>Activity check</th></tr></thead>
        <tbody><?php foreach ($sessions as $i => $s): ?>
            <tr><td>#<?= $i + 1 ?></td><td><?= e($time($s['started_at'])) ?></td><td><?= $s['ended_at'] ? e($time($s['ended_at'])) : '<span class="badge badge-green">running</span>' ?></td>
                <td><?= e($fmt((int) $s['active_seconds'])) ?></td><td class="muted"><?= e($fmt((int) $s['idle_seconds'])) ?></td>
                <td class="small"><?= e($ends[$s['end_reason']] ?? '') ?></td><td><?= $s['activity_check'] ? 'On' : '<span class="badge badge-amber">Off</span>' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
    <?php if (!empty($apps)):
        $fmtm = static fn (int $s) => $s >= 3600 ? intdiv($s, 3600) . 'h ' . intdiv($s % 3600, 60) . 'm' : intdiv($s, 60) . 'm';
        $distract = array_sum(array_map(fn ($a) => (int) $a['seconds'], array_filter($apps, fn ($a) => $a['category'] === 'distraction')));
    ?>
    <div class="card-body" style="border-top:1px solid var(--border)">
        <div class="strong mb-1">Apps &amp; websites used <span class="small muted">(what was in front, and for how long)</span></div>
        <?php if ($distract > 0): ?><p class="small" style="color:var(--red,#b91c1c);margin:0 0 8px"><?= icon('alert', 'icon icon-sm') ?> <b><?= e($fmtm($distract)) ?></b> on WhatsApp / YouTube / social — this time is <b>not counted</b> as work.</p><?php endif; ?>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>App / website</th><th>Type</th><th class="num">Time</th><th>Last used</th></tr></thead>
            <tbody><?php foreach ($apps as $a): ?>
                <tr><td><?= e($a['app_key']) ?></td>
                    <td><?= $a['category'] === 'distraction' ? '<span class="badge badge-red">Not counted</span>' : ($a['category'] === 'work' ? '<span class="badge badge-green">Work</span>' : '<span class="badge">Other</span>') ?></td>
                    <td class="num strong"><?= e($fmtm((int) $a['seconds'])) ?></td>
                    <td class="muted small"><?= e(date('h:i A', strtotime((string) $a['last_at']))) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <p class="small muted" style="margin-top:6px">This shows the window that was in front, minute by minute.</p>
    </div>
    <?php endif; ?>
    <?php if (!empty($openTabs)): $distTabs = array_filter($openTabs, fn ($x) => $x['category'] === 'distraction'); ?>
    <div class="card-body" style="border-top:1px solid var(--border)">
        <div class="strong mb-1">Browser tabs open <span class="small muted">(Chrome / Edge — WhatsApp Web, YouTube, Netflix … even in a background tab)</span></div>
        <?php if ($distTabs): ?><p class="small" style="color:var(--red,#b91c1c);margin:0 0 8px"><?= icon('alert', 'icon icon-sm') ?> <b><?= count($distTabs) ?></b> distraction tab(s) were open today.</p><?php endif; ?>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Tab (website)</th><th>Type</th><th>First seen</th><th>Last seen</th></tr></thead>
            <tbody><?php foreach ($openTabs as $tab): ?>
                <tr><td><?= e($tab['title']) ?></td>
                    <td><?= $tab['category'] === 'distraction' ? '<span class="badge badge-red">Distraction</span>' : ($tab['category'] === 'work' ? '<span class="badge badge-green">Work</span>' : '<span class="badge">Other</span>') ?></td>
                    <td class="muted small"><?= e(date('h:i A', strtotime((string) $tab['first_at']))) ?></td>
                    <td class="muted small"><?= e(date('h:i A', strtotime((string) $tab['last_at']))) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <p class="small muted" style="margin-top:6px">Tab names are read from the browser. Only the tab the person was actually viewing is subtracted from work time; a tab merely left open is shown here but not subtracted.</p>
    </div>
    <?php endif; ?>
    <div class="card-body">
        <?php if (!$shots): ?><p class="muted">No screenshots for this day.</p><?php endif; ?>
        <div class="shot-grid shot-grid-lg">
            <?php foreach ($shots as $s): ?>
                <?php $hasImg = $s['deleted_at'] === null && ($s['file_path'] || (in_array($s['storage'] ?? 'server', ['s3', 'gdrive'], true) && !empty($s['object_key']) && $s['confirmed_at'] !== null)); ?>
                <?php $isVideo = ($s['media'] ?? 'image') === 'video'; ?>
                <figure class="shot<?= $s['activity'] !== 'active' ? ' shot-idle' : '' ?>">
                    <?php if ($hasImg && $isVideo): ?><video controls preload="none" style="width:100%;border-radius:4px" src="<?= e(url('/tracker/shots/' . $s['id'])) ?>"></video>
                    <?php elseif ($hasImg): ?><a href="<?= e(url('/tracker/shots/' . $s['id'])) ?>" data-shot-preview><img loading="lazy" decoding="async" src="<?= e(url('/tracker/shots/' . $s['id'])) ?>" alt=""></a>
                    <?php else: ?><div class="shot-gone">Deleted after <?= (int) $keepHours ?> h</div><?php endif; ?>
                    <figcaption><?= e(date('h:i A', strtotime($s['taken_at']))) ?><?= $isVideo ? ' · <b>video</b>' : ($s['activity'] !== 'active' ? ' · <b>' . e($s['activity']) . '</b>' : '') ?></figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>
<dialog id="shot-viewer" style="max-width:96vw;max-height:96vh;padding:0;border:0;border-radius:8px;background:#111">
    <img alt="" style="display:block;max-width:94vw;max-height:86vh;margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:8px;color:#fff">
        <button class="btn btn-sm" type="button" data-step="-1">&larr; Previous</button><span class="small" data-cap></span>
        <span><button class="btn btn-sm" type="button" data-step="1">Next &rarr;</button> <button class="btn btn-sm" type="button" data-close>Close</button></span>
    </div>
</dialog>
