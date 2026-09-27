<div class="page-head"><div><h1 style="font-size:20px">Notifications</h1></div>
    <?php if ($items): ?><form method="post" action="<?= e(url('/notifications/read-all')) ?>"><?= csrf_field() ?><button class="btn btn-sm" type="submit"><?= icon('check', 'icon icon-sm') ?> Mark all read</button></form><?php endif; ?></div>
<div class="card">
    <?php if (!$items): ?><?= \App\Core\View::partial('partials/empty', ['icon' => 'bell', 'title' => 'No notifications', 'text' => "You're all caught up."]) ?><?php endif; ?>
    <?php foreach ($items as $n): ?>
        <a class="list-item" href="<?= e(url('/notifications/' . $n['id'])) ?>" style="<?= $n['read_at'] ? '' : 'background:#f5f8ff' ?>">
            <span class="stat-icon tone-<?= $n['read_at'] ? 'gray' : 'blue' ?>"><?= icon('bell') ?></span>
            <span class="li-main"><span class="li-title"><?= e($n['title']) ?></span><?php if ($n['body']): ?><span class="li-sub" style="display:block"><?= e($n['body']) ?></span><?php endif; ?><span class="li-sub"><?= e(format_datetime($n['created_at'])) ?></span></span>
            <?php if (!$n['read_at']): ?><span class="badge badge-blue">New</span><?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>
