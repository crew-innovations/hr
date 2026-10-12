<?php $requestedType = isset($_GET['doc'], $docTypes[$_GET['doc']]) ? (string) $_GET['doc'] : (!empty($docRequests) ? $docRequests[0]['doc_type'] : null); ?>
<?php if (!empty($docRequests)): ?>
<div class="card doc-requests" id="doc-requests">
    <div class="card-body">
        <?php $docDays = max(1, (int) setting('document_request_days', 7)); ?>
        <div class="strong mb-1"><?= icon('alert', 'icon icon-sm') ?> HR asks you for <?= count($docRequests) === 1 ? 'a document' : count($docRequests) . ' documents' ?></div>
        <?php foreach ($docRequests as $q): $due = strtotime((string) ($q['created_at'] ?? 'now')) + $docDays * 86400; $over = $due < strtotime('today'); ?>
            <div class="doc-request"><b><?= e($docTypes[$q['doc_type']] ?? $q['doc_type']) ?></b><?= $q['replace_document_id'] ? ' — please upload it again' : '' ?>
                <div class="small" style="color:var(--<?= $over ? 'red' : 'amber' ?>)"><?= $over ? 'Overdue — was due ' . e(date('D, d M', $due)) : 'Please upload by ' . e(date('D, d M', $due)) ?></div>
                <?php if ($q['note']): ?><div class="small">"<?= e($q['note']) ?>"</div><?php endif; ?>
                <a class="btn btn-sm btn-primary mt-1" href="<?= e(url('/portal/profile', ['doc' => $q['doc_type']])) ?>#add-document"><?= icon('upload', 'icon icon-sm') ?> Upload now</a></div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
<?php
/**
 * Employee profile. While onboarding is open this is a 4-step wizard that must be done in order:
 * 1 profile picture → 2 live selfie → 3 documents → 4 details & submit.
 * @var array $employee @var bool $editable @var string $stage @var array $progress @var array $documents @var array $docTypes
 */
$e = $employee;
$v = fn (string $k) => old($k, $e[$k] ?? '');
$status = $e['profile_status'];
$field = function (string $name, string $label, string $type = 'text', bool $required = true) use ($v, $editable): string {
    return '<div class="field"><label for="' . $name . '">' . e($label) . ($required ? ' *' : '') . '</label><input type="' . $type . '" id="' . $name . '" name="' . $name . '" value="' . e($v($name)) . '"'
        . ($editable ? '' : ' disabled') . ' class="' . has_error($name) . '">' . error_for($name) . '</div>';
};
$p = $progress;
$current = !$p['photo'] ? 1 : (!$p['selfie'] ? 2 : (!$p['documents'] ? 3 : 4));
$stepState = fn (int $n, bool $done) => $done ? 'done' : ($n === $current ? 'current' : ($n > $current ? 'locked' : ''));
$stepHead = function (int $n, string $title, bool $done, string $sub = '') use ($stepState): string {
    $state = $stepState($n, $done);
    return '<div class="wz-head"><span class="wz-n">' . ($done ? '✓' : $n) . '</span><span class="wz-t"><b>' . e($title) . '</b>'
        . ($sub !== '' ? '<small>' . e($sub) . '</small>' : '') . '</span>'
        . ($state === 'locked' ? '<span class="wz-lock">' . icon('lock', 'icon icon-sm') . '</span>' : '') . '</div>';
};
$detailsFields = function () use ($e, $v, $field, $editable): void { ?>
        <div class="form-grid">
            <div class="field"><label>Full name</label><input value="<?= e($e['full_name']) ?>" disabled></div>
            <div class="field"><label>Email</label><input value="<?= e($e['email'] ?? '') ?>" disabled></div>
            <?= $field('father_name', "Father's name", 'text', false) ?>
            <?= $field('date_of_birth', 'Date of birth', 'date') ?>
            <?= $field('cnic', 'CNIC number') ?>
            <div class="field"><label for="gender">Gender *</label><select id="gender" name="gender" <?= $editable ? '' : 'disabled' ?>><option value="">— Select —</option><?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other'] as $gk => $gl): ?><option value="<?= $gk ?>"<?= selected($gk, $v('gender')) ?>><?= $gl ?></option><?php endforeach; ?></select><?= error_for('gender') ?></div>
            <?= $field('phone', 'Mobile number', 'tel') ?>
            <?= $field('education', 'Highest education (e.g. BS Computer Science, UAF 2022)') ?>
            <div class="field span-2"><label for="address">Home address *</label><textarea id="address" name="address" rows="2" <?= $editable ? '' : 'disabled' ?> class="<?= has_error('address') ?>"><?= e($v('address')) ?></textarea><?= error_for('address') ?></div>
        </div>
        <h3 class="wz-sub">Emergency contact</h3>
        <div class="form-grid">
            <?= $field('emergency_contact_name', 'Name') ?>
            <?= $field('emergency_contact_relation', 'Relation') ?>
            <?= $field('emergency_contact_phone', 'Phone', 'tel') ?>
        </div>
        <h3 class="wz-sub">Bank account (for salary)</h3>
        <div class="form-grid">
            <?= $field('bank_name', 'Bank name', 'text', false) ?>
            <?= $field('account_title', 'Account title', 'text', false) ?>
            <?= $field('account_number', 'Account number', 'text', false) ?>
            <?= $field('iban', 'IBAN', 'text', false) ?>
        </div>
<?php };
?>
<div class="card" style="padding:18px;display:flex;gap:16px;align-items:center">
    <?php if ($e['photo_path']): ?><img class="selfie-preview" src="<?= e(url('/portal/photo')) ?>" alt="" style="width:72px;height:72px"><?php else: ?><span class="avatar avatar-lg"><?= e(initials($e['full_name'])) ?></span><?php endif; ?>
    <div style="flex:1;min-width:0">
        <div class="strong" style="font-size:18px"><?= e($e['full_name']) ?></div>
        <div class="muted small"><?= e($e['email'] ?? '') ?> · <?= e($e['employee_code']) ?></div>
        <div class="mt-1"><?= match ($stage) {
            'active' => '<span class="badge badge-green">Profile approved</span>',
            'setup' => '<span class="badge badge-blue">Approved — HR is finishing your setup</span>',
            'review' => '<span class="badge badge-blue">Waiting for HR approval</span>',
            default => $status === 'changes_requested' ? '<span class="badge badge-amber">Changes requested</span>' : '<span class="badge badge-amber">Step ' . $current . ' of 4</span>',
        } ?></div>
    </div>
