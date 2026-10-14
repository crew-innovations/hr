<?php
/**
 * Employee profile PDF (Dompdf: table layout, DejaVu font for all characters).
 * @var array $e @var ?string $photo @var ?string $logo @var string $company @var ?array $salary
 * @var array $leave @var App\Support\Period $period @var array<string,int> $attendance
 * @var list<array> $documents @var array<string,string> $docTypes @var string $generatedBy
 */
$v = static fn ($x) => ($x === null || $x === '') ? '—' : e((string) $x);
$date = static fn ($d) => $d ? e(format_date($d)) : '—';
$mask = static fn (?string $n) => $n ? str_repeat('•', max(0, strlen($n) - 4)) . substr($n, -4) : '—';
$types = ['full_time' => 'Full time', 'part_time' => 'Part time', 'contract' => 'Contract', 'intern' => 'Paid intern', 'intern_unpaid' => 'Unpaid intern', 'probation' => 'Probation'];
$statusColors = ['active' => '#12805c', 'inactive' => '#6b7385', 'resigned' => '#b7791f', 'terminated' => '#c0362c'];
$years = $e['joining_date'] ? (new DateTimeImmutable($e['joining_date']))->diff(new DateTimeImmutable('today')) : null;
$att = [
    'Present' => (int) ($attendance['present'] ?? 0),
    'Leave' => (int) ($attendance['leave'] ?? 0) + (int) ($attendance['half_day_leave'] ?? 0),
    'Half day absent' => (int) ($attendance['half_day_absent'] ?? 0),
    'Absent' => (int) ($attendance['absent'] ?? 0),
];
$row = static fn (string $label, string $value) => '<tr><td class="k">' . e($label) . '</td><td class="val">' . $value . '</td></tr>';
?><!doctype html>
<html><head><meta charset="utf-8"><title><?= e('Employee profile — ' . $e['full_name']) ?></title>
<style>
    @page { margin: 0; }
    body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #152a4d; font-size: 8.8pt; }
    table { border-collapse: collapse; width: 100%; }
    .hero { background: #152a4d; color: #fff; }
    .hero td { padding: 22px 28px; vertical-align: middle; }
    .photo { width: 92px; height: 92px; border-radius: 46px; border: 3px solid #fff; }
    .initials { width: 92px; height: 92px; border-radius: 46px; background: #2553c7; color: #fff; font-size: 30pt; font-weight: bold; text-align: center; line-height: 92px; }
    .name { font-size: 19pt; font-weight: bold; color: #fff; }
    .role { font-size: 10.5pt; color: #c3cde3; margin-top: 3px; }
    .pill { display: inline-block; padding: 2px 9px; border-radius: 9px; font-size: 7.5pt; font-weight: bold; color: #fff; margin-top: 8px; }
    .logo-box { background: #fff; border-radius: 8px; padding: 6px 8px; text-align: center; }
    .logo-box img { height: 46px; }
    .strip td { background: #eef2f8; padding: 10px 28px; border-bottom: 1px solid #d9dfeb; }
    .strip .label { font-size: 6.8pt; color: #6b7385; text-transform: uppercase; letter-spacing: .6px; }
    .strip .value { font-size: 10pt; font-weight: bold; color: #152a4d; }
    .content { padding: 14px 28px 6px; }
    .cols td.col { width: 50%; vertical-align: top; }
    .cols td.col.left { padding-right: 10px; }
    .cols td.col.right { padding-left: 10px; }
    .box { border: 1px solid #d9dfeb; border-radius: 6px; margin-bottom: 12px; }
    .box h2 { margin: 0; padding: 7px 11px; font-size: 9.5pt; color: #2553c7; background: #f6f8fc; border-bottom: 1px solid #d9dfeb; text-transform: uppercase; letter-spacing: .5px; }
    .kv td { padding: 5px 11px; border-bottom: 1px solid #eef1f6; vertical-align: top; }
    .kv tr:last-child td { border-bottom: 0; }
    .kv td.k { color: #6b7385; width: 42%; }
    .kv td.val { font-weight: bold; }
    .nums td { text-align: center; padding: 8px 4px; border-right: 1px solid #eef1f6; }
    .nums td:last-child { border-right: 0; }
    .nums b { display: block; font-size: 14pt; color: #2553c7; }
    .nums span { font-size: 7pt; color: #6b7385; }
    .list td { padding: 5px 11px; border-bottom: 1px solid #eef1f6; }
    .list tr:last-child td { border-bottom: 0; }
    .muted { color: #6b7385; }
    .foot { padding: 8px 28px 16px; font-size: 7pt; color: #8a93a6; border-top: 1px solid #d9dfeb; margin: 0 28px; }
</style></head>
<body>
<table class="hero"><tr>
    <td style="width:110px"><?php if ($photo): ?><img class="photo" src="<?= $photo ?>" alt=""><?php else: ?><div class="initials"><?= e(initials($e['full_name'])) ?></div><?php endif; ?></td>
    <td>
        <div class="name"><?= e($e['full_name']) ?></div>
        <div class="role"><?= $v($e['designation']) ?><?= $e['department'] ? ' · ' . e($e['department']) : '' ?></div>
        <span class="pill" style="background:<?= $statusColors[$e['status']] ?? '#6b7385' ?>"><?= e(ucfirst((string) $e['status'])) ?></span>
    </td>
    <td style="width:150px;text-align:right"><?php if ($logo): ?><div class="logo-box"><img src="<?= $logo ?>" alt=""></div><?php else: ?><b><?= e($company) ?></b><?php endif; ?></td>
</tr></table>

<table class="strip"><tr>
    <td><div class="label">Employee ID</div><div class="value"><?= e($e['employee_code']) ?></div></td>
    <td><div class="label">Joined</div><div class="value"><?= $date($e['joining_date']) ?></div></td>
    <td><div class="label">With us</div><div class="value"><?= !$years ? '—' : ($years->y === 0 && $years->m === 0 ? 'Under a month' : ($years->y ? $years->y . ' yr ' : '') . ($years->m ? $years->m . ' mo' : '')) ?></div></td>
    <td><div class="label">Employment</div><div class="value"><?= e($types[$e['employment_type']] ?? ucfirst((string) $e['employment_type'])) ?></div></td>
    <td><div class="label">Attendance</div><div class="value"><?= $e['attendance_provider'] === 'web' ? 'App sign-in' : e(ucfirst((string) $e['attendance_provider'])) ?></div></td>
</tr></table>

<div class="content">
<table class="cols"><tr>
    <td class="col left">
        <div class="box"><h2>Personal</h2><table class="kv">
            <?= $row('Father\'s name', $v($e['father_name'])) ?>
            <?= $row('Date of birth', $date($e['date_of_birth'])) ?>
            <?= $row('Gender', $v($e['gender'] ? ucfirst($e['gender']) : null)) ?>
            <?= $row('CNIC', $v($e['cnic'])) ?>
            <?= $row('Education', $v($e['education'] ?? null)) ?>
        </table></div>
        <div class="box"><h2>Contact</h2><table class="kv">
            <?= $row('Phone', $v($e['phone'])) ?>
            <?= $row('Email', $v($e['email'])) ?>
            <?= $row('Address', $v($e['address'])) ?>
        </table></div>
        <div class="box"><h2>Emergency contact</h2><table class="kv">
            <?= $row('Name', $v($e['emergency_contact_name'])) ?>
            <?= $row('Relation', $v($e['emergency_contact_relation'])) ?>
            <?= $row('Phone', $v($e['emergency_contact_phone'])) ?>
        </table></div>
    </td>
    <td class="col right">
        <?php if ($salary): ?>
        <div class="box"><h2>Salary (monthly)</h2><table class="kv">
            <?= $row('Basic salary', e(money($salary['basic_salary']))) ?>
            <?php foreach ($salary['allowance_lines'] as $l): ?>
                <?= $row($l['type_name'], (int) $l['requires_receipt'] ? ((float) $l['amount'] > 0 ? 'up to ' . e(money($l['amount'])) . ' <span class="muted">(receipts)</span>' : 'receipts') : e(money($l['amount']))) ?>
            <?php endforeach; ?>
            <?php foreach (['bonus' => 'Bonus', 'commission' => 'Commission', 'other_earnings' => 'Other earnings'] as $k => $l): if ((float) $salary[$k] > 0): ?><?= $row($l, e(money($salary[$k]))) ?><?php endif; endforeach; ?>
            <?= $row('Fixed monthly total', '<span style="color:#2553c7">' . e(money($salary['monthly_total'])) . '</span>') ?>
            <?= $row('Since', $date($salary['effective_from'])) ?>
        </table></div>
        <?php endif; ?>
        <div class="box"><h2>Bank</h2><table class="kv">
            <?= $row('Paid by', $v(['bank_transfer' => 'Bank transfer', 'cash' => 'Cash', 'other' => 'Other'][$e['payment_method']] ?? null)) ?>
            <?= $row('Bank', $v($e['bank_name'])) ?>
            <?= $row('Account title', $v($e['account_title'])) ?>
            <?= $row('Account no.', e($mask($e['account_number']))) ?>
            <?= $row('IBAN', e($mask($e['iban']))) ?>
        </table></div>
        <div class="box"><h2><?= e($period->label()) ?> so far</h2>
            <table class="nums"><tr><?php foreach ($att as $label => $n): ?><td><b><?= $n ?></b><span><?= e($label) ?></span></td><?php endforeach; ?></tr></table>
            <table class="kv" style="border-top:1px solid #eef1f6">
                <?= $row('Paid leave', e(days($leave['remaining'])) . ' of ' . e(days($leave['available'])) . ' left') ?>
            </table>
        </div>
    </td>
</tr></table>

<div class="box"><h2>Documents</h2>
    <?php if (!$documents): ?><div style="padding:8px 11px" class="muted">No documents.</div><?php else: ?>
    <table class="list"><?php foreach ($documents as $d): ?>
        <tr><td style="width:36%"><b><?= e($docTypes[$d['doc_type']] ?? $d['doc_type']) ?></b></td><td><?= e($d['title'] ?: $d['original_name']) ?></td><td class="muted" style="text-align:right;width:28%"><?= e(format_date($d['created_at'])) ?></td></tr>
    <?php endforeach; ?></table>
    <?php endif; ?>
</div>
</div>
<?php if (!empty($otherDocs)): ?>
<div class="box" style="margin-top:10px"><h2>Other attached files</h2>
    <div style="padding:8px 11px" class="muted small">These are not images, so they are not shown here — open them in the system: <?= e(implode(', ', $otherDocs)) ?>.</div>
</div>
<?php endif; ?>
<div class="foot">Confidential — <?= e($company) ?> HR. Generated <?= e(date('d M Y, h:i A')) ?><?= $generatedBy ? ' by ' . e($generatedBy) : '' ?>. Account numbers are masked.</div>

<?php foreach ($docImages ?? [] as $img): ?>
<div style="page-break-before: always; padding-top:6px">
    <div style="font-size:13pt; font-weight:bold; color:#152a4d; margin-bottom:8px"><?= e($img['title']) ?></div>
    <img src="<?= $img['src'] ?>" style="max-width:100%; max-height:960px">
</div>
<?php endforeach; ?>
</body></html>
