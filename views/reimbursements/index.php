<?php
/** @var string $status @var list<array<string,mixed>> $rows @var array<string,int> $counts
 *  @var list<array<string,mixed>> $owedByEmployee @var float $owedTotal @var array<string,string> $categories */
$manage = can('reimbursements.manage');
$badge = [
    'pending' => ['badge-yellow', 'Pending'],
    'approved' => ['badge-green', 'Owed'],
    'paid' => ['badge-blue', 'Paid'],
    'rejected' => ['badge-red', 'Rejected'],
    'cancelled' => ['badge-gray', 'Cancelled'],
];
$cat = fn ($c) => $categories[(string) $c] ?? ucfirst((string) $c);
?>
<div class="page-head">
    <div><h1>Reimbursements</h1><p>Money employees spent from their own pocket for the company (tea, food, small supplies). Approve a claim and it becomes what the company owes them; mark it <b>Paid</b> once you have paid them back.</p></div>
</div>

<?php if ($owedByEmployee): ?>
<div class="card">
    <div class="card-head"><h2><?= icon('coins', 'icon') ?> Company owes</h2><span class="badge badge-amber">Total <?= e(money($owedTotal)) ?></span></div>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Employee</th><th class="num">Owed</th><th class="num">Entries</th></tr></thead>
        <tbody><?php foreach ($owedByEmployee as $o): ?>
            <tr>
                <td><a href="<?= e(url('/employees/' . $o['employee_id'])) ?>"><?= e($o['full_name']) ?></a><div class="small muted"><?= e($o['employee_code']) ?></div></td>
                <td class="num strong"><?= e(money($o['owed'])) ?></td>
                <td class="num"><?= (int) $o['items'] ?></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
</div>
<?php endif; ?>

<div class="card <?= $owedByEmployee ? 'mt-3' : '' ?>">
    <div class="card-head"><h2><?= icon('receipt', 'icon') ?> Claims</h2></div>
    <nav class="tabs">
        <?php foreach (['pending' => 'Pending', 'approved' => 'Owed', 'paid' => 'Paid', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'all' => 'All'] as $k => $l): ?>
            <a href="<?= e(url('/reimbursements', ['status' => $k])) ?>" class="<?= $status === $k ? 'active' : '' ?>"><?= e($l) ?><?= $k !== 'all' && !empty($counts[$k]) ? ' (' . (int) $counts[$k] . ')' : '' ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$rows): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'coins', 'title' => $status === 'pending' ? 'No claims waiting' : 'Nothing here', 'text' => 'Allowed employees add out-of-pocket expenses from the app. Turn it on per employee on the employee form ("Reimbursements").']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Spent on</th><th>For</th><th class="num">Amount</th><th>Status</th><th></th></tr></thead>
        <tbody><?php foreach ($rows as $c): [$cls, $text] = $badge[$c['status']] ?? ['badge-gray', ucfirst((string) $c['status'])]; ?>
            <tr>
                <td><a class="strong" href="<?= e(url('/employees/' . $c['employee_id'])) ?>"><?= e($c['full_name']) ?></a><div class="small muted"><?= e($c['employee_code']) ?></div></td>
                <td><div class="nowrap"><?= e(format_date($c['spent_on'], 'D, d M Y')) ?></div><div class="small muted">sent <?= e(format_datetime($c['created_at'])) ?></div></td>
                <td style="max-width:280px"><span class="badge badge-blue"><?= e($cat($c['category'])) ?></span>
                    <?php if (!empty($c['note'])): ?><div class="small"><?= e($c['note']) ?></div><?php endif; ?>
                    <?php if (!empty($c['receipt_path'])): ?><div class="small"><a class="btn btn-xs" target="_blank" rel="noopener" href="<?= e(url('/reimbursements/' . $c['id'] . '/receipt')) ?>"><?= icon(($c['receipt_mime'] ?? '') === 'application/pdf' ? 'file' : 'eye', 'icon icon-sm') ?> Receipt</a></div><?php endif; ?>
                    <?php if (!empty($c['review_note'])): ?><div class="small muted">HR: <?= e($c['review_note']) ?></div><?php endif; ?></td>
                <td class="num strong"><?= e(money($c['amount'])) ?></td>
                <td><span class="badge <?= e($cls) ?>"><?= e($text) ?></span>
                    <?php if ($c['status'] === 'paid' && !empty($c['paid_at'])): ?><div class="small muted"><?= e(format_date($c['paid_at'], 'd M')) ?></div><?php endif; ?></td>
                <td class="actions">
                    <?php if ($manage && $c['status'] === 'pending'): ?>
                        <form method="post" action="<?= e(url('/reimbursements/' . $c['id'] . '/approve')) ?>" class="inline">
                            <?= csrf_field() ?><button class="btn btn-xs btn-success" type="submit"><?= icon('check', 'icon icon-sm') ?> Approve</button>
                        </form>
                        <form method="post" action="<?= e(url('/reimbursements/' . $c['id'] . '/reject')) ?>" class="inline reimb-reject">
                            <?= csrf_field() ?>
                            <input type="text" name="note" maxlength="500" placeholder="reason (optional)" style="width:130px;font-size:.8rem;padding:3px 6px">
                            <button class="btn btn-xs btn-danger" type="submit">Reject</button>
                        </form>
                    <?php elseif ($manage && $c['status'] === 'approved'): ?>
                        <form method="post" action="<?= e(url('/reimbursements/' . $c['id'] . '/paid')) ?>" data-confirm="Mark <?= e(money($c['amount'])) ?> to <?= e($c['full_name']) ?> as paid? This clears what the company owes for it.">
                            <?= csrf_field() ?><button class="btn btn-xs btn-primary" type="submit"><?= icon('coins', 'icon icon-sm') ?> Mark paid</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
