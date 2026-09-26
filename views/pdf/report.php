<!doctype html>
<html><head><meta charset="utf-8"><title><?= e($title) ?></title>
<style>
    @page { margin: 28px 30px; }
    body { font-family: Helvetica, Arial, sans-serif; color: #152a4d; font-size: 9pt; }
    h1 { font-size: 15pt; margin: 0 0 2px; }
    .sub { color: #6b7385; margin-bottom: 14px; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #152a4d; color: #fff; text-align: left; padding: 6px 6px; font-size: 8pt; }
    td { padding: 5px 6px; border-bottom: 1px solid #e3e7ef; }
    tr:nth-child(even) td { background: #f6f8fb; }
    .num { text-align: right; }
    .foot { margin-top: 12px; color: #8a93a6; font-size: 7.5pt; }
</style></head>
<body>
<h1><?= e(setting('company_name')) ?> — <?= e($title) ?></h1>
<div class="sub"><?= e($subtitle) ?> · Generated <?= e(date('d M Y, h:i A')) ?></div>
<table>
    <thead><tr><?php foreach ($headers as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr><?php foreach ($row as $v): ?><td class="<?= is_string($v) && preg_match('/^-?[\d,]+(\.\d+)?$/', $v) ? 'num' : '' ?>"><?= e($v) ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="<?= count($headers) ?>">No records.</td></tr><?php endif; ?>
    </tbody>
</table>
<div class="foot">Confidential — contains salary information.</div>
</body></html>
