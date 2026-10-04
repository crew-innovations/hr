<?php
/**
 * Remote worker's time tracker (computer only: Chrome / Edge, entire screen shared).
 * @var array $employee @var array $today @var list<array> $shots @var ?string $block @var int $fullDay
 * @var ?array $record @var array{0:string,1:string,2:string} $hours @var bool $requireActivity
 */
$fmt = static fn (int $s) => intdiv($s, 3600) . 'h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
?>
<div class="card tracker" id="tracker"
     data-start-url="<?= e(url('/portal/tracker/start')) ?>" data-beat-url="<?= e(url('/portal/tracker/beat')) ?>"
     data-shot-url="<?= e(url('/portal/tracker/shot')) ?>" data-stop-url="<?= e(url('/portal/tracker/stop')) ?>"
     data-active="<?= (int) $today['active_seconds'] ?>" data-require-activity="<?= $requireActivity ? '1' : '0' ?>" data-blocked="<?= $block ? '1' : '0' ?>">
    <div class="card-body">
        <div class="tracker-head">
            <div>
                <div class="t-label">Worked today (active)</div>
                <div class="tracker-clock" data-tracker-clock><?= e($fmt((int) $today['active_seconds'])) ?></div>
                <div class="small muted">Full day: <?= intdiv($fullDay, 60) ?>h<?= $fullDay % 60 ? ' ' . ($fullDay % 60) . 'm' : '' ?> · Office <?= e($hours[1]) ?> – <?= e($hours[2]) ?></div>
                <div class="small" style="margin-top:4px">Activity (keyboard / mouse): <b data-tracker-activity-pct><?= (int) $today['activity_percent'] ?>%</b> · idle time is not counted</div>
            </div>
            <span class="tracker-state" data-tracker-state><?= $today['online'] ? 'Tracking on another window' : 'Not tracking' ?></span>
        </div>

        <div class="alert alert-warning" data-tracker-unsupported hidden>Open Crew on your <b>computer</b> in <b>Google Chrome</b> or <b>Microsoft Edge</b> to track time. Phones and other browsers cannot share the screen.</div>
        <?php if ($block): ?><div class="alert alert-info" data-tracker-block><?= e($block) ?></div><?php endif; ?>
        <div class="alert alert-danger" data-tracker-error hidden></div>
        <div class="alert alert-success" data-tracker-message hidden></div>

        <div class="tracker-actions">
            <button type="button" class="btn" data-tracker-activity hidden><?= icon('shield') ?> 1. Allow activity check</button>
            <button type="button" class="btn btn-primary btn-lg" data-tracker-start <?= $block ? 'disabled' : '' ?>><?= icon('monitor') ?> Start work</button>
        </div>
        <p class="small muted" data-tracker-hint>When you press <b>Start work</b>, choose <b>Entire screen</b> and press <b>Share</b>. Keep this tab open (you can minimise it) while you work.</p>
        <p class="small" data-tracker-running hidden style="color:var(--red)"><b>Tracking is on.</b> It stops by itself at the end of office hours. <b>Do not close this tab or stop sharing</b> — if you do, your browser will warn you, the time tracker stops, HR is notified, and that time does not count.</p>

        <div class="tracker-last" data-tracker-last hidden>
            <div class="t-label">Last screenshot <span data-tracker-last-time></span></div>
            <img alt="Last screenshot" data-tracker-last-img>
        </div>
    </div>
</div>

<h2 class="section">How it works</h2>
<div class="card card-body small">
    <ul class="plain-list">
        <li>Your first <b>Start work</b> of the day is your sign-in (late after the usual grace time, like in the office). Tracking runs only during office hours and stops by itself at <?= e($hours[2]) ?>.</li>
        <li>Screenshots of your screen are taken at <b>random moments</b> while tracking. You can see them below; only HR can delete them.</li>
        <li>Time without keyboard or mouse for a few minutes, or with the screen locked, does <b>not</b> count. If you stop sharing the screen or close this tab, tracking stops.</li>
        <li>After the office closes: <?= intdiv($fullDay, 60) ?> hours or more of active time = full day; at least half = <b>Half Day Absent</b>; less = <b>Absent</b>.</li>
        <li>Problem with the tracker? Use <a href="<?= e(url('/portal/leave?tab=fix')) ?>">Fix my attendance</a> or tell HR the same day.</li>
    </ul>
</div>

<h2 class="section">Today's screenshots (<?= count($shots) ?>)</h2>
<div class="card card-body">
    <?php if (!$shots): ?><p class="muted small" data-tracker-noshots>No screenshots yet today.</p><?php endif; ?>
    <div class="shot-grid" data-tracker-grid>
        <?php foreach ($shots as $s): ?>
            <figure class="shot<?= $s['activity'] !== 'active' ? ' shot-idle' : '' ?>">
                <?php if ($s['file_path']): ?><a href="<?= e(url('/portal/tracker/shots/' . $s['id'])) ?>" target="_blank" rel="noopener"><img loading="lazy" src="<?= e(url('/portal/tracker/shots/' . $s['id'])) ?>" alt=""></a><?php else: ?><div class="shot-gone">Deleted</div><?php endif; ?>
                <figcaption><?= e(date('h:i A', strtotime($s['taken_at']))) ?><?= $s['activity'] !== 'active' ? ' · ' . e($s['activity']) : '' ?></figcaption>
            </figure>
        <?php endforeach; ?>
    </div>
</div>
<script src="<?= e(asset('js/tracker.js')) ?>"></script>
