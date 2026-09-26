<?php
/** @var int $page @var int $perPage @var int $total @var array $query @var string $path */
$pages = max(1, (int) ceil($total / $perPage));
if ($total === 0) { return; }
$from = ($page - 1) * $perPage + 1;
$to = min($total, $page * $perPage);
?>
<div class="pagination">
    <span class="muted small">Showing <?= $from ?>–<?= $to ?> of <?= $total ?></span>
    <?php if ($pages > 1): ?>
    <div class="pages">
        <?php if ($page > 1): ?><a href="<?= e(url($path, array_merge($query, ['page' => $page - 1]))) ?>" aria-label="Previous"><?= icon('chevron-left', 'icon icon-sm') ?></a><?php endif; ?>
        <?php for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++): ?>
            <?php if ($p === $page): ?><span class="cur"><?= $p ?></span><?php else: ?><a href="<?= e(url($path, array_merge($query, ['page' => $p]))) ?>"><?= $p ?></a><?php endif; ?>
        <?php endfor; ?>
        <?php if ($page < $pages): ?><a href="<?= e(url($path, array_merge($query, ['page' => $page + 1]))) ?>" aria-label="Next"><?= icon('chevron-right', 'icon icon-sm') ?></a><?php endif; ?>
    </div>
    <?php endif; ?>
</div>
