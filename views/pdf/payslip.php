<?php
/**
 * Payslip PDF (Dompdf). Layout follows the Crew Innovations reference payslip.
 * Dompdf supports tables well but not flex/grid, so layout is table based.
 * No signature block: the footer states the payslip is computer generated.
 *
 * @var array $item @var array $company @var array $earnings @var array $deductions
 * @var string $symbol @var string $maskedAccount @var string $periodLabel
 * @var string $generatedAt @var string $amountInWords @var bool $draft
 */
$fmt = static function ($amount) use ($symbol): string {
    $minor = App\Support\Money::toMinor($amount);
    return e(App\Support\Money::format($minor, $symbol));
};
$paymentModes = ['bank_transfer' => 'Bank Transfer', 'cash' => 'Cash', 'other' => 'Other'];
$gross = $item['gross_earnings'];
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<title><?= e('Payslip — ' . $item['employee_name'] . ' — ' . $periodLabel) ?></title>
<style>
    @page { margin: 0; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Helvetica, Arial, sans-serif; color: #152a4d; font-size: 11pt; }
    .sheet { margin: 26px 28px; border: 1px solid #e3e7ef; }
    .bar td { height: 5px; padding: 0; }
    table { border-collapse: collapse; width: 100%; }
    .header td { padding: 22px 26px 18px; vertical-align: middle; }
    .brand-name { font-size: 18pt; font-weight: bold; color: #152a4d; letter-spacing: .2px; }
    .muted { color: #6b7385; }
    .small { font-size: 8.5pt; }
    .title { font-size: 14pt; font-weight: bold; color: #2553c7; letter-spacing: .6px; }
    .period { font-size: 11pt; font-weight: bold; color: #152a4d; margin-top: 3px; }
    .info td { border-top: 1px solid #e3e7ef; border-right: 1px solid #e3e7ef; padding: 12px 16px 13px; vertical-align: top; }
    .info td:last-child { border-right: 0; }
    .label { font-size: 7.5pt; color: #6b7385; text-transform: uppercase; letter-spacing: .8px; margin-bottom: 5px; }
    .value { font-size: 10.5pt; font-weight: bold; color: #152a4d; }
    .body { padding: 20px 26px 8px; border-top: 1px solid #e3e7ef; }
    .col { width: 50%; vertical-align: top; }
    .col-left { padding-right: 10px; }
    .col-right { padding-left: 10px; }
    .head { color: #fff; font-weight: bold; font-size: 10pt; letter-spacing: .8px; padding: 8px 12px; border-radius: 4px; }
    .head-earn { background: #152a4d; }
    .head-ded { background: #2553c7; }
    .rows td { padding: 7px 4px; font-size: 10pt; border-bottom: 1px dashed #e3e7ef; }
    .rows td.amt { text-align: right; font-weight: bold; white-space: nowrap; }
    .rows tr.total td { border-top: 1.5px solid #152a4d; border-bottom: 0; font-weight: bold; padding-top: 9px; }
    .stats { margin-top: 18px; background: #f3f5f8; border-radius: 6px; }
    .stats td { text-align: center; padding: 11px 6px; }
    .exception { margin-top: 8px; font-size: 8pt; color: #5b4a8b; background: #f4f1fb; border-radius: 6px; padding: 7px 10px; }
    .stats .num { font-size: 13pt; font-weight: bold; color: #152a4d; margin-top: 2px; }
    .net { margin-top: 16px; background: #152a4d; border-radius: 6px; }
    .net td { padding: 18px 22px; color: #fff; }
    .net .lbl { font-size: 10pt; letter-spacing: 1px; color: #d6dcec; }
    .net .amt { text-align: right; font-size: 20pt; font-weight: bold; }
    .words { margin-top: 10px; background: #e8f0fe; border-radius: 6px; padding: 9px 14px; font-size: 9.5pt; }
    .words b { color: #2553c7; }
    .footer { margin-top: 22px; border-top: 1px solid #e3e7ef; padding: 12px 26px 14px; text-align: center; font-size: 8.5pt; color: #6b7385; }
    .draft { position: fixed; top: 42%; left: 0; width: 100%; text-align: center; font-size: 70pt; color: #d93025; opacity: .12; font-weight: bold; transform: rotate(-24deg); }
    .extra td { padding: 4px 4px; font-size: 8.5pt; color: #6b7385; }
</style>
</head>
<body>
<?php if ($draft): ?><div class="draft">DRAFT</div><?php endif; ?>
<div class="sheet">
    <table class="bar"><tr>
        <td style="background:#8fb0f5"></td><td style="background:#5b86e5"></td><td style="background:#3a5fb8"></td><td style="background:#152a4d"></td>
    </tr></table>

    <table class="header"><tr>
        <td style="width:62%">
            <table><tr>
                <?php if (!empty($company['logo'])): ?>
                    <td style="width:78px; padding:0 14px 0 0; vertical-align:middle"><img src="<?= $company['logo'] ?>" style="width:72px" alt=""></td>
                <?php endif; ?>
                <td style="padding:0; vertical-align:middle">
                    <div class="brand-name"><?= e($company['name']) ?></div>
                    <?php if (!empty($company['address'])): ?><div class="muted" style="margin-top:3px; font-size:9.5pt"><?= e($company['address']) ?></div><?php endif; ?>
                </td>
            </tr></table>
        </td>
        <td style="text-align:right">
            <div class="title">PAY SLIP</div>
            <div class="period"><?= e($periodLabel) ?></div>
            <div class="muted small" style="margin-top:3px">Generated <?= e($generatedAt) ?></div>
        </td>
    </tr></table>

    <table class="info"><tr>
        <td style="width:24%"><div class="label">Employee Name</div><div class="value"><?= e($item['employee_name']) ?></div></td>
        <td style="width:32%"><div class="label">Employee ID</div><div class="value"><?= e($item['employee_code']) ?></div>
            <?php if (!empty($item['employee_email'])): ?><div class="muted small" style="margin-top:2px"><?= e($item['employee_email']) ?></div><?php endif; ?></td>
        <td style="width:22%"><div class="label">Designation</div><div class="value"><?= e($item['designation'] ?: '—') ?></div></td>
        <td style="width:22%"><div class="label">Department</div><div class="value"><?= e($item['department_name'] ?: '—') ?></div></td>
    </tr></table>
    <table class="info"><tr>
        <td style="width:33%"><div class="label">Bank</div><div class="value"><?= e($item['bank_name'] ?: '—') ?></div></td>
        <td style="width:34%"><div class="label">Account / IBAN</div><div class="value" style="font-family: DejaVu Sans, Helvetica"><?= e($maskedAccount) ?></div></td>
        <td style="width:33%"><div class="label">Payment Mode</div><div class="value"><?= e($paymentModes[$item['payment_method']] ?? human_label((string) $item['payment_method'])) ?></div></td>
    </tr></table>

    <div class="body">
        <table><tr>
            <td class="col col-left">
                <div class="head head-earn">EARNINGS</div>
                <table class="rows">
                    <?php foreach ($earnings as $line): ?>
                        <tr><td><?= e($line['label']) ?></td><td class="amt"><?= $fmt($line['amount']) ?></td></tr>
                    <?php endforeach; ?>
                    <tr class="total"><td>Gross Earnings</td><td class="amt"><?= $fmt($gross) ?></td></tr>
                </table>
            </td>
            <td class="col col-right">
                <div class="head head-ded">DEDUCTIONS</div>
                <table class="rows">
                    <?php foreach ($deductions as $line): ?>
                        <tr><td><?= e($line['label']) ?></td><td class="amt"><?= $fmt($line['amount']) ?></td></tr>
                    <?php endforeach; ?>
                    <tr class="total"><td>Total Deductions</td><td class="amt"><?= $fmt($item['total_deductions']) ?></td></tr>
                </table>
            </td>
        </tr></table>

        <?php $exception = (float) ($item['exception_leave_days'] ?? 0);
        // Absence and Unpaid Leave are shown together (both are full unpaid days off).
        $absenceUnpaid = (float) ($item['absent_days'] ?? 0) + (float) ($item['unpaid_leave_days'] ?? 0); ?>
        <table class="stats"><tr>
            <td><div class="label">Working Days</div><div class="num"><?= e(days($item['working_days'])) ?></div></td>
            <td><div class="label">Paid Leaves</div><div class="num"><?= e(days($item['paid_leave_days'])) ?></div></td>
            <?php if ($exception > 0): ?><td><div class="label">Exception Leave</div><div class="num"><?= e(days($item['exception_leave_days'])) ?></div></td><?php endif; ?>
            <td><div class="label">Absence &amp; Unpaid Leave</div><div class="num"><?= e(days($absenceUnpaid)) ?></div></td>
            <td><div class="label">Days Paid</div><div class="num"><?= e(days($item['days_paid'])) ?></div></td>
        </tr></table>
        <?php if ($exception > 0): ?>
            <div class="exception"><b>Exception leave</b> (paid, not taken from the monthly leave balance):
                <?= e(implode(' · ', array_map(fn ($d) => date('d M', strtotime((string) $d['date'])) . ((float) $d['days'] < 1 ? ' (half day)' : '') . ($d['reason'] !== '' ? ' — ' . $d['reason'] : ''), $exceptionDays ?? []))) ?></div>
        <?php endif; ?>

        <table class="net"><tr>
            <td class="lbl">NET PAY</td>
            <td class="amt"><?= $fmt($item['net_salary']) ?></td>
        </tr></table>

        <div class="words"><b>Amount in words:</b> <?= e($amountInWords) ?></div>
    </div>

    <div class="footer">This is a computer-generated payslip and does not require a physical signature.</div>
</div>
</body>
</html>