</div>

<?php if ($stage === 'review'): ?>
    <div class="alert alert-info mt-2"><?= icon('clock') ?><div><strong>Thank you! Your profile was sent to HR.</strong> You will be notified when it is approved. The rest of the app (attendance, leave, payslips) unlocks after approval.</div></div>
<?php elseif ($stage === 'setup'): ?>
    <div class="alert alert-info mt-2"><?= icon('check-circle') ?><div><strong>Your profile is approved.</strong> HR is adding your joining date and other employment details. The rest of the app unlocks as soon as that is done.</div></div>
<?php endif; ?>
<?php if ($status === 'changes_requested' && $e['profile_review_note']): ?>
    <div class="alert alert-warning mt-2"><?= icon('alert') ?><div><strong>HR asked for changes:</strong> <?= e($e['profile_review_note']) ?></div></div>
<?php endif; ?>

<?php if ($editable): ?>
<p class="small muted" style="margin:14px 4px 0">Complete the steps in order. Each step is saved as soon as you finish it. <b>The rest of the app stays locked until HR approves your profile.</b></p>

<!-- Step 1: profile picture -->
<div class="card wz <?= $stepState(1, $p['photo']) ?>" id="step-1">
    <?= $stepHead(1, 'Profile picture', $p['photo'], 'A clear, recent photo of you') ?>
    <form class="wz-body" method="post" action="<?= e(url('/portal/profile/photo')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <?php if ($p['photo']): ?><img class="selfie-preview" src="<?= e(url('/portal/photo')) ?>" alt="Your profile picture" style="width:96px;height:96px;margin-bottom:10px"><?php endif; ?>
        <div class="field"><input type="file" name="photo" accept="image/jpeg,image/png,image/webp" data-resize="1024" required class="<?= has_error('photo') ?>"><?= error_for('photo') ?>
            <div class="help">From your gallery or camera. Large photos are made smaller automatically.</div></div>
        <button class="btn <?= $p['photo'] ? '' : 'btn-primary' ?> btn-block" type="submit"><?= icon('upload', 'icon icon-sm') ?> <?= $p['photo'] ? 'Change picture' : 'Upload picture' ?></button>
    </form>
</div>

<!-- Step 2: live selfie -->
<div class="card wz <?= $stepState(2, $p['selfie']) ?>" id="step-2">
    <?= $stepHead(2, 'Live selfie', $p['selfie'], 'Used to recognise you when you sign in for attendance') ?>
    <?php if ($p['photo']): ?>
    <form class="wz-body" method="post" action="<?= e(url('/portal/profile/selfie')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="selfie" value=""><input type="hidden" name="face_descriptor" value="">
        <?php if ($p['selfie']): ?><img class="selfie-preview" src="<?= e(url('/portal/profile/selfie')) ?>" alt="Your selfie" style="width:96px;height:96px;margin-bottom:10px"><?php endif; ?>
        <?= error_for('selfie') ?>
        <button class="btn <?= $p['selfie'] ? '' : 'btn-primary' ?> btn-block" type="button" data-enroll-selfie="" data-autosubmit="1"><?= icon('camera', 'icon icon-sm') ?> <?= $p['selfie'] ? 'Retake selfie' : 'Take live selfie' ?></button>
        <div class="help">Good light, look at the camera, no mask or sunglasses. You will be asked to turn your head slightly.</div>
    </form>
    <?php endif; ?>
</div>

