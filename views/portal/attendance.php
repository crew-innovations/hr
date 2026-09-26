<div class="page-head"><div><h1>My attendance</h1><p>Paid leave used <?= e(days($leave['used'])) ?> of <?= e(days($leave['available'])) ?> · Unpaid <?= e(days($leave['unpaid'])) ?></p></div>
    <div class="page-actions"><?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/portal/attendance', 'query' => []]) ?></div></div>
<div class="card"><?= \App\Core\View::partial('partials/employee-month', ['period' => $period, 'records' => $records, 'employee' => $employee]) ?></div>
