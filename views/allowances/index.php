<?php $manage = can('allowances.manage'); ?>
<div class="page-head">
    <div><h1>Allowances</h1><p>Health, travel and other allowances are set in each employee's <b>salary</b>. Receipts uploaded by employees are listed here<?= $auto ? ' and paid automatically' : ' for approval' ?>.</p></div>
</div>
<div class="alert alert-<?= $window['open'] ? 'success' : 'info' ?>"><?= icon('calendar') ?><div>
    <?php if ($window['always']): ?>Employees can upload receipts on any day.
    <?php elseif ($window['open']): ?><b>Receipt uploads are open</b> until <?= e(format_date($window['closes'], 'd M')) ?>. Employees were reminded in the app.
    <?php else: ?>Receipt uploads open automatically on <b><?= e(format_date($window['opens'], 'd M')) ?></b> and close at the end of the month. Employees get a reminder in the app.<?php endif; ?>
    <?= $auto ? 'Claims within the monthly amount are added to that month\'s salary straight away; you can reverse one until payroll is finalized.' : 'Each claim waits for your approval.' ?>
    <a href="<?= e(url('/settings/portal')) ?>">Change</a></div></div>

<div class="card">
    <div class="card-head"><h2><?= icon('receipt', 'icon') ?> Claims</h2></div>
    <nav class="tabs">
        <?php foreach (['pending' => 'Pending', 'conditional' => 'Awaiting bills', 'approved' => $auto ? 'Paid' : 'Approved', 'rejected' => 'Rejected / reversed', 'cancelled' => 'Cancelled', 'all' => 'All'] as $k => $l): ?>
            <a href="<?= e(url('/allowances', ['status' => $k])) ?>" class="<?= $status === $k ? 'active' : '' ?>"><?= e($l) ?><?= $k !== 'all' && !empty($counts[$k]) ? ' (' . (int) $counts[$k] . ')' : '' ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$claims): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'receipt', 'title' => $status === 'pending' ? 'No claims waiting' : 'Nothing here', 'text' => 'Employees with a receipt-based allowance submit claims with photos or PDFs of their receipts from the app.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Allowance</th><th>Expense</th><th class="num">Claimed</th><th>Receipts</th><th>Status</th><th></th></tr></thead>
        <tbody><?php foreach ($claims as $c): ?>
            <tr>
                <td><a class="strong" href="<?= e(url('/employees/' . $c['employee_id'], ['tab' => 'allowances'])) ?>"><?= e($c['full_name']) ?></a><div class="small muted"><?= e($c['employee_code']) ?></div></td>
                <td><span class="badge badge-blue"><?= e($c['type_name']) ?></span>
                    <div class="small muted"><?= (float) $c['limit_amount'] > 0 ? 'Limit ' . e(money($c['limit_amount'])) . '/month' : 'No monthly limit' ?></div>
                    <?php if (isset($remaining[$c['id']]) && $remaining[$c['id']] !== null): ?><div class="small muted"><?= e(\App\Support\Money::format($remaining[$c['id']])) ?> left in <?= e(period_label($defaults[$c['id']])) ?></div><?php endif; ?></td>
                <td style="max-width:280px"><div class="nowrap"><?= e(format_date($c['expense_date'], 'D, d M Y')) ?></div><div class="small"><?= e($c['description']) ?></div>
                    <div class="small muted">sent <?= e(format_datetime($c['created_at'])) ?></div>
                    <?php if ($c['status'] === 'conditional' && !empty($c['condition_note'])): ?><div class="small" style="color:var(--warning,#b45309)"><?= icon('alert', 'icon icon-sm') ?> Condition: <?= e($c['condition_note']) ?></div><?php endif; ?>
                    <?php if ($c['review_note']): ?><div class="small muted">HR: <?= e($c['review_note']) ?></div><?php endif; ?></td>
                <td class="num strong"><?= e(money($c['amount'])) ?>
                    <?php if ($c['status'] === 'approved'): ?><div class="small muted"><?= $c['reviewer'] ? 'Approved' : 'Added' ?> <?= e(money($c['approved_amount'])) ?><br>to <?= e(period_label($c['pay_period'])) ?> salary</div><?php endif; ?></td>
                <td><?php foreach ($receipts[$c['id']] ?? [] as $i => $r): ?>
                    <a class="btn btn-xs" target="_blank" rel="noopener" href="<?= e(url('/allowances/claims/' . $c['id'] . '/receipts/' . $r['id'])) ?>" title="<?= e($r['original_name']) ?>"><?= icon($r['mime_type'] === 'application/pdf' ? 'file' : 'eye', 'icon icon-sm') ?> Receipt <?= $i + 1 ?></a>
                <?php endforeach; ?><?php if (empty($receipts[$c['id']])): ?><span class="small muted">—</span><?php endif; ?></td>
                <td><?php if ($c['status'] === 'conditional'): ?><span class="badge badge-amber">Awaiting bills</span><?php else: ?><?= status_badge($c['status'] === 'approved' ? 'completed' : ($c['status'] === 'rejected' ? 'failed' : $c['status']), ucfirst($c['status'])) ?><?php endif; ?><?php if ($c['reviewer']): ?><div class="small muted"><?= e($c['reviewer']) ?></div><?php endif; ?></td>
                <td class="actions">
                    <?php if ($c['status'] === 'pending' && $manage): ?>
                        <button class="btn btn-xs btn-success" type="button" data-open-dialog="approve-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/approve')) ?>"
                            data-fill-mode="fully" data-fill-employee-name="<?= e($c['full_name']) ?>" data-fill-approved-amount="<?= e($c['amount']) ?>" data-fill-claimed="<?= e(money($c['amount'])) ?>" data-fill-claimed-minor="<?= e(\App\Support\Money::toMinor($c['amount'])) ?>" data-fill-pay-period="<?= e($defaults[$c['id']]) ?>" title="Approve the whole claimed amount"><?= icon('check', 'icon icon-sm') ?> Approve fully</button>
                        <button class="btn btn-xs btn-primary" type="button" data-open-dialog="approve-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/approve')) ?>"
                            data-fill-mode="partially" data-fill-employee-name="<?= e($c['full_name']) ?>" data-fill-approved-amount="<?= e($c['amount']) ?>" data-fill-claimed="<?= e(money($c['amount'])) ?>" data-fill-claimed-minor="<?= e(\App\Support\Money::toMinor($c['amount'])) ?>" data-fill-pay-period="<?= e($defaults[$c['id']]) ?>" title="Approve only part of the amount and give a reason for the rest"><?= icon('check', 'icon icon-sm') ?> Approve partially</button>
                        <button class="btn btn-xs" type="button" data-open-dialog="condition-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/condition')) ?>" data-fill-employee-name="<?= e($c['full_name']) ?>" title="Approve only after the employee hands in the original hard bills"><?= icon('clock', 'icon icon-sm') ?> On condition</button>
                        <button class="btn btn-xs btn-danger" type="button" data-open-dialog="reject-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/reject')) ?>" data-fill-employee-name="<?= e($c['full_name']) ?>">Reject</button>
                    <?php elseif ($c['status'] === 'conditional' && $manage): ?>
                        <button class="btn btn-xs btn-success" type="button" data-open-dialog="approve-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/approve')) ?>"
                            data-fill-mode="fully" data-fill-employee-name="<?= e($c['full_name']) ?>" data-fill-approved-amount="<?= e($c['amount']) ?>" data-fill-claimed="<?= e(money($c['amount'])) ?>" data-fill-claimed-minor="<?= e(\App\Support\Money::toMinor($c['amount'])) ?>" data-fill-pay-period="<?= e($defaults[$c['id']] ?? '') ?>" title="Bills received — approve the whole claimed amount"><?= icon('check', 'icon icon-sm') ?> Approve fully</button>
                        <button class="btn btn-xs btn-primary" type="button" data-open-dialog="approve-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/approve')) ?>"
                            data-fill-mode="partially" data-fill-employee-name="<?= e($c['full_name']) ?>" data-fill-approved-amount="<?= e($c['amount']) ?>" data-fill-claimed="<?= e(money($c['amount'])) ?>" data-fill-claimed-minor="<?= e(\App\Support\Money::toMinor($c['amount'])) ?>" data-fill-pay-period="<?= e($defaults[$c['id']] ?? '') ?>" title="Approve only part of the amount and give a reason for the rest"><?= icon('check', 'icon icon-sm') ?> Approve partially</button>
                        <button class="btn btn-xs btn-danger" type="button" data-open-dialog="reject-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/reject')) ?>" data-fill-employee-name="<?= e($c['full_name']) ?>">Reject</button>
                    <?php elseif (!empty($reversible[$c['id']]) && $manage): ?>
                        <button class="btn btn-xs btn-danger" type="button" data-open-dialog="reject-dialog" data-form-action="<?= e(url('/allowances/claims/' . $c['id'] . '/reject')) ?>" data-fill-employee-name="<?= e($c['full_name']) ?>" title="Remove this claim from the salary">Reverse</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<div class="grid-2 mt-3">
    <div class="card">
        <div class="card-head"><h2>Who gets which allowance</h2></div>
        <?php if (!$assigned): ?>
            <p class="muted" style="padding:0 20px">No employee has an allowance yet. Open an employee → <b>Salary</b> tab and tick the allowances they get.</p>
        <?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Employee</th><th>Allowance</th><th class="num">Amount</th><th>Receipts</th></tr></thead>
            <tbody><?php foreach ($assigned as $a): ?>
                <tr><td><a href="<?= e(url('/employees/' . $a['employee_id'], ['tab' => 'salary'])) ?>"><?= e($a['full_name']) ?></a></td><td><?= e($a['type_name']) ?></td>
                    <td class="num"><?= (float) $a['monthly_amount'] > 0 ? e(money($a['monthly_amount'])) : '<span class="muted">no limit</span>' ?></td>
                    <td><?= $a['requires_receipt'] ? '<span class="badge badge-amber">With receipts</span>' : '<span class="badge badge-green">Fixed monthly</span>' ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <p class="small muted" style="padding:10px 20px 16px;margin:0">To add, change or stop an allowance, open the employee → <b>Salary</b> → <b>Promote or revise salary</b>.</p>
    </div>

    <div class="card" id="types">
        <div class="card-head"><h2>Allowance types</h2>
            <?php if ($manage): ?><button class="btn btn-sm" type="button" data-open-dialog="type-dialog" data-form-action="<?= e(url('/allowances/types')) ?>" data-fill-name="" data-fill-code="" data-fill-description="" data-checks='{"is_active":true,"tax_exempt_medical":false}'><?= icon('plus', 'icon icon-sm') ?> Add type</button><?php endif; ?></div>
        <div class="table-wrap"><table class="table table-compact">
            <tbody><?php foreach ($types as $t): ?>
                <tr><td class="strong"><?= e($t['name']) ?><div class="small muted"><?= e($t['description'] ?? '') ?></div></td><td><?= e($t['code']) ?></td>
                    <td><?= $t['is_active'] ? status_badge('active') : status_badge('disabled') ?><?= !empty($t['tax_exempt_medical']) ? ' <span class="badge badge-teal">Medical (tax-exempt)</span>' : '' ?></td>
                    <td class="actions"><?php if ($manage): ?><button class="btn btn-xs" type="button" data-open-dialog="type-dialog" data-form-action="<?= e(url('/allowances/types/' . $t['id'])) ?>"
                        data-fill-name="<?= e($t['name']) ?>" data-fill-code="<?= e($t['code']) ?>" data-fill-description="<?= e((string) $t['description']) ?>" data-checks='<?= e(json_encode(['is_active' => (bool) $t['is_active'], 'tax_exempt_medical' => (bool) ($t['tax_exempt_medical'] ?? false)])) ?>'>Edit</button><?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </div>
