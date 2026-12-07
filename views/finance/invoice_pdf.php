<?php
/** @var array $invoice @var string $company @var ?string $logo @var string $bank @var ?string $signature @var string $base */
$signature = $signature ?? null;
$fontDir = base_path('public/assets/fonts');
$i = $invoice;
$c = $i['currency'];
$m = static function ($n) use ($c) {
    $n = (float) $n;
    $s = fmod($n, 1.0) === 0.0 ? number_format($n, 0) : number_format($n, 2);
    return $s . ' ' . $c;
};
$tax = static fn ($n) => number_format((float) $n, 2) . ' ' . $c;
$d = static function ($v) {
    if (!$v) {
        return '';
    }
    $t = strtotime((string) $v);
    return date('M j', $t) . '<sup>' . date('S', $t) . '</sup>, ' . date('Y', $t);
};
$balance = (float) $i['total'] - (float) $i['amount_paid'];
?>
<!doctype html><html><head><meta charset="utf-8"><style>
  @font-face { font-family: 'Lato'; font-style: normal; font-weight: 400; src: url('<?= e($fontDir) ?>/Lato-Regular.ttf') format('truetype'); }
  @font-face { font-family: 'Lato'; font-style: normal; font-weight: 700; src: url('<?= e($fontDir) ?>/Lato-Bold.ttf') format('truetype'); }
  @font-face { font-family: 'LatoLight'; font-style: normal; font-weight: 400; src: url('<?= e($fontDir) ?>/Lato-Light.ttf') format('truetype'); }
  @page { margin: 34px 40px; }
  * { box-sizing: border-box; }
  body { font-family: 'Lato', sans-serif; color: #2b2b2b; font-size: 12px; }
  .row { width: 100%; }
  .row:after { content: ""; display: table; clear: both; }
  .col-l { float: left; width: 50%; }
  .col-r { float: right; width: 50%; }
  h1.invoice { text-align: right; font-family: 'LatoLight', 'Lato', sans-serif; font-size: 44px; font-weight: 400; color: #c3c8d0; margin: 0; letter-spacing: 1px; }
  .num { text-align: right; color: #8b929c; font-size: 13px; margin-top: 2px; }
  .logo { height: 92px; }
  .company { font-weight: bold; font-size: 13px; margin-top: 24px; }
  .label { color: #8b929c; }
  .billto .label { font-size: 12px; margin-top: 10px; }
  .billto .name { font-weight: bold; font-size: 15px; }
  table.meta { width: 100%; border-collapse: collapse; margin-top: 30px; }
  table.meta td { padding: 6px 8px; font-size: 13px; }
  table.meta td.k { text-align: right; color: #8b929c; width: 55%; }
  table.meta td.v { text-align: right; font-weight: bold; }
  table.meta tr.due td { background: #eef0f3; font-size: 15px; }
  table.items { width: 100%; border-collapse: collapse; margin-top: 36px; }
  table.items thead th { background: #2f3236; color: #fff; font-weight: bold; padding: 10px 10px; text-align: right; font-size: 12px; }
  table.items thead th.first { text-align: left; }
  table.items tbody td { padding: 12px 10px; border-bottom: 1px solid #ececec; text-align: right; font-size: 13px; }
  table.items tbody td.first { text-align: left; }
  table.totals { width: 46%; border-collapse: collapse; float: right; }
  table.totals td { padding: 7px 10px; font-size: 13px; }
  table.totals td.k { color: #6b7280; font-weight: bold; text-align: left; }
  table.totals td.v { text-align: right; }
  .notes-label { color: #8b929c; margin-top: 44px; }
  .bank h3 { margin: 6px 0 8px; font-size: 14px; }
  .bank div { line-height: 1.7; font-size: 12.5px; }
</style></head><body>

<div class="row">
  <div class="col-l">
    <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><?php endif; ?>
    <div class="company"><?= e((string) $company) ?>.</div>
    <div class="billto"><div class="label">Bill To:</div>
      <?php if (trim((string) ($i['bill_to'] ?? '')) !== ''): ?>
        <div class="name"><?= nl2br(e(trim((string) $i['bill_to']))) ?></div>
      <?php else: ?>
        <div class="name"><?= e($i['client_name']) ?></div>
        <?php if (!empty($i['client_company']) && $i['client_company'] !== $i['client_name']): ?><div class="label" style="font-weight:normal;margin-top:1px"><?= e((string) $i['client_company']) ?></div><?php endif; ?>
        <?php if (!empty($i['client_address'])): ?><div class="label" style="font-weight:normal;margin-top:2px"><?= nl2br(e((string) $i['client_address'])) ?></div><?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-r">
    <h1 class="invoice">INVOICE</h1>
    <div class="num"># <?= e($i['invoice_number']) ?></div>
    <table class="meta">
      <tr><td class="k">Date:</td><td class="v"><?= $d($i['issue_date']) ?></td></tr>
      <?php if (!empty($i['payment_terms'])): ?><tr><td class="k">Payment Terms:</td><td class="v"><?= e($i['payment_terms']) ?></td></tr><?php endif; ?>
      <?php if (!empty($i['due_date'])): ?><tr><td class="k">Due Date:</td><td class="v"><?= $d($i['due_date']) ?></td></tr><?php endif; ?>
      <tr class="due"><td class="k">Balance Due:</td><td class="v"><?= e($m($balance)) ?></td></tr>
    </table>
  </div>
</div>

<table class="items">
  <thead><tr><th class="first">Item</th><th>Quantity</th><th>Rate</th><th>Amount</th></tr></thead>
  <tbody>
    <?php foreach ($i['items'] as $it): ?>
      <tr>
        <td class="first"><?= e($it['description']) ?></td>
        <td><?= e(rtrim(rtrim((string) $it['quantity'], '0'), '.')) ?></td>
        <td><?= e(number_format((float) $it['unit_price'], 2)) ?></td>
        <td><?= e($m($it['amount'])) ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<!-- space so the totals sit lower on the page, as in the template -->
<div style="height:150px"></div>

<div class="row">
  <table class="totals">
    <tr><td class="k">Subtotal:</td><td class="v"><?= e($m($i['subtotal'])) ?></td></tr>
    <?php if ((float) ($i['discount_amount'] ?? 0) > 0): ?><tr><td class="k">Discount:</td><td class="v">- <?= e($m($i['discount_amount'])) ?></td></tr><?php endif; ?>
    <tr><td class="k">Tax:</td><td class="v"><?= e($tax($i['tax_amount'])) ?></td></tr>
    <tr><td class="k">Total Due:</td><td class="v"><?= e($m($i['total'])) ?></td></tr>
  </table>
</div>

<div style="clear:both"></div>
<?php if (!empty($i['notes'])): ?><div class="notes-label">Notes:</div><div style="margin-top:4px"><?= nl2br(e($i['notes'])) ?></div><?php endif; ?>
<div class="row" style="margin-top:30px">
  <div style="float:left;width:58%">
    <?php if (trim((string) $bank) !== ''): ?>
      <div class="bank"><h3>Bank Account details</h3><div><?= nl2br(e(trim((string) $bank))) ?></div></div>
    <?php endif; ?>
  </div>
  <?php if ($signature): ?><div style="float:right;width:40%;text-align:right"><img src="<?= e($signature) ?>" style="max-height:150px;max-width:100%"></div><?php endif; ?>
</div>

</body></html>
