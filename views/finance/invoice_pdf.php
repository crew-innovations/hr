<?php
/** @var array $invoice @var string $company @var ?string $logo @var string $bank @var ?string $signature @var string $base */
$signature = $signature ?? null;
$fontDir = base_path('public/assets/fonts');
$i = $invoice;
$c = $i['currency'];
// money: always 2 decimals, amount then currency (matches the Crew invoice generator)
$m = static fn ($n) => number_format((float) $n, 2) . ' ' . $c;
$d = static function ($v) {
    if (!$v) {
        return '';
    }
    $t = strtotime((string) $v);
    return date('M j', $t) . '<sup>' . date('S', $t) . '</sup>, ' . date('Y', $t);
};
$paid = (float) ($i['amount_paid'] ?? 0);
$discount = (float) ($i['discount_amount'] ?? 0);
$balance = (float) $i['total'] - $paid;
$taxPct = rtrim(rtrim((string) $i['tax_percent'], '0'), '.');
?>
<!doctype html><html><head><meta charset="utf-8"><style>
  @font-face { font-family: 'Lato'; font-style: normal; font-weight: 400; src: url('<?= e($fontDir) ?>/Lato-Regular.ttf') format('truetype'); }
  @font-face { font-family: 'Lato'; font-style: normal; font-weight: 700; src: url('<?= e($fontDir) ?>/Lato-Bold.ttf') format('truetype'); }
  @font-face { font-family: 'LatoLight'; font-style: normal; font-weight: 400; src: url('<?= e($fontDir) ?>/Lato-Light.ttf') format('truetype'); }
  @page { margin: 44px 40px 40px; }
  * { box-sizing: border-box; }
  body { font-family: 'Lato', sans-serif; color: #222; font-size: 13px; }
  .row:after { content: ""; display: table; clear: both; }
  .col-l { float: left; width: 48%; }
  .col-r { float: right; width: 52%; }
  img.logo { width: 150px; }
  h1.invoice { text-align: right; font-family: 'LatoLight', 'Lato', sans-serif; font-size: 38px; font-weight: 400; color: #333; margin: 0; letter-spacing: 1px; }
  .num { text-align: right; color: #7a7a7a; font-size: 15px; margin-top: 6px; }
  .company { font-weight: bold; font-size: 13px; margin-top: 26px; letter-spacing: .3px; }
  .company-sub { color: #7a7a7a; font-size: 12px; margin-top: 2px; }
  .bill-label { color: #7a7a7a; margin-top: 22px; }
  .bill-name { font-weight: bold; margin-top: 4px; font-size: 14px; }
  .bill-extra { color: #555; font-size: 12px; margin-top: 2px; }
  table.meta { width: 100%; border-collapse: collapse; margin-top: 26px; }
  table.meta td { padding: 5px 8px; font-size: 13px; }
  table.meta td.k { text-align: right; color: #7a7a7a; padding-right: 26px; }
  table.meta td.v { text-align: center; color: #333; width: 150px; }
  table.meta tr.balance td { background: #f1f1f1; }
  table.meta tr.balance td.k, table.meta tr.balance td.v { color: #222; font-weight: bold; font-size: 15px; padding-top: 9px; padding-bottom: 9px; }
  sup { font-size: .6em; }
  table.items { width: 100%; border-collapse: collapse; margin-top: 40px; }
  table.items thead th { background: #3a3a3a; color: #fff; font-weight: normal; font-size: 13px; padding: 9px 18px; text-align: left; }
  table.items thead th.c { text-align: center; }
  table.items thead th.n { text-align: right; }
  table.items tbody td { padding: 12px 18px; border-bottom: 1px solid #e6e6e6; font-size: 14px; vertical-align: top; }
  table.items tbody td.c { text-align: center; }
  table.items tbody td.n { text-align: right; white-space: nowrap; }
  table.items tbody tr:last-child td { border-bottom: none; }
  .totals { float: right; width: 270px; margin-top: 110px; }
  .totals table { width: 100%; border-collapse: collapse; }
  .totals td { padding: 6px 10px; font-size: 13px; }
  .totals td.k { color: #7a7a7a; font-weight: bold; }
  .totals td.v { text-align: right; }
  .totals tr.grand td { color: #222; font-weight: bold; border-top: 1px solid #ddd; padding-top: 9px; }
  .notes { clear: both; margin-top: 28px; color: #7a7a7a; font-size: 12px; }
  .notes p { color: #333; font-size: 13px; margin-top: 4px; }
  table.bottom { width: 100%; border-collapse: collapse; margin-top: 26px; }
  table.bottom td { vertical-align: bottom; }
  .bank h3 { font-size: 16px; font-weight: bold; margin: 0 0 8px; }
  .bank div { font-size: 13px; line-height: 1.6; }
  .seal { text-align: right; }
  .seal img { max-width: 210px; max-height: 165px; }
  /* pinned to the bottom of the page, so it always sits at the very end */
  .inv-footer { position: fixed; bottom: 6px; left: 0; right: 0; text-align: center; color: #aaa; font-size: 11px; border-top: 1px solid #eee; padding-top: 8px; }
</style></head><body>

<div class="row">
  <div class="col-l">
    <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><?php endif; ?>
    <div class="company"><?= e((string) $company) ?></div>
    <div class="bill-label">Bill To:</div>
    <?php if (trim((string) ($i['bill_to'] ?? '')) !== ''): ?>
      <div class="bill-name"><?= nl2br(e(trim((string) $i['bill_to']))) ?></div>
    <?php else: ?>
      <div class="bill-name"><?= e($i['client_name']) ?></div>
      <?php if (!empty($i['client_company']) && $i['client_company'] !== $i['client_name']): ?><div class="bill-extra"><?= e((string) $i['client_company']) ?></div><?php endif; ?>
      <?php if (!empty($i['client_address'])): ?><div class="bill-extra"><?= nl2br(e((string) $i['client_address'])) ?></div><?php endif; ?>
    <?php endif; ?>
  </div>
  <div class="col-r">
    <h1 class="invoice">INVOICE</h1>
    <div class="num"># <?= e($i['invoice_number']) ?></div>
    <table class="meta">
      <tr><td class="k">Date:</td><td class="v"><?= $d($i['issue_date']) ?></td></tr>
      <?php if (!empty($i['payment_terms'])): ?><tr><td class="k">Payment Terms:</td><td class="v"><?= e($i['payment_terms']) ?></td></tr><?php endif; ?>
      <?php if (!empty($i['due_date'])): ?><tr><td class="k">Due Date:</td><td class="v"><?= $d($i['due_date']) ?></td></tr><?php endif; ?>
      <tr class="balance"><td class="k">Balance Due:</td><td class="v"><?= e($m($balance)) ?></td></tr>
    </table>
  </div>
</div>

<table class="items">
  <thead><tr>
    <th style="width:52%">Item</th><th class="c" style="width:14%">Quantity</th>
    <th class="n" style="width:15%">Rate</th><th class="n" style="width:19%">Amount</th>
  </tr></thead>
  <tbody>
    <?php foreach ($i['items'] as $it): ?>
      <tr>
        <td><?= e($it['description']) ?></td>
        <td class="c"><?= e(rtrim(rtrim((string) $it['quantity'], '0'), '.')) ?></td>
        <td class="n"><?= e($m($it['unit_price'])) ?></td>
        <td class="n"><?= e($m($it['amount'])) ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<div class="totals">
  <table>
    <tr><td class="k">Subtotal:</td><td class="v"><?= e($m($i['subtotal'])) ?></td></tr>
    <?php if ($discount > 0): ?><tr><td class="k">Discount:</td><td class="v">- <?= e($m($discount)) ?></td></tr><?php endif; ?>
    <?php if ((float) $i['tax_amount'] > 0): ?><tr><td class="k">Tax<?= $taxPct !== '0' && $taxPct !== '' ? ' (' . e($taxPct) . '%)' : '' ?>:</td><td class="v"><?= e($m($i['tax_amount'])) ?></td></tr><?php endif; ?>
    <tr><td class="k">Total:</td><td class="v"><?= e($m($i['total'])) ?></td></tr>
    <?php if ($paid > 0): ?><tr><td class="k">Amount Paid:</td><td class="v">- <?= e($m($paid)) ?></td></tr><?php endif; ?>
    <tr class="grand"><td class="k">Balance Due:</td><td class="v"><?= e($m($balance)) ?></td></tr>
  </table>
</div>
<div style="clear:both"></div>

<?php if (!empty($i['notes'])): ?><div class="notes">Notes:<p><?= nl2br(e($i['notes'])) ?></p></div><?php endif; ?>

<table class="bottom"><tr>
  <td style="width:60%" class="bank">
    <?php if (trim((string) $bank) !== ''): ?><h3>Bank Account details</h3><div><?= nl2br(e(trim((string) $bank))) ?></div><?php endif; ?>
  </td>
  <td style="width:40%" class="seal">
    <?php if ($signature): ?><img src="<?= e($signature) ?>" alt=""><?php endif; ?>
  </td>
</tr></table>

<div class="inv-footer">This is a computer-generated invoice.</div>

</body></html>
