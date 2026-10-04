<?php /** @var list<array> $items */ ?>
<h2 class="section">Company notices</h2>
<?php if (!$items): ?>
    <div class="card card-body muted">No notices right now.</div>
<?php else: ?>
    <div class="notice-list">
        <?php foreach ($items as $a): ?>
            <div class="notice<?= $a['pinned'] ? ' notice-pin' : '' ?>">
                <div class="notice-head"><?= icon('bell', 'icon icon-sm') ?><b><?= e($a['title']) ?></b><?= $a['pinned'] ? '<span class="badge badge-amber">Pinned</span>' : '' ?></div>
                <div class="notice-body"><?= nl2br(e(trim($a['body']))) ?></div>
                <div class="notice-date"><?= e(format_date($a['published_at'], 'D, d M Y')) ?><?= $a['expires_at'] ? ' · until ' . e(format_date($a['expires_at'], 'd M')) : '' ?></div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
