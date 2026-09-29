<?php
/**
 * Allowance rows of a salary form: allowances[typeId][on|amount|mode].
 * @var list<array<string,mixed>> $types allowance types
 * @var array<int,array<string,mixed>> $lines current allowances keyed by type id
 */
$lines ??= [];
$oldRows = old('allowances', null);
$oldRows = is_array($oldRows) ? $oldRows : null;
$idp = $idp ?? 'al';
?>
<div class="allowance-rows">
    <div class="allowance-rows-head">
        <div><strong>Allowances</strong><div class="muted small">Tick each allowance this employee gets. <b>Fixed</b> is added to every salary automatically. <b>With receipts</b> is paid when the employee uploads receipts in the app, up to the amount each month (0 = no limit).</div></div>
        <?php if (can('allowances.manage')): ?><a class="btn btn-sm" href="<?= e(url('/allowances#types')) ?>"><?= icon('plus', 'icon icon-sm') ?> Allowance types</a><?php endif; ?>
    </div>
    <?php if (!$types): ?>
        <p class="muted small" style="margin:8px 0 0">No allowance types yet. Add Health, Travel, Fuel… under <a href="<?= e(url('/allowances#types')) ?>">Allowances → Allowance types</a>.</p>
    <?php endif; ?>
    <?php foreach ($types as $t):
        $tid = (int) $t['id'];
        $line = $lines[$tid] ?? null;
        if (!$line && !(int) $t['is_active']) { continue; }
        $row = $oldRows !== null ? ($oldRows[$tid] ?? []) : ($line ? ['on' => '1', 'amount' => $line['amount'], 'mode' => (int) $line['requires_receipt'] ? 'receipts' : 'fixed'] : []);
        $on = !empty($row['on']); ?>
        <div class="allowance-row<?= $on ? ' on' : '' ?>" data-allowance-row>
            <label class="check allowance-name"><input type="checkbox" name="allowances[<?= $tid ?>][on]" value="1" <?= $on ? 'checked' : '' ?> data-allowance-toggle> <?= e($t['name']) ?></label>
            <div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input id="<?= e($idp . '_' . $tid) ?>" type="text" inputmode="decimal" name="allowances[<?= $tid ?>][amount]" value="<?= e((string) ($row['amount'] ?? '')) ?>" placeholder="Monthly amount" aria-label="<?= e($t['name']) ?> amount" class="<?= has_error("allowances.$tid") ?>"></div>
            <select name="allowances[<?= $tid ?>][mode]" aria-label="<?= e($t['name']) ?> payment">
                <option value="fixed" <?= ($row['mode'] ?? 'fixed') === 'fixed' ? 'selected' : '' ?>>Fixed every month</option>
                <option value="receipts" <?= ($row['mode'] ?? '') === 'receipts' ? 'selected' : '' ?>>With receipts (up to amount)</option>
            </select>
            <?= error_for("allowances.$tid") ?>
        </div>
    <?php endforeach; ?>
</div>
