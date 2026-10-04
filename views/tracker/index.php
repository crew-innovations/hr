<?php
/**
 * HR: remote workers' tracked time and screenshots.
 * @var string $date @var list<array> $rows @var ?array $employee @var list<array> $shots @var list<array> $sessions
 * @var int $fullDay @var int $keepHours @var bool $enabled
 */
use App\Models\AttendanceStatus;

$fmt = static fn (int $s) => intdiv($s, 3600) . 'h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
$time = static fn (?string $t) => $t ? date('h:i A', strtotime($t)) : '—';
$ends = ['stopped' => 'Stopped', 'share_stopped' => 'Stopped sharing', 'closed' => 'Closed the tab', 'office_end' => 'Office hours over', 'lost' => 'Connection lost / PC off', 'replaced' => 'Continued in another window'];
?>
<div class="page-head">
    <div><h1>Remote workers</h1><p>Time tracked on the computer, activity and random screenshots. Screenshots are deleted after <?= (int) $keepHours ?> hours — download the ZIP to keep them.</p></div>
    <div class="page-actions">
        <form method="get" action="<?= e(url('/tracker')) ?>" class="inline-form">
            <?php if ($employee): ?><input type="hidden" name="employee_id" value="<?= (int) $employee['id'] ?>"><?php endif; ?>
            <input type="date" name="date" value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>" data-autosubmit aria-label="Date">
        </form>
        <a class="btn btn-primary" href="<?= e(url('/tracker/zip', ['date' => $date] + ($employee ? ['employee_id' => $employee['id']] : []))) ?>"><?= icon('download') ?> Download ZIP<?= $employee ? '' : ' (everyone)' ?></a>
    </div>
</div>
<?php if (!$enabled): ?><div class="alert alert-warning">The time tracker is switched off (Settings → Remote work).</div><?php endif; ?>

<div class="card">
    <?php if (!$rows): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'monitor', 'title' => 'No remote workers', 'text' => 'Open an employee → Edit → Attendance source: "Remote (time tracker on PC)".']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Now</th><th>Started</th><th>Last activity</th><th>Active</th><th>Activity %</th><th>Idle</th><th>Screenshots</th><th>Attendance</th><th></th></tr></thead>
        <tbody><?php foreach ($rows as $r): $t = $r['today']; $pct = min(100, (int) round($t['active_seconds'] / 60 / max(1, $fullDay) * 100)); ?>
            <tr class="<?= $employee && (int) $employee['id'] === (int) $r['id'] ? 'row-selected' : '' ?>">
                <td><a class="strong" href="<?= e(url('/employees/' . $r['id'])) ?>"><?= e($r['full_name']) ?></a><div class="small muted"><?= e($r['designation'] ?? '') ?></div></td>
                <td><?= $t['online'] ? '<span class="badge badge-green">Tracking</span>' : '<span class="badge">Offline</span>' ?></td>
                <td><?= e($time($t['first_start'])) ?></td>
                <td><?= e($time($t['last_beat'])) ?></td>
                <td class="nowrap"><b><?= e($fmt($t['active_seconds'])) ?></b><div class="meter" title="<?= $pct ?>% of a full day"><span style="width:<?= $pct ?>%"></span></div></td>
                <td class="nowrap"><?php $ap = (int) $t['activity_percent']; ?><span class="badge <?= $ap >= 60 ? 'badge-green' : ($ap >= 30 ? 'badge-amber' : 'badge-red') ?>"><?= $ap ?>%</span><div class="small muted">keyboard / mouse</div></td>
                <td class="muted"><?= e($fmt($t['idle_seconds'])) ?></td>
                <td><?= (int) $t['screenshots'] ?></td>
                <td><?= $r['status'] ? '<span class="badge ' . e('badge-' . (AttendanceStatus::meta($r['status'])['tone'] ?? 'gray')) . '">' . e(AttendanceStatus::meta($r['status'])['label']) . '</span>' : '<span class="muted">—</span>' ?></td>
                <td class="actions"><a class="btn btn-xs" href="<?= e(url('/tracker', ['date' => $date, 'employee_id' => $r['id']])) ?>"><?= icon('eye', 'icon icon-sm') ?> Screenshots</a></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<?php if ($employee): ?>
<div class="card mt-2">
    <div class="card-head"><h2><?= e($employee['full_name']) ?> — <?= e(format_date($date, 'D, d M Y')) ?></h2>
        <a class="btn btn-sm" href="<?= e(url('/tracker/zip', ['date' => $date, 'employee_id' => $employee['id']])) ?>"><?= icon('download', 'icon icon-sm') ?> ZIP</a></div>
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
    <div class="card-body">
        <?php if (!$shots): ?><p class="muted">No screenshots for this day.</p><?php endif; ?>
        <div class="shot-grid shot-grid-lg">
            <?php foreach ($shots as $s): ?>
                <figure class="shot<?= $s['activity'] !== 'active' ? ' shot-idle' : '' ?>">
                    <?php if ($s['file_path']): ?><a href="<?= e(url('/tracker/shots/' . $s['id'])) ?>" target="_blank" rel="noopener"><img loading="lazy" src="<?= e(url('/tracker/shots/' . $s['id'])) ?>" alt=""></a>
                    <?php else: ?><div class="shot-gone">Deleted after <?= (int) $keepHours ?> h</div><?php endif; ?>
                    <figcaption><?= e(date('h:i A', strtotime($s['taken_at']))) ?><?= $s['activity'] !== 'active' ? ' · <b>' . e($s['activity']) . '</b>' : '' ?></figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>