<!-- Step 3: documents -->
<div class="card wz <?= $stepState(3, $p['documents']) ?>" id="step-3">
    <?= $stepHead(3, 'Documents', $p['documents'], 'CNIC and at least one transcript or degree') ?>
    <?php if ($p['photo'] && $p['selfie']): ?>
    <div class="wz-body">
        <div class="wz-req"><span class="<?= $p['cnic'] ? 'ok' : '' ?>"><?= icon($p['cnic'] ? 'check-circle' : 'file', 'icon icon-sm') ?> CNIC</span>
            <span class="<?= $p['education'] ? 'ok' : '' ?>"><?= icon($p['education'] ? 'check-circle' : 'file', 'icon icon-sm') ?> Transcript / degree</span></div>
        <?php foreach ($documents as $d): ?>
            <div class="list-item" style="padding-left:0;padding-right:0">
                <span class="stat-icon tone-blue"><?= icon('file') ?></span>
                <span class="li-main"><a class="li-title" href="<?= e(url('/portal/documents/' . $d['id'])) ?>" target="_blank" rel="noopener"><?= e($docTypes[$d['doc_type']] ?? $d['doc_type']) ?></a>
                    <span class="li-sub" style="display:block"><?= e($d['title'] ?: $d['original_name']) ?> · <?= e(number_format(max(1, $d['file_size'] / 1024))) ?> KB</span></span>
                <form method="post" action="<?= e(url('/portal/documents/' . $d['id'] . '/delete')) ?>" data-confirm="Remove this document?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Remove</button></form>
            </div>
        <?php endforeach; ?>
        <form method="post" action="<?= e(url('/portal/documents')) ?>" enctype="multipart/form-data" style="margin-top:8px">
            <?= csrf_field() ?>
            <?= \App\Core\View::partial('partials/document_fields', ['docTypes' => $docTypes, 'default' => $requestedType ?? (!$p['cnic'] ? 'cnic' : ($p['education'] ? 'other' : 'transcript')), 'idp' => 'wz']) ?>
            <button class="btn <?= $p['documents'] ? '' : 'btn-primary' ?> btn-block" type="submit"><?= icon('upload', 'icon icon-sm') ?> Upload document</button>
        </form>
        <?= error_for('documents') ?>
    </div>
    <?php endif; ?>
</div>

<!-- Step 4: details & submit -->
<div class="card wz <?= $stepState(4, false) ?>" id="step-4">
    <?= $stepHead(4, 'Your details & submit', false, 'Personal details, emergency contact, bank account') ?>
    <?php if ($p['photo'] && $p['selfie'] && $p['documents']): ?>
    <form class="wz-body" method="post" action="<?= e(url('/portal/profile')) ?>" novalidate>
        <?= csrf_field() ?>
        <?php $detailsFields(); ?>
        <button class="btn btn-primary btn-block mt-3" type="submit" style="height:52px"><?= icon('send', 'icon icon-sm') ?> Submit profile to HR</button>
    </form>
    <?php endif; ?>
</div>
<?php else: ?>
<h2 class="section">Personal details</h2>
<div class="card card-body"><?php $detailsFields(); ?></div>
<?php endif; ?>

<?php if (!$editable): ?>
<h2 class="section">Documents</h2>
<div class="card">
    <?php foreach ($documents as $d): ?>
        <a class="list-item" href="<?= e(url('/portal/documents/' . $d['id'])) ?>" target="_blank" rel="noopener"><span class="stat-icon tone-blue"><?= icon('file') ?></span>
            <span class="li-main"><span class="li-title"><?= e($docTypes[$d['doc_type']] ?? $d['doc_type']) ?></span><span class="li-sub"><?= e($d['title'] ?: $d['original_name']) ?></span></span></a>
    <?php endforeach; ?>
    <?php if (!$documents): ?><div class="card-body muted">No documents.</div><?php endif; ?>
    <form class="card-body" style="border-top:1px solid var(--border)" method="post" action="<?= e(url('/portal/documents')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <h3 class="mb-2" id="add-document">Add a document</h3>
        <?= \App\Core\View::partial('partials/document_fields', ['docTypes' => $docTypes, 'default' => $requestedType ?? 'other', 'idp' => 'add']) ?>
        <button class="btn btn-block" type="submit"><?= icon('upload', 'icon icon-sm') ?> Upload</button>
    </form>
</div>
<?php if ($stage === 'active'): ?>
<h2 class="section">Set by HR</h2>
<div class="card card-body">
    <dl class="dl" style="grid-template-columns:140px 1fr"><dt>Joining date</dt><dd><?= format_date($e['joining_date']) ?></dd><dt>Department</dt><dd><?= e($e['department'] ?? '—') ?></dd><dt>Designation</dt><dd><?= e($e['designation'] ?: '—') ?></dd><dt>Employment</dt><dd><?= e(human_label($e['employment_type'])) ?></dd></dl>
    <p class="help">To change your details, contact HR.</p>
</div>
<?php endif; ?>
<?php endif; ?>
