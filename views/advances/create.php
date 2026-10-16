<?php $ed = $advance ?? null; $v = static fn (string $k, mixed $d = '') => old($k, $ed[$k] ?? $d); ?>
<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/advances')) ?>">Salary advances</a> / <?= $ed ? '#' . (int) $ed['id'] : 'New' ?></div><h1><?= $ed ? 'Edit salary advance' : 'New salary advance' ?></h1></div></div>
<form class="card" method="post" action="<?= e(url($ed ? '/advances/' . $ed['id'] . '/update' : '/advances')) ?>" style="max-width:820px">
    <?= csrf_field() ?>
    <div class="form-section">
        <div class="form-grid">
            <div class="field span-2"><label for="employee_id">Employee *</label><select id="employee_id" name="employee_id" required<?= $ed ? ' disabled' : '' ?> class="<?= has_error('employee_id') ?>"><option value="">— Select employee —</option>
                <?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($emp['id'], old('employee_id', $preselect)) ?>><?= e($emp['full_name'] . ' (' . $emp['employee_code'] . ')') ?></option><?php endforeach; ?></select><?= error_for('employee_id') ?></div>
            <div class="field"><label for="amount">Amount *</label><div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input id="amount" name="amount" inputmode="decimal" required value="<?= e($v('amount')) ?>" class="<?= has_error('amount') ?>"></div><?= error_for('amount') ?></div>
            <div class="field"><label for="advance_date">Date given *</label><input type="date" id="advance_date" name="advance_date" required value="<?= e($v('advance_date', date('Y-m-d'))) ?>"></div>
            <div class="field"><label for="payment_method">Paid by</label><select id="payment_method" name="payment_method"><?php foreach (['cash' => 'Cash', 'bank_transfer' => 'Bank Transfer', 'other' => 'Other'] as $k => $l): ?><option value="<?= $k ?>"<?= selected($k, $v('payment_method', 'cash')) ?>><?= $l ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="reference">Reference</label><input id="reference" name="reference" maxlength="100" value="<?= e($v('reference')) ?>" placeholder="Voucher / transaction no."></div>
            <div class="field span-2"><label for="reason">Reason</label><input id="reason" name="reason" maxlength="255" value="<?= e($v('reason')) ?>"></div>
        </div>
    </div>
    <div class="form-section">
        <div class="form-section-title">Settlement</div>
        <div class="form-section-desc">How the advance is recovered from salary.</div>
        <div class="form-grid">
            <div class="field"><label for="settlement_start">First payroll month *</label><input type="month" id="settlement_start" name="settlement_start" required value="<?= e($v('settlement_start', $nextPeriod)) ?>" class="<?= has_error('settlement_start') ?>"><?= error_for('settlement_start') ?></div>
            <div class="field"><label>Deduct</label>
                <label class="check"><input type="radio" name="settlement_mode" value="full" <?= old('settlement_mode', !empty($ed['installment_amount']) ? 'installments' : 'full') === 'full' ? 'checked' : '' ?>> Full amount in one payroll</label>
                <label class="check mt-1"><input type="radio" name="settlement_mode" value="installments" <?= old('settlement_mode', !empty($ed['installment_amount']) ? 'installments' : 'full') === 'installments' ? 'checked' : '' ?>> Monthly installments</label></div>
            <div class="field" data-show-when="settlement_mode=installments"><label for="installment_amount">Installment per month</label><div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input id="installment_amount" name="installment_amount" inputmode="decimal" value="<?= e($v('installment_amount')) ?>" class="<?= has_error('installment_amount') ?>"></div><?= error_for('installment_amount') ?>
                <div class="help">e.g. Rs. 20,000 advance at Rs. 10,000/month is settled over two payrolls.</div></div>
            <div class="field span-2"><label for="notes">Notes</label><textarea id="notes" name="notes" rows="2"><?= e($v('notes')) ?></textarea></div>
        </div>
    </div>
    <div class="form-actions"><a class="btn" href="<?= e(url($ed ? '/advances/' . $ed['id'] : '/advances')) ?>">Cancel</a><button class="btn btn-primary" type="submit">Save advance</button></div>
</form>
