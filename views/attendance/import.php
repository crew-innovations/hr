<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/attendance')) ?>">Attendance</a> / Import</div><h1>Import attendance</h1>
        <p>Upload a CSV<?= $zip ? ' or Excel (.xlsx)' : '' ?> file exported from a spreadsheet or attendance machine.</p></div>
    <div class="page-actions"><a class="btn" href="<?= e(url('/attendance/import/template')) ?>"><?= icon('download', 'icon icon-sm') ?> Download template</a></div>
</div>

<?php if ($result && $result['errors']): ?>
    <div class="alert alert-warning"><?= icon('alert') ?><div><strong><?= count($result['errors']) ?> row(s) need attention</strong>
        <ul><?php foreach (array_slice($result['errors'], 0, 30) as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div></div>
<?php endif; ?>

<div class="grid grid-main">
    <form class="card" method="post" action="<?= e(url('/attendance/import')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="card-head"><h2>Upload file</h2></div>
        <div class="card-body">
            <div class="field"><label for="file">File (.csv<?= $zip ? ', .xlsx' : '' ?>, max 5 MB)</label><input type="file" id="file" name="file" accept=".csv<?= $zip ? ',.xlsx' : '' ?>" required class="<?= has_error('file') ?>"><?= error_for('file') ?></div>
            <div class="field"><label for="month">Month <span class="label-hint">(only for monthly sheets with day columns 1–31)</span></label><input type="month" id="month" name="month" value="<?= e(date('Y-m')) ?>"></div>
            <label class="check"><input type="checkbox" name="keep_manual" value="1"> Do not overwrite days already entered manually</label>
            <p class="help mt-2">Finalized payroll months are protected — rows for those dates are rejected and listed as errors. Leave balances are recalculated automatically after import.</p>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('upload', 'icon icon-sm') ?> Import</button></div>
    </form>
    <div class="card">
        <div class="card-head"><h2>File format</h2></div>
        <div class="card-body small text-2">
            <p><b>Row per day</b> (recommended):</p>
            <pre style="background:var(--surface-2);padding:10px;border-radius:8px;overflow:auto">employee_id,date,status,leave_type,check_in,check_out,remarks
CI-0001,2026-09-01,P,,09:02,18:05,
CI-0001,2026-09-02,HDL,SL,09:00,13:00,Doctor
CI-0002,2026-09-02,HDA,,13:30,18:00,Late</pre>
            <p><b>Status codes:</b> P Present · A Absent · L Leave · UL Unpaid Leave · <b>HDA</b> Half Day Absent (0.5 deducted) · <b>HDL</b> Half Day Leave (0.5 from balance) · H Holiday · WO Weekly Off</p>
            <p><b>Leave type:</b> CL, SL, OPL or UL (code or name).</p>
            <p><b>Monthly sheet:</b> columns <code>employee_id, 1, 2, … 31</code> with status codes, plus the month selected here.</p>
            <p>Dates: YYYY-MM-DD, DD/MM/YYYY or Excel dates. Use <code>biometric_id</code> instead of <code>employee_id</code> to match by device ID.</p>
        </div>
    </div>
</div>

<div class="card mt-3">
    <div class="card-head"><h2>Recent imports</h2></div>
    <?php if (!$imports): ?><div class="card-body muted">No imports yet.</div><?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>File</th><th>Source</th><th class="num">Rows</th><th class="num">Imported</th><th class="num">Skipped</th><th>By</th><th>Date</th></tr></thead>
        <tbody><?php foreach ($imports as $i): ?><tr><td><?= e($i['original_name']) ?></td><td><?= e(strtoupper($i['provider'])) ?></td><td class="num"><?= (int) $i['total_rows'] ?></td><td class="num"><?= (int) $i['imported_rows'] ?></td><td class="num"><?= (int) $i['skipped_rows'] ?></td><td><?= e($i['user_name'] ?? 'System') ?></td><td><?= format_datetime($i['created_at']) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
