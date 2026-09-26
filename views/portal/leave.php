<div class="page-head"><div><h1>My leave</h1></div></div>
<div class="grid grid-4 mb-3">
    <div class="card stat"><div class="stat-label">Monthly allocation</div><div class="stat-value"><?= e(days($leave['allocated'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Carried forward</div><div class="stat-value"><?= e(days($leave['carried'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Used</div><div class="stat-value"><?= e(days($leave['used'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Remaining</div><div class="stat-value" style="color:var(--primary)"><?= e(days($leave['remaining'])) ?></div></div>
</div>
<div class="card"><div class="card-head"><h2>Leave history</h2></div>
    <?php if (!$history): ?><div class="card-body muted">No leave taken yet.</div><?php else: ?>
    <table class="table"><thead><tr><th>Date</th><th>Leave type</th><th class="num">Duration</th><th>Paid / Unpaid</th></tr></thead><tbody>
        <?php foreach ($history as $h): ?><tr><td><?= format_date($h['attendance_date'], 'D, d M Y') ?></td><td><?= e($h['leave_type'] ?? 'Unpaid Leave') ?></td><td class="num"><?= $h['status'] === 'half_day_leave' ? '0.5' : '1' ?></td>
            <td><?= (float) $h['paid_leave_days'] > 0 ? '<span class="badge badge-green">' . e(days($h['paid_leave_days'])) . ' paid</span> ' : '' ?><?= (float) $h['unpaid_days'] > 0 ? '<span class="badge badge-red">' . e(days($h['unpaid_days'])) . ' unpaid</span>' : '' ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?></div>
