<?php /** @var App\Support\Period $period @var string $path @var array $query */ ?>
<div class="btn-group" role="group" aria-label="Month">
    <a class="btn btn-sm" href="<?= e(url($path, array_merge($query ?? [], ['period' => $period->previous()->key()]))) ?>" aria-label="Previous month"><?= icon('chevron-left', 'icon icon-sm') ?></a>
    <form method="get" action="<?= e(url($path)) ?>" style="display:contents">
        <?php foreach (($query ?? []) as $k => $v): if ($v === null || $v === '') continue; ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
        <input type="month" name="period" value="<?= e($period->key()) ?>" data-autosubmit style="height:32px;width:170px;border-radius:0;margin-left:-1px" aria-label="Choose month">
    </form>
    <a class="btn btn-sm" href="<?= e(url($path, array_merge($query ?? [], ['period' => $period->next()->key()]))) ?>" aria-label="Next month"><?= icon('chevron-right', 'icon icon-sm') ?></a>
</div>
