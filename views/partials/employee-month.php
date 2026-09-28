<?php
/** Month calendar for one employee. @var App\Support\Period $period @var array $records date => record @var array $employee */
use App\Models\AttendanceStatus;
$calendar = App\Core\App::get(App\Services\CalendarService::class);
$holidays = $calendar->holidays($period);
$first = (int) $period->start()->format('N');
?>
<div class="table-wrap">
<table class="table" style="table-layout:fixed;min-width:640px">
    <thead><tr><?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $d): ?><th style="text-align:center"><?= $d ?></th><?php endforeach; ?></tr></thead>
    <tbody><tr>
    <?php for ($i = 1; $i < $first; $i++): ?><td></td><?php endfor; ?>
    <?php foreach ($period->dates() as $date):
        $dow = (int) date('N', strtotime($date));
        $r = $records[$date] ?? null;
        $inRange = !empty($employee['joining_date']) && $date >= $employee['joining_date'] && (empty($employee['exit_date']) || $date <= $employee['exit_date']);
        ?>
        <td style="vertical-align:top;height:74px;<?= $calendar->isWeekend($date) ? 'background:#f8f9fb' : '' ?>">
            <div class="small <?= $date === date('Y-m-d') ? 'strong' : 'muted' ?>"><?= (int) substr($date, 8) ?></div>
            <?php if ($r): $m = AttendanceStatus::meta($r['status']); ?>
                <span class="code code-<?= $m['tone'] ?>" title="<?= e($m['label']) ?>"><?= e($m['code']) ?></span>
                <?php if (AttendanceStatus::isLeave($r['status'])): ?>
                    <div class="small muted" style="margin-top:3px"><?= e($r['leave_type_name'] ?? '') ?><?php if ((float) $r['unpaid_days'] > 0): ?> · <span style="color:var(--red)"><?= e(days($r['unpaid_days'])) ?> unpaid</span><?php endif; ?></div>
                <?php endif; ?>
                <?php if ($r['check_in']): ?><div class="small muted"><?= e(substr($r['check_in'], 0, 5)) ?>–<?= e(substr((string) $r['check_out'], 0, 5)) ?></div><?php endif; ?>
            <?php elseif (isset($holidays[$date])): ?>
                <span class="code code-purple">H</span><div class="small muted"><?= e($holidays[$date]) ?></div>
            <?php elseif (!$inRange): ?>
                <span class="small muted">—</span>
            <?php endif; ?>
        </td>
        <?php if ($dow === 7 && $date !== $period->end()->format('Y-m-d')): ?></tr><tr><?php endif; ?>
    <?php endforeach; ?>
    <?php for ($i = (int) $period->end()->format('N'); $i < 7; $i++): ?><td></td><?php endfor; ?>
    </tr></tbody>
</table>
</div>
