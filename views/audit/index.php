<?php $query = array_filter($filters, fn ($v) => $v !== null && $v !== ''); ?>
<div class="page-head"><div><h1>Audit logs</h1><p>Who changed what and when.</p></div></div>
<div class="card">
    <form class="filters" method="get" action="<?= e(url('/audit-logs')) ?>">
        <div class="f-grow"><label for="search">Search</label><input type="search" id="search" name="search" value="<?= e($filters['search']) ?>" placeholder="Description contains…"></div>
        <div class="f"><label for="action">Module</label><select id="action" name="action" data-autosubmit><option value="">All</option><?php foreach ($modules as $k => $l): ?><option value="<?= $k ?>"<?= selected($k, $filters['action']) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="f"><label for="user_id">User</label><select id="user_id" name="user_id" data-autosubmit><option value="">All</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"<?= selected($u['id'], $filters['user_id']) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
        <div class="f"><label for="from">From</label><input type="date" id="from" name="from" value="<?= e($filters['from'] ?? '') ?>"></div>
        <div class="f"><label for="to">To</label><input type="date" id="to" name="to" value="<?= e($filters['to'] ?? '') ?>"></div>
        <div><button class="btn" type="submit">Filter</button></div>
    </form>
    <?php if (can('audit_logs.delete')): ?>
    <div class="inline-form" style="gap:14px;flex-wrap:wrap;align-items:center;margin:4px 0 14px;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--surface-2,#fafafa)">
        <span class="small strong"><?= icon('trash', 'icon icon-sm') ?> Delete audit logs</span>
        <form method="post" action="<?= e(url('/audit-logs/clear')) ?>" class="inline-form" style="gap:6px" data-confirm="Permanently delete audit log entries older than the chosen number of days? This cannot be undone.">
            <?= csrf_field() ?>
            <label class="small">older than
                <select name="older_than_days">
                    <option value="30">30 days</option>
                    <option value="90" selected>90 days</option>
                    <option value="180">6 months</option>
                    <option value="365">1 year</option>
                </select>
            </label>
            <button class="btn btn-xs btn-danger" type="submit">Delete old</button>
        </form>
        <form method="post" action="<?= e(url('/audit-logs/clear')) ?>" style="display:inline" data-confirm="<?= $query ? 'Permanently delete all audit log entries that match the current filter? This cannot be undone.' : 'Permanently delete ALL audit log entries? This cannot be undone.' ?>">
            <?= csrf_field() ?>
            <?php foreach (['action', 'user_id', 'from', 'to', 'search', 'entity_type', 'entity_id'] as $f): ?>
                <?php if (($filters[$f] ?? '') !== '' && ($filters[$f] ?? null) !== null): ?><input type="hidden" name="<?= $f ?>" value="<?= e((string) $filters[$f]) ?>"><?php endif; ?>
            <?php endforeach; ?>
            <button class="btn btn-xs btn-danger" type="submit"><?= $query ? 'Delete the ' . number_format($total) . ' filtered' : 'Delete all (' . number_format($total) . ')' ?></button>
        </form>
        <span class="small muted">Deleting is itself recorded as one new audit entry.</span>
    </div>
    <?php endif; ?>
    <?php if (!$logs): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'shield', 'title' => 'No audit entries', 'text' => 'Nothing matches the filters.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>When</th><th>User</th><th>Action</th><th>Description</th><th>IP address</th><th></th></tr></thead>
        <tbody><?php foreach ($logs as $l): ?>
            <tr><td class="nowrap small"><?= format_datetime($l['created_at']) ?></td><td><?= e($l['user_name'] ?? 'System') ?></td>
                <td><span class="badge badge-gray"><?= e($l['action']) ?></span></td><td><?= e($l['description'] ?? '') ?></td><td class="small muted"><?= e($l['ip_address'] ?? '') ?></td>
                <td class="actions"><?php if ($l['old_values'] || $l['new_values']): ?><a class="btn btn-xs" href="<?= e(url('/audit-logs/' . $l['id'])) ?>">Changes</a><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?= \App\Core\View::partial('partials/pagination', ['page' => $page, 'perPage' => 40, 'total' => $total, 'query' => $query, 'path' => '/audit-logs']) ?>
    <?php endif; ?>
</div>
