<div class="page-head"><div><h1>My payslips</h1><p>Only your own payslips are visible here.</p></div></div>
<div class="card">
    <?php if (!$items): ?><?= \App\Core\View::partial('partials/empty', ['icon' => 'file', 'title' => 'No payslips yet', 'text' => 'Payslips appear after the monthly payroll is finalized.']) ?><?php else: ?>
    <table class="table"><thead><tr><th>Month</th><th class="num">Gross</th><th class="num">Deductions</th><th class="num">Net pay</th><th class="num">Days paid</th><th></th></tr></thead><tbody>
        <?php foreach ($items as $i): ?><tr><td class="strong"><?= e(period_label($i['period'])) ?></td><td class="num"><?= e(money($i['gross_earnings'])) ?></td><td class="num"><?= e(money($i['total_deductions'])) ?></td><td class="num strong"><?= e(money($i['net_salary'])) ?></td><td class="num"><?= e(days($i['days_paid'])) ?></td>
            <td class="actions"><a class="btn btn-xs" href="<?= e(url('/portal/payslips/' . $i['id'] . '/download')) ?>"><?= icon('download', 'icon icon-sm') ?> PDF</a></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
</div>
