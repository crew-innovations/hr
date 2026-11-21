<?php
/** Team-lead approval page. @var array $employee @var list<array> $pending @var list<array> $recent */
$fmt = static fn (?string $v): string => $v ? date('h:i A', strtotime((string) $v)) : '—';
$line = static function (array $r) use ($fmt): string {
    if ($r['kind'] === 'early_leave') {
        return 'Leave early on ' . format_date($r['start_date'], 'D, d M') . ' at ' . $fmt($r['leave_at']);
    }
    $range = format_date($r['start_date'], 'd M') . ($r['end_date'] !== $r['start_date'] ? ' – ' . format_date($r['end_date'], 'd M') : '');
    return ($r['leave_type_name'] ?? 'Leave') . ' · ' . e((string) $r['working_days']) . ' day(s) · ' . $range;
};
?>
<h2 class="section">Team requests</h2>
<p class="small muted" style="margin:0 0 12px">Leave and early-go requests from the people who report to you. Approve to send to HR for the final decision, or reject.</p>

<?php if (!$pending): ?>
    <div class="card card-body muted"><?= icon('check-circle', 'icon icon-sm') ?> Nothing waiting for your approval.</div>
<?php else: ?>
    <?php foreach ($pending as $r): ?>
        <div class="card card-body" style="margin-bottom:12px">
            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap">
                <div><b><?= e($r['full_name']) ?></b> <span class="small muted"><?= e($r['employee_code']) ?></span>
                    <div class="small"><?= $r['kind'] === 'early_leave' ? '<span class="badge badge-purple">Leave early</span>' : '<span class="badge badge-teal">Leave</span>' ?> <?= $line($r) ?></div>
                </div>
            </div>
            <?php if (!empty($r['reason'])): ?><div class="small" style="margin-top:6px"><span class="muted">Reason:</span> <?= e($r['reason']) ?></div><?php endif; ?>
            <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap">
                <form method="post" action="<?= e(url('/portal/team/' . $r['id'] . '/approve')) ?>" style="flex:1;min-width:120px"><?= csrf_field() ?>
                    <button class="btn btn-success btn-block" type="submit"><?= icon('check', 'icon icon-sm') ?> Approve → HR</button></form>
                <button class="btn btn-danger" type="button" data-open-dialog="team-reject-<?= (int) $r['id'] ?>"><?= icon('x', 'icon icon-sm') ?> Reject</button>
            </div>
        </div>
        <dialog class="modal" id="team-reject-<?= (int) $r['id'] ?>">
            <form method="post" action="<?= e(url('/portal/team/' . $r['id'] . '/reject')) ?>"><?= csrf_field() ?>
                <div class="modal-head"><h2>Reject — <?= e($r['full_name']) ?></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
                <div class="modal-body"><p class="small muted" style="margin-top:0">This is final — the request is rejected and HR is told. The employee sees it as rejected.</p>
                    <div class="field"><label for="note-<?= (int) $r['id'] ?>">Reason (shown to the employee)</label><textarea id="note-<?= (int) $r['id'] ?>" name="note" maxlength="500" rows="2"></textarea></div></div>
                <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-danger" type="submit">Reject</button></div>
            </form>
        </dialog>
    <?php endforeach; ?>
<?php endif; ?>

<?php
$decided = array_values(array_filter($recent, fn ($r) => ($r['manager_status'] ?? null) !== 'pending'));
if ($decided): ?>
    <h3 class="section" style="margin-top:20px">Recently decided</h3>
    <div class="card"><table class="table"><tbody>
        <?php foreach (array_slice($decided, 0, 15) as $r): ?>
            <tr>
                <td><b><?= e($r['full_name']) ?></b><div class="small muted"><?= $line($r) ?></div></td>
                <td style="text-align:right">
                    <?php if ($r['manager_status'] === 'approved'): ?>
                        <?= status_badge($r['status'] === 'approved' ? 'approved' : ($r['status'] === 'rejected' ? 'failed' : 'pending'),
                            $r['status'] === 'approved' ? 'Approved by HR' : ($r['status'] === 'rejected' ? 'HR rejected' : 'You approved · with HR')) ?>
                    <?php else: ?><?= status_badge('failed', 'You rejected') ?><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
