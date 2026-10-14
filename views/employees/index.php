<?php $query = array_filter($filters, fn ($v) => $v !== null && $v !== ''); ?>
<div class="page-head">
    <div><h1>Employees</h1><p><?= (int) $total ?> employee<?= $total === 1 ? '' : 's' ?> found</p></div>
    <div class="page-actions">
        <?php if ($anyEmployees): ?>
        <div class="dropdown" data-dropdown>
            <button class="btn" type="button" data-dropdown-toggle><?= icon('download', 'icon icon-sm') ?> Export</button>
            <div class="dropdown-menu">
                <?php foreach (['csv' => 'CSV', 'xlsx' => 'Excel (.xlsx)', 'pdf' => 'PDF'] as $f => $l): ?>
                    <a href="<?= e(url('/employees/export', $query + ['format' => $f])) ?>"><?= e($l) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if (can('employees.create')): ?><a class="btn btn-primary" href="<?= e(url('/employees/create')) ?>"><?= icon('plus', 'icon icon-sm') ?> Add employee</a><?php endif; ?>
    </div>
</div>

<div class="card">
<?php if (!$anyEmployees): ?>
    <?= \App\Core\View::partial('partials/empty', ['icon' => 'users', 'title' => 'No employees have been added yet.', 'text' => 'Add your first employee to start recording attendance and running payroll.',
        'actionUrl' => can('employees.create') ? '/employees/create' : null, 'actionLabel' => 'Add Employee']) ?>
<?php else: ?>
    <form class="filters" method="get" action="<?= e(url('/employees')) ?>">
        <div class="f-grow"><label for="search">Search</label><input type="search" id="search" name="search" value="<?= e($filters['search']) ?>" placeholder="Name, employee ID, email, phone or department"></div>
        <div class="f"><label for="department_id">Department</label>
            <select id="department_id" name="department_id" data-autosubmit><option value="">All departments</option>
                <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($d['id'], $filters['department_id']) ?>><?= e($d['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="f"><label for="status">Status</label>
            <select id="status" name="status" data-autosubmit><option value="">All statuses</option>
                <?php foreach (['active', 'inactive', 'resigned', 'terminated'] as $st): ?><option value="<?= $st ?>"<?= selected($st, $filters['status']) ?>><?= ucfirst($st) ?></option><?php endforeach; ?>
            </select></div>
        <div class="f"><label for="employment_type">Type</label>
            <select id="employment_type" name="employment_type" data-autosubmit><option value="">All types</option>
                <?php foreach (['full_time', 'part_time', 'contract', 'intern', 'intern_unpaid', 'probation'] as $t): ?><option value="<?= $t ?>"<?= selected($t, $filters['employment_type']) ?>><?= e(human_label($t)) ?></option><?php endforeach; ?>
            </select></div>
        <div><button class="btn" type="submit"><?= icon('search', 'icon icon-sm') ?> Search</button> <?php if ($query): ?><a class="btn btn-ghost" href="<?= e(url('/employees')) ?>">Reset</a><?php endif; ?></div>
    </form>
    <?php if (!$rows): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'search', 'title' => 'No matching employees', 'text' => 'Try a different search term or clear the filters.']) ?>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Employee</th><th>Employee ID</th><th>Department</th><th>Designation</th><th>Joined</th><?php if (can('employees.salary')): ?><th class="num">Basic salary</th><?php endif; ?><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $e): ?>
                <tr>
                    <td><div class="person">
                        <span class="avatar"><?php if ($e['photo_path']): ?><img src="<?= e(url('/employees/' . $e['id'] . '/photo')) ?>" alt=""><?php else: ?><?= e(initials($e['full_name'])) ?><?php endif; ?></span>
                        <div><a class="name" href="<?= e(url('/employees/' . $e['id'])) ?>"><?= e($e['full_name']) ?></a><span class="sub"><?= e($e['email'] ?: ($e['phone'] ?: '—')) ?></span></div>
                    </div></td>
                    <td class="nowrap"><?= e($e['employee_code']) ?></td>
                    <td><?= e($e['department'] ?? '—') ?></td>
                    <td><?= e($e['designation'] ?: '—') ?></td>
                    <td class="nowrap"><?= $e['joining_date'] ? format_date($e['joining_date']) : '<span class="badge badge-amber">' . ($e['profile_status'] === 'approved' ? 'Setup pending' : ($e['profile_status'] === 'submitted' ? 'Review profile' : 'Onboarding')) . '</span>' ?></td>
                    <?php if (can('employees.salary')): ?><td class="num"><?= $e['basic_salary'] !== null ? e(money($e['basic_salary'])) : '<span class="muted">—</span>' ?></td><?php endif; ?>
                    <td><?= status_badge($e['status']) ?></td>
                    <td class="actions">
                        <a class="btn btn-xs" href="<?= e(url('/employees/' . $e['id'])) ?>">View</a>
                        <?php if (can('employees.edit')): ?><a class="btn btn-xs" href="<?= e(url('/employees/' . $e['id'] . '/edit')) ?>">Edit</a><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= \App\Core\View::partial('partials/pagination', ['page' => $page, 'perPage' => 25, 'total' => $total, 'query' => $query, 'path' => '/employees']) ?>
    <?php endif; ?>
<?php endif; ?>
</div>
