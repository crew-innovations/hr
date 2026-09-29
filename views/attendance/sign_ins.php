<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/attendance')) ?>">Attendance</a> / Sign-in log</div><h1>Sign-in log</h1>
        <p>Recent portal sign-in and sign-out attempts, with network, location and face-match score. <?php $keepMin = (int) setting('sign_in_log_keep_minutes', '60'); ?><?php if ($keepMin > 0): ?>To keep the server light, entries and their photos are deleted <b><?= $keepMin >= 60 && $keepMin % 60 === 0 ? ($keepMin / 60) . ' hour' . ($keepMin > 60 ? 's' : '') : $keepMin . ' minutes' ?></b> after they happen; the attendance itself (present, late, sign-in and sign-out times) is always kept.<?php endif; ?> Entries made by HR are marked <b>Manual (HR)</b>.</p></div>
    <?php if (can('attendance.edit')): ?><div class="page-actions"><button class="btn btn-primary" type="button" data-open-dialog="manual-dialog"><?= icon('plus', 'icon icon-sm') ?> Add attendance manually</button></div><?php endif; ?>
</div>
<?php if (!$officeIps): ?><div class="alert alert-warning"><?= icon('alert') ?><div>No office network IP is configured, so employees can sign in from any network. <?php if (can('settings.manage')): ?><a href="<?= e(url('/settings/sign_in')) ?>">Add the office Wi-Fi IP</a>.<?php endif; ?></div></div><?php endif; ?>
<div class="card">
    <form class="filters" method="get" action="<?= e(url('/attendance/sign-ins')) ?>">
        <div class="f"><label for="employee_id">Employee</label><select id="employee_id" name="employee_id" data-autosubmit><option value="">All</option><?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"<?= selected($e['id'], $filters['employee_id']) ?>><?= e($e['full_name']) ?></option><?php endforeach; ?></select></div>
        <div class="f"><label for="date">Date</label><input type="date" id="date" name="date" value="<?= e($filters['date'] ?? '') ?>" data-autosubmit></div>
        <div class="f"><label for="result">Result</label><select id="result" name="result" data-autosubmit><option value="">All</option><option value="accepted"<?= selected('accepted', $filters['result']) ?>>Accepted</option><option value="rejected"<?= selected('rejected', $filters['result']) ?>>Rejected</option></select></div>
    </form>
    <?php if (!$rows): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'fingerprint', 'title' => 'No sign-ins yet', 'text' => 'Portal sign-ins appear here once employees start signing in.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Selfie</th><th>Employee</th><th>Type</th><th>Time</th><th>Network &amp; location</th><th class="num">Face distance</th><th>Liveness</th><th>Result</th></tr></thead>
        <tbody><?php foreach ($rows as $p): ?>
            <tr>
                <td><?php if ($p['selfie_path']): ?><a href="<?= e(url('/attendance/sign-ins/' . $p['id'] . '/selfie')) ?>" target="_blank" rel="noopener"><img class="thumb" src="<?= e(url('/attendance/sign-ins/' . $p['id'] . '/selfie')) ?>" alt="Selfie" loading="lazy"></a><?php elseif (($p['ip_address'] ?? '') === 'manual'): ?><span class="muted small">—</span><?php else: ?><span class="muted small" title="Photos are deleted automatically to save storage. The record itself is kept.">Photo deleted</span><?php endif; ?></td>
                <td><a class="strong" href="<?= e(url('/employees/' . $p['employee_id'], ['tab' => 'onboarding'])) ?>"><?= e($p['full_name']) ?></a><div class="small muted"><?= e($p['employee_code']) ?></div></td>
                <td><?= $p['punch_type'] === 'in' ? 'Sign in' : 'Sign out' ?></td>
                <td class="nowrap"><?= e(format_datetime($p['punched_at'])) ?></td>
                <td class="small"><?php if ($p['ip_address'] === 'manual'): ?><span class="badge badge-purple">Manual (HR)</span><div class="muted" style="max-width:260px"><?= e((string) $p['user_agent']) ?></div>
                    <?php else: ?><?= e($p['ip_address']) ?><?php if ($officeIps && !App\Support\IpMatcher::matches($p['ip_address'], $officeIps) && setting('office_check', 'either') !== 'location'): ?> <span class="badge badge-<?= ($p['office_distance'] ?? null) !== null ? 'gray' : 'red' ?>">Not office Wi-Fi</span><?php endif; ?>
                        <?php if (($p['latitude'] ?? null) !== null): ?><div><a href="https://www.google.com/maps?q=<?= e($p['latitude'] . ',' . $p['longitude']) ?>" target="_blank" rel="noopener noreferrer" title="Open on map"><?= icon('map-pin', 'icon icon-sm') ?> <?= $p['office_distance'] !== null ? ((int) $p['office_distance'] >= 1000 ? e(number_format($p['office_distance'] / 1000, 1)) . ' km' : (int) $p['office_distance'] . ' m') . ' from office' : 'location' ?></a><?= $p['location_accuracy'] !== null ? ' <span class="muted">±' . (int) $p['location_accuracy'] . ' m</span>' : '' ?></div><?php endif; ?>
                    <?php endif; ?></td>
                <td class="num"><?= $p['face_distance'] !== null ? e(number_format((float) $p['face_distance'], 2)) : '—' ?></td>
                <td><?php if (($p['liveness_passed'] ?? null) === null): ?><span class="muted">—</span><?php elseif ((int) $p['liveness_passed'] === 1): ?><span class="badge badge-green" title="Turned head <?= e((string) $p['liveness_challenge']) ?>">Head turn ✓</span><?php else: ?><span class="badge badge-amber">Not done</span><?php endif; ?></td>
                <td><?= $p['result'] === 'accepted' ? status_badge('completed', 'Accepted') : status_badge('failed', 'Rejected') ?><?php if ($p['reject_reason']): ?><div class="small muted"><?= e($p['reject_reason']) ?></div><?php endif; ?></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
<p class="help mt-2">Face distance: lower means more similar. Sign-in is accepted at or below the configured threshold (<?= e(setting('face_match_threshold', '0.50')) ?>).</p>
<?php if (can('attendance.edit')): ?><?= \App\Core\View::partial('attendance/_manual_dialog', []) ?><?php endif; ?>
