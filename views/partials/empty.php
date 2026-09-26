<?php /** @var string $title @var string $text @var string|null $actionUrl @var string|null $actionLabel @var string|null $icon */ ?>
<div class="empty">
    <div class="empty-icon"><?= icon($icon ?? 'info') ?></div>
    <h3><?= e($title) ?></h3>
    <p><?= e($text ?? '') ?></p>
    <?php if (!empty($actionUrl) && !empty($actionLabel)): ?>
        <a class="btn btn-primary" href="<?= e(url($actionUrl)) ?>"><?= icon('plus', 'icon icon-sm') ?> <?= e($actionLabel) ?></a>
    <?php endif; ?>
    <?= $extra ?? '' ?>
</div>