</div>

<div class="alert alert-info mt-3"><?= icon('info') ?><div><b>Fixed</b> allowances are added to every salary automatically. <b>With receipts</b> allowances are paid from the receipts the employee uploads, up to the monthly amount set in their salary. A new or reversed claim flags that month's payroll for recalculation.</div></div>

<?php if ($manage): ?>
<dialog class="modal" id="approve-dialog" data-currency="<?= e(setting('currency_symbol', 'Rs.')) ?>">
    <form method="post" action="">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Approve <span data-text="mode">claim</span> — <span data-text="employee_name"></span></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <p class="small muted">Claimed: <b data-text="claimed"></b>. For a <b>partial</b> approval lower the amount to just the part you accept (e.g. one receipt in the PDF) and write the reason for the rest below.</p>
            <input type="hidden" name="claimed_minor">
            <div class="form-grid">
                <div class="field"><label for="ap_amount">Approved amount</label><input id="ap_amount" name="approved_amount" inputmode="decimal" required><div class="help" id="ap_reject_hint" hidden></div></div>
                <div class="field"><label for="ap_period">Pay with salary of</label><input id="ap_period" name="pay_period" type="month" required></div>
            </div>
            <div class="field"><label for="ap_note">Reason for any rejected amount (shown to the employee)</label><input id="ap_note" name="note" maxlength="500" placeholder="e.g. Rs 1,200 receipt is not a medical expense"><div class="help">Required when you approve less than claimed.</div></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-success" type="submit">Approve</button></div>
    </form>
