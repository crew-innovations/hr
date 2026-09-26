<?php
$old = json_decode((string) $log['old_values'], true) ?: [];
$new = json_decode((string) $log['new_values'], true) ?: [];
$keys = array_unique(array_merge(array_keys($old), array_keys($new)));
$fmt = fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) ($v ?? '—');
?>
<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/audit-logs')) ?>">Audit logs</a> / #<?= (int) $log['id'] ?></div><h1><?= e($log['description'] ?? $log['action']) ?></h1>
    <p><?= e($log['user_name'] ?? 'System') ?> · <?= format_datetime($log['created_at']) ?> · <?= e($log['ip_address'] ?? '') ?></p></div></div>
<div class="card">
    <div class="card-body"><dl class="dl"><dt>Action</dt><dd><?= e($log['action']) ?></dd><dt>Record</dt><dd><?= e(($log['entity_type'] ?? '—') . ' #' . ($log['entity_id'] ?? '')) ?></dd><dt>Browser</dt><dd class="small muted"><?= e($log['user_agent'] ?? '') ?></dd></dl></div>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead>
        <tbody><?php foreach ($keys as $k): ?><tr><td class="strong"><?= e(human_label((string) $k)) ?></td><td style="color:var(--red)"><?= e($fmt($old[$k] ?? null)) ?></td><td style="color:var(--green)"><?= e($fmt($new[$k] ?? null)) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
</div>
