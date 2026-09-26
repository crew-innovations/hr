<div class="card">
    <div class="card-body" style="text-align:center;padding:44px 28px">
        <span class="stat-icon tone-<?= $status >= 500 ? 'red' : 'amber' ?>" style="width:56px;height:56px;border-radius:14px;margin-bottom:14px"><?= icon($status === 403 ? 'lock' : 'alert') ?></span>
        <div class="muted strong">Error <?= (int) $status ?></div>
        <h1 style="margin:6px 0 10px"><?= e(match ((int) $status) { 403 => 'Access denied', 404 => 'Page not found', 429 => 'Slow down', default => 'Something went wrong' }) ?></h1>
        <p class="text-2"><?= e($message) ?></p>
        <?php if (!empty($debug)): ?>
            <pre style="text-align:left;background:#f6f8fb;padding:12px;border-radius:8px;overflow:auto;font-size:12px;max-height:300px"><?= e(get_class($debug) . ': ' . $debug->getMessage() . "\n" . $debug->getFile() . ':' . $debug->getLine() . "\n\n" . $debug->getTraceAsString()) ?></pre>
        <?php endif; ?>
        <div class="mt-3"><a class="btn btn-primary" href="<?= e(url('/')) ?>"><?= icon('arrow-left', 'icon icon-sm') ?> Back to dashboard</a></div>
    </div>
</div>
