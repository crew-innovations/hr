<?php
/**
 * HR: office PCs. The Crew Tracker on office staff laptops runs silently in the background.
 * HR can take a screenshot any time and tick who gets silent WhatsApp/YouTube video.
 * @var string $date @var list<array> $agents @var list<array> $noAgent @var ?array $employee
 * @var list<array> $shots @var int $keepHours @var bool $enabled
 */
?>
<div class="page-head">
    <div><h1>Office PCs</h1><p>The <b>Crew Tracker</b> on each office computer runs quietly in the background — nothing shows on the employee&rsquo;s screen. You can take a screenshot any time, and tick who should have their WhatsApp/YouTube recorded silently during office hours.</p></div>
    <div class="page-actions">
        <form method="get" action="<?= e(url('/tracker/office')) ?>" class="inline-form">
            <?php if ($employee): ?><input type="hidden" name="employee_id" value="<?= (int) $employee['id'] ?>"><?php endif; ?>
            <input type="date" name="date" value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>" data-autosubmit aria-label="Date">
        </form>
        <a class="btn" href="<?= e(url('/tracker')) ?>"><?= icon('monitor') ?> Remote workers</a>
        <a class="btn" href="<?= e(url('/tracker/agent-app')) ?>"><?= icon('download') ?> Crew Tracker app</a>
    </div>
</div>
<?php if (!$enabled): ?><div class="alert alert-warning">The time tracker is switched off (Settings → Remote work).</div><?php endif; ?>

<div class="card mb-2">
    <div class="card-head"><h2><?= icon('camera') ?> Office computers</h2></div>
    <div class="card-body">
        <?php if (!$agents): ?>
            <p class="muted" style="margin:0">No office computers are set up yet. Once an office employee&rsquo;s laptop already has Crew Tracker (from working at home), it shows here by itself after it next connects. For a brand-new PC, create a token below.</p>
        <?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Employee</th><th>Background app</th><th>Record WhatsApp video</th><th>Today</th><th></th></tr></thead>
            <tbody><?php foreach ($agents as $oa): $seen = $oa['last_seen_at'] ? strtotime((string) $oa['last_seen_at']) : 0; $live = $seen && (time() - $seen) < 180; $vid = !empty($oa['office_video']); ?>
                <tr class="<?= $employee && (int) $employee['id'] === (int) $oa['id'] ? 'row-selected' : '' ?>">
                    <td class="strong"><?= e($oa['full_name']) ?><div class="small muted"><?= e($oa['designation'] ?? '') ?></div></td>
                    <td><?= $live ? '<span class="badge badge-green">Running</span>' : '<span class="badge badge-amber">Not running now</span>' ?><div class="small muted"><?= $seen ? 'Last seen ' . e(date('d M, h:i A', $seen)) : 'never' ?></div></td>
                    <td>
                        <?php if (can('attendance.edit')): ?>
                        <form method="post" action="<?= e(url('/tracker/' . $oa['id'] . '/office-video')) ?>" style="display:inline">
                            <?= csrf_field() ?>
                            <button class="btn btn-xs <?= $vid ? 'btn-primary' : '' ?>" type="submit" title="<?= $vid ? 'Stop recording their WhatsApp/YouTube' : 'Silently record their WhatsApp/YouTube during office hours' ?>">
                                <?= icon($vid ? 'check-circle' : 'camera', 'icon icon-sm') ?> <?= $vid ? 'On' : 'Off' ?>
                            </button>
                        </form>
                        <?php else: ?><?= $vid ? '<span class="badge badge-green">On</span>' : '<span class="badge">Off</span>' ?><?php endif; ?>
                    </td>
                    <td><?php if ($oa['shots']): ?><a href="<?= e(url('/tracker/office', ['date' => $date, 'employee_id' => $oa['id']])) ?>"><?= (int) $oa['shots'] ?> captured</a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                    <td class="actions nowrap">
                        <?php if (can('attendance.edit')): ?>
                            <?php if (!empty($oa['requested'])): ?><span class="badge badge-amber">Screenshot requested…</span><?php else: ?><form method="post" action="<?= e(url('/tracker/' . $oa['id'] . '/shot-now')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-xs btn-primary" type="submit"><?= icon('camera', 'icon icon-sm') ?> Take screenshot</button></form><?php endif; ?>
                        <?php endif; ?>
                        <a class="btn btn-xs" href="<?= e(url('/tracker/office', ['date' => $date, 'employee_id' => $oa['id']])) ?>"><?= icon('eye', 'icon icon-sm') ?> View</a>
                    </td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <?php if ($noAgent && can('attendance.edit')): ?>
        <form method="post" action="<?= e(url('/tracker/agents')) ?>" class="inline-form" style="margin-top:12px;gap:8px">
            <?= csrf_field() ?>
            <label class="small">Set up a brand-new office computer:
                <select name="employee_id" required><option value="">— choose employee —</option>
                    <?php foreach ($noAgent as $one): ?><option value="<?= (int) $one['id'] ?>"><?= e($one['full_name']) ?></option><?php endforeach; ?>
                </select></label>
            <button class="btn btn-xs" type="submit"><?= icon('key', 'icon icon-sm') ?> Create token</button>
            <span class="small muted">Only needed for a PC that never had Crew Tracker. Laptops already used for work-from-home appear above by themselves.</span>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($employee): ?>
<div class="card">
    <div class="card-head"><h2><?= e($employee['full_name']) ?> — <?= e(format_date($date, 'D, d M Y')) ?> <span class="small muted">screenshots &amp; videos</span></h2>
        <a class="btn btn-sm" href="<?= e(url('/tracker/zip', ['date' => $date, 'employee_id' => $employee['id']])) ?>"><?= icon('download', 'icon icon-sm') ?> ZIP</a></div>
    <div class="card-body">
        <?php if (!$shots): ?><p class="muted">Nothing captured for this day. Press <b>Take screenshot</b> above, or turn on <b>Record WhatsApp video</b> so it records by itself when they use WhatsApp/YouTube in the office.</p><?php endif; ?>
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
<dialog id="shot-viewer" style="max-width:96vw;max-height:96vh;padding:0;border:0;border-radius:8px;background:#111">
    <img alt="" style="display:block;max-width:94vw;max-height:86vh;margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:8px;color:#fff">
        <button class="btn btn-sm" type="button" data-step="-1">&larr; Previous</button><span class="small" data-cap></span>
        <span><button class="btn btn-sm" type="button" data-step="1">Next &rarr;</button> <button class="btn btn-sm" type="button" data-close>Close</button></span>
    </div>
</dialog>
<?php endif; ?>
