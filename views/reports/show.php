<?php
use App\Models\AttendanceStatus;
$query = array_filter(['period' => $type === 'advances' ? null : $period->key(), 'department_id' => $filters['department_id'], 'employee_id' => $filters['employee_id'], 'status' => $filters['status']]);
$numericFrom = ['attendance' => 3, 'payroll' => 3, 'leave' => 3, 'advances' => 4][$type];
?>
<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/reports')) ?>">Reports</a> / <?= e($meta[0]) ?></div><h1><?= e($meta[0]) ?></h1><p><?= $type === 'advances' ? 'As of ' . e(date('d M Y')) : e($period->label()) ?> · <?= count($report['rows']) ?> row(s)</p></div>
    <div class="page-actions">
        <?php if ($type !== 'advances'): ?><?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/reports/' . $type, 'query' => array_diff_key($query, ['period' => 1])]) ?><?php endif; ?>
        <?php if (can('reports.export') && $report['rows']): ?>
            <a class="btn" href="<?= e(url('/reports/' . $type, $query + ['export' => 'pdf'])) ?>"><?= icon('download', 'icon icon-sm') ?> PDF</a>
            <a class="btn" href="<?= e(url('/reports/' . $type, $query + ['export' => 'xlsx'])) ?>"><?= icon('download', 'icon icon-sm') ?> Excel</a>
            <a class="btn" href="<?= e(url('/reports/' . $type, $query + ['export' => 'csv'])) ?>"><?= icon('download', 'icon icon-sm') ?> CSV</a>
        <?php endif; ?>
    </div>
</div>
<div class="card">
    <form class="filters" method="get" action="<?= e(url('/reports/' . $type)) ?>">
        <?php if ($type !== 'advances'): ?><input type="hidden" name="period" value="<?= e($period->key()) ?>"><?php endif; ?>
        <div class="f"><label for="department_id">Department</label><select id="department_id" name="department_id" data-autosubmit><option value="">All</option><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($d['id'], $filters['department_id']) ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="f"><label for="employee_id">Employee</label><select id="employee_id" name="employee_id" data-autosubmit><option value="">All</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($emp['id'], $filters['employee_id']) ?>><?= e($emp['full_name']) ?></option><?php endforeach; ?></select></div>
        <?php if ($type === 'attendance'): ?>
            <div class="f"><label for="status">Has status</label><select id="status" name="status" data-autosubmit><option value="">Any</option><?php foreach (AttendanceStatus::ALL as $st => $m): ?><option value="<?= $st ?>"<?= selected($st, $filters['status']) ?>><?= e($m['label']) ?></option><?php endforeach; ?></select></div>
        <?php elseif ($type === 'advances'): ?>
            <div class="f"><label for="status">Status</label><select id="status" name="status" data-autosubmit><option value="">All</option><?php foreach (['active', 'settled', 'cancelled'] as $st): ?><option value="<?= $st ?>"<?= selected($st, $filters['status']) ?>><?= ucfirst($st) ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
    </form>
    <?php if ($type === 'payroll' && empty($report['run'])): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'wallet', 'title' => 'Payroll has not been generated for this month.', 'text' => 'Calculate the payroll to see this report.', 'actionUrl' => '/payroll?period=' . $period->key(), 'actionLabel' => 'Calculate Payroll']) ?>
    <?php elseif (!$report['rows']): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'chart', 'title' => 'No data', 'text' => 'Nothing matches the selected filters.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><?php foreach ($report['headers'] as $i => $h): ?><th class="<?= $i >= $numericFrom ? 'num' : '' ?>"><?= e($h) ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach ($report['rows'] as $row): ?><tr><?php foreach ($row as $i => $v): ?>
            <td class="<?= $i >= $numericFrom ? 'num' : '' ?>"><?= is_string($v) && preg_match('/^-?\d+\.\d{2}$/', $v) ? e(money($v, false)) : e($v) ?></td>
        <?php endforeach; ?></tr><?php endforeach; ?></tbody>
        <?php if (!empty($report['totals'])): ?><tfoot><tr><?php foreach ($report['totals'] as $i => $v): ?><td class="<?= $i >= $numericFrom ? 'num' : '' ?>"><?= is_string($v) && preg_match('/^-?\d+\.\d{2}$/', $v) ? e(money($v, false)) : e($v) ?></td><?php endforeach; ?></tr></tfoot><?php endif; ?>
    </table></div>
    <?php endif; ?>
</div>
