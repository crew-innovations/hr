<?php
/** @var list<array> $items @var ?array $edit */
use App\Services\ShiftService;
$svc = App\Core\App::get(ShiftService::class);
$days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$off = $edit ? $svc->weeklyOff($edit) : [7];
$val = fn ($k, $d = '') => e((string) ($edit[$k] ?? $d));
$hm = fn ($t) => $t ? substr((string) $t, 0, 5) : '';
?>
<div class="page-head"><div><h1>Work shifts</h1><p>Custom hours, weekly-off days and tracked-hours rules. Assign a shift to an employee on their Edit page. Employees without a shift use the company hours.</p></div></div>

<div class="card mb-2"><form method="post" action="<?= e(url($edit ? '/shifts/' . $edit['id'] : '/shifts')) ?>" class="card-body">
    <?= csrf_field() ?>
    <h2 class="section" style="margin-top:0"><?= $edit ? 'Edit shift' : 'New shift' ?></h2>
    <div class="form-grid">
        <div class="field"><label for="s_name">Name</label><input type="text" id="s_name" name="name" required maxlength="80" value="<?= $val('name') ?>" placeholder="e.g. Night (US clients)"></div>
        <div class="field"><label for="s_mode">Type</label><select id="s_mode" name="mode">
            <option value="office"<?= ($edit['mode'] ?? '') === 'office' ? ' selected' : '' ?>>Office / portal sign-in</option>
            <option value="remote"<?= ($edit['mode'] ?? '') === 'remote' ? ' selected' : '' ?>>Remote (time tracker, no sign-out)</option>
        </select></div>
        <div class="field"><label for="s_start">Start time</label><input type="time" id="s_start" name="start_time" required value="<?= e($hm($edit['start_time'] ?? '18:00')) ?>"></div>
        <div class="field"><label for="s_end">End time</label><input type="time" id="s_end" name="end_time" required value="<?= e($hm($edit['end_time'] ?? '04:00')) ?>"><div class="help">End earlier than start = overnight shift (counts on the day it starts).</div></div>
    </div>
    <div class="field"><label>Weekly off days</label><div style="display:flex;gap:14px;flex-wrap:wrap">
        <?php foreach ($days as $n => $l): ?><label class="check"><input type="checkbox" name="weekly_off[]" value="<?= $n ?>"<?= in_array($n, $off, true) ? ' checked' : '' ?>> <?= $l ?></label><?php endforeach; ?>
    </div></div>
    <div class="form-grid">
        <div class="field"><label for="s_full">Required active hours/day <span class="label-hint">(remote; 0 = auto from the hours)</span></label><input type="number" id="s_full" name="full_day_minutes_h" min="0" max="16" step="0.5" value="<?= e($edit && (int) $edit['full_day_minutes'] > 0 ? (string) round($edit['full_day_minutes'] / 60, 1) : '') ?>" placeholder="e.g. 9"></div>
        <div class="field"><label for="s_grace">Late grace (min) <span class="label-hint">(office; blank = company)</span></label><input type="number" id="s_grace" name="grace_minutes" min="0" max="180" value="<?= $val('grace_minutes') ?>"></div>
        <div class="field"><label for="s_opens">Sign-in opens before start (min) <span class="label-hint">(office; blank = company)</span></label><input type="number" id="s_opens" name="opens_before_min" min="0" max="180" value="<?= $val('opens_before_min') ?>"></div>
    </div>
    <label class="check"><input type="checkbox" name="break_flexible" value="1"<?= !$edit || $edit['break_flexible'] ? ' checked' : '' ?>> Flexible break (employee takes the 1-hour break whenever they want — only active hours count)</label>
    <div class="form-grid" style="margin-top:8px">
        <div class="field"><label for="s_bs">Fixed break start <span class="label-hint">(if not flexible)</span></label><input type="time" id="s_bs" name="break_start" value="<?= e($hm($edit['break_start'] ?? '')) ?>"></div>
        <div class="field"><label for="s_be">Fixed break end</label><input type="time" id="s_be" name="break_end" value="<?= e($hm($edit['break_end'] ?? '')) ?>"></div>
    </div>
    <label class="check"><input type="checkbox" name="is_active" value="1"<?= !$edit || $edit['is_active'] ? ' checked' : '' ?>> Active</label>
    <div class="mt-2"><button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> <?= $edit ? 'Save changes' : 'Create shift' ?></button>
        <?php if ($edit): ?> <a class="btn" href="<?= e(url('/shifts')) ?>">Cancel</a><?php endif; ?></div>
</form></div>

<div class="card">
    <?php if (!$items): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'clock', 'title' => 'No shifts yet', 'text' => 'Create one above, then assign it to an employee on their Edit page.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Name</th><th>Type</th><th>Hours</th><th>Weekly off</th><th>Full day</th><th>Break</th><th>People</th><th></th></tr></thead>
        <tbody><?php foreach ($items as $sh): $n = (int) App\Core\App::db()->fetchValue('SELECT COUNT(*) FROM employees WHERE shift_id = :id AND deleted_at IS NULL', ['id' => $sh['id']]); ?>
            <tr>
                <td><b><?= e($sh['name']) ?></b><?= $sh['is_active'] ? '' : ' <span class="badge">inactive</span>' ?></td>
                <td><?= $sh['mode'] === 'remote' ? 'Remote tracker' : 'Office' ?></td>
                <td class="nowrap"><?= e($svc->label($sh)) ?></td>
                <td class="small"><?= e(implode(', ', array_map(fn ($d) => $days[$d], $svc->weeklyOff($sh))) ?: '—') ?></td>
                <td><?= (int) $sh['full_day_minutes'] > 0 ? e(round($sh['full_day_minutes'] / 60, 1)) . ' h' : '<span class="muted">auto</span>' ?></td>
                <td class="small"><?= $sh['break_flexible'] ? 'Flexible' : (e($hm($sh['break_start'])) . '–' . e($hm($sh['break_end']))) ?></td>
                <td><?= $n ?></td>
                <td class="actions nowrap"><a class="btn btn-xs" href="<?= e(url('/shifts', ['edit' => $sh['id']])) ?>">Edit</a>
                    <form method="post" action="<?= e(url('/shifts/' . $sh['id'] . '/delete')) ?>" data-confirm="Delete this shift? Employees on it go back to company hours."><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Delete</button></form></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
