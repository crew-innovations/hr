<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/attendance')) ?>">Attendance</a> / Holidays</div><h1>Public holidays <?= (int) $year ?></h1>
        <p>Holidays are paid, excluded from "actual working days" and skipped by bulk marking.</p></div>
    <div class="page-actions">
        <div class="btn-group"><a class="btn btn-sm" href="<?= e(url('/holidays', ['year' => $year - 1])) ?>"><?= icon('chevron-left', 'icon icon-sm') ?> <?= $year - 1 ?></a><a class="btn btn-sm" href="<?= e(url('/holidays', ['year' => $year + 1])) ?>"><?= $year + 1 ?> <?= icon('chevron-right', 'icon icon-sm') ?></a></div>
    </div>
</div>
<div class="grid grid-main">
    <div class="card">
        <?php if (!$holidays): ?>
            <?= \App\Core\View::partial('partials/empty', ['icon' => 'calendar', 'title' => 'No holidays for ' . $year, 'text' => 'Add public holidays such as Eid, Independence Day or Quaid Day.']) ?>
        <?php else: ?>
        <table class="table"><thead><tr><th>Date</th><th>Holiday</th><th></th></tr></thead><tbody>
            <?php foreach ($holidays as $h): ?><tr><td class="nowrap"><?= format_date($h['holiday_date'], 'D, d M Y') ?></td><td><?= e($h['name']) ?></td>
                <td class="actions"><?php if (can('holidays.manage')): ?><form class="inline-form" method="post" action="<?= e(url('/holidays/' . $h['id'] . '/delete')) ?>" data-confirm="Remove this holiday?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Remove</button></form><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>
    </div>
    <?php if (can('holidays.manage')): ?>
    <form class="card" method="post" action="<?= e(url('/holidays')) ?>">
        <?= csrf_field() ?>
        <div class="card-head"><h2>Add holiday</h2></div>
        <div class="card-body">
            <div class="field"><label for="hd">Date</label><input type="date" id="hd" name="holiday_date" required value="<?= e(old('holiday_date')) ?>" class="<?= has_error('holiday_date') ?>"><?= error_for('holiday_date') ?></div>
            <div class="field"><label for="hn">Name</label><input id="hn" name="name" required maxlength="150" value="<?= e(old('name')) ?>" placeholder="e.g. Eid ul-Fitr"></div>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Add holiday</button></div>
    </form>
    <?php endif; ?>
</div>
