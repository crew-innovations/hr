<div class="page-head"><div><h1>Reports</h1><p>View on screen or export to PDF, Excel or CSV.</p></div></div>
<div class="grid grid-2">
    <?php foreach ($types as $key => [$title, $desc, $ic]): ?>
        <a class="card" href="<?= e(url('/reports/' . $key)) ?>" style="display:flex;gap:14px;padding:20px;color:inherit;text-decoration:none">
            <span class="stat-icon tone-blue" style="width:44px;height:44px;border-radius:12px"><?= icon($ic) ?></span>
            <span><strong style="font-size:15px;display:block"><?= e($title) ?></strong><span class="muted"><?= e($desc) ?></span></span>
        </a>
    <?php endforeach; ?>
</div>
