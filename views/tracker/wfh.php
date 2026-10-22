<?php
/**
 * HR: choose who works from home and on which dates (e.g. office renovation).
 * @var list<array> $employees @var list<array> $days @var \App\Services\SettingsService $settings
 */
$mins = (int) $settings->int('wfh_required_minutes', 420);
$t = static fn (string $v) => date('h:i A', strtotime($v));
?>
<div class="page-head">
    <div><h1>Work from home</h1><p>Pick employees and dates. On those days they start the <b>Crew Tracker</b> app any time between <b><?= e($t((string) ($settings->get('wfh_window_start') ?: '09:00'))) ?></b> and <b><?= e($t((string) ($settings->get('wfh_window_end') ?: '21:00'))) ?></b>; <b><?= intdiv($mins, 60) ?>h <?= $mins % 60 ?>m</b> of active work = Present.
        <?php if (can('settings.manage')): ?><a href="<?= e(url('/settings/remote')) ?>">Change these rules</a><?php endif; ?></p></div>
    <div class="page-actions"><a class="btn" href="<?= e(url('/tracker')) ?>"><?= icon('monitor') ?> Remote workers</a></div>
</div>

<?php if (can('attendance.edit')): ?>
<form class="card" method="post" action="<?= e(url('/tracker/wfh')) ?>">
    <?= csrf_field() ?>
    <div class="card-head"><h2>Set work from home</h2></div>
    <div class="card-body">
        <div class="form-grid-3">
            <div class="field"><label for="wfh_from">First day</label><input type="date" id="wfh_from" name="from" required min="<?= e(date('Y-m-d')) ?>" value="<?= e(old('from', date('Y-m-d'))) ?>"></div>
            <div class="field"><label for="wfh_to">Last day</label><input type="date" id="wfh_to" name="to" required min="<?= e(date('Y-m-d')) ?>" value="<?= e(old('to', date('Y-m-d'))) ?>"></div>
            <div class="field"><label for="wfh_note">Note <span class="label-hint">(optional)</span></label><input type="text" id="wfh_note" name="note" maxlength="200" placeholder="e.g. Office renovation"></div>
        </div>
        <p class="small muted">Only working days are added (weekends and holidays are skipped). Employees get an app notification.</p>
        <label class="check mb-2"><input type="checkbox" data-check-all="employee_ids[]"> <b>Select all</b></label>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:6px 16px">
            <?php foreach ($employees as $emp): ?>
                <label class="check"><input type="checkbox" name="employee_ids[]" value="<?= (int) $emp['id'] ?>"> <?= e($emp['full_name']) ?> <span class="small muted"><?= e($emp['department'] ?? $emp['designation'] ?? '') ?></span></label>
            <?php endforeach; ?>
        </div>
        <?php if (!$employees): ?><p class="muted">No office employees found.</p><?php endif; ?>
        <div class="mt-2"><button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Set work from home</button></div>
    </div>
</form>
<?php endif; ?>

<div class="card mt-2">
    <div class="card-head"><h2>Upcoming work-from-home days</h2></div>
    <?php if (!$days): ?><div class="card-body muted">None.</div><?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Date</th><th>Employee</th><th>Note</th><th></th></tr></thead>
        <tbody><?php foreach ($days as $d): ?>
            <tr><td class="nowrap"><?= e(format_date($d['start_date'], 'D, d M Y')) ?></td>
                <td><a href="<?= e(url('/employees/' . $d['employee_id'])) ?>"><?= e($d['full_name']) ?></a><?= $d['status'] === 'pending' ? ' <span class="badge badge-amber">Asked, not approved</span>' : '' ?></td>
                <td class="small muted"><?= e($d['reason'] ?? '') ?></td>
                <td class="actions"><?php if (can('attendance.edit')): ?><form method="post" action="<?= e(url('/tracker/wfh/' . $d['id'] . '/cancel')) ?>" style="display:inline" data-confirm="Remove this work-from-home day?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit"><?= icon('x', 'icon icon-sm') ?> Remove</button></form><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