</dialog>
<dialog class="modal" id="condition-dialog">
    <form method="post" action="">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Approve on condition — <span data-text="employee_name"></span></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <p class="small muted">The claim is accepted but <b>not paid yet</b>. The employee is asked to meet the condition below (usually hand in the original hard bills). When they do, open the claim from <b>Awaiting bills</b> and <b>Approve fully</b> to add it to the salary.</p>
            <div class="field"><label for="cn_note">Condition (shown to the employee)</label>
                <textarea id="cn_note" name="condition_note" maxlength="500" rows="3"><?= e(\App\Services\AllowanceService::DEFAULT_CONDITION) ?></textarea></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Approve on condition</button></div>
    </form>
</dialog>
<dialog class="modal" id="reject-dialog">
    <form method="post" action="">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Reject / reverse claim — <span data-text="employee_name"></span></h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body"><div class="field"><label for="rj_note">Reason (shown to the employee)</label><textarea id="rj_note" name="note" required maxlength="500" rows="3" placeholder="e.g. The receipt is not readable — please submit a clearer photo."></textarea></div></div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-danger" type="submit">Confirm</button></div>
    </form>
</dialog>
<dialog class="modal" id="type-dialog">
    <form method="post" action="<?= e(url('/allowances/types')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Allowance type</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="field"><label for="at_name">Name</label><input id="at_name" name="name" required maxlength="100" placeholder="e.g. Mobile Allowance"></div>
                <div class="field"><label for="at_code">Code</label><input id="at_code" name="code" required maxlength="20" placeholder="e.g. MOBILE"></div>
            </div>
            <div class="field"><label for="at_desc">Description</label><input id="at_desc" name="description" maxlength="255"></div>
            <label class="check"><input type="checkbox" name="is_active" value="1" checked> Active</label>
            <label class="check"><input type="checkbox" name="tax_exempt_medical" value="1"> Medical allowance — tax-exempt up to 10% of basic (income tax)</label>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</dialog>
<?php endif; ?>
