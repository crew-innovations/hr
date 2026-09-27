<?php
$e = $employee;
$v = fn (string $k) => old($k, $e[$k] ?? '');
$status = $e['profile_status'];
$docTypesUploaded = array_unique(array_column($documents, 'doc_type'));
$hasCnic = in_array('cnic', $docTypesUploaded, true);
$hasEdu = (bool) array_intersect(['transcript', 'degree'], $docTypesUploaded);
$hasSelfie = !empty($e['face_descriptor']) || !empty($e['pending_face_descriptor']);
$field = function (string $name, string $label, string $type = 'text', bool $required = true) use ($v, $editable): string {
    return '<div class="field"><label for="' . $name . '">' . e($label) . ($required ? ' *' : '') . '</label><input type="' . $type . '" id="' . $name . '" name="' . $name . '" value="' . e($v($name)) . '"'
        . ($editable ? '' : ' disabled') . ' class="' . has_error($name) . '">' . error_for($name) . '</div>';
};
?>
<div class="card" style="padding:18px;display:flex;gap:16px;align-items:center">
    <?php if ($e['photo_path']): ?><img class="selfie-preview" src="<?= e(url('/portal/photo')) ?>" alt="" style="width:72px;height:72px"><?php else: ?><span class="avatar avatar-lg"><?= e(initials($e['full_name'])) ?></span><?php endif; ?>
    <div style="flex:1;min-width:0">
        <div class="strong" style="font-size:18px"><?= e($e['full_name']) ?></div>
        <div class="muted small"><?= e($e['designation'] ?: '—') ?> · <?= e($e['department'] ?? '—') ?> · <?= e($e['employee_code']) ?></div>
        <div class="mt-1"><?= match ($status) {
            'approved' => '<span class="badge badge-green">Profile approved</span>',
            'submitted' => '<span class="badge badge-blue">Under HR review</span>',
            'changes_requested' => '<span class="badge badge-amber">Changes requested</span>',
            default => '<span class="badge badge-amber">Incomplete</span>',
        } ?></div>
    </div>
</div>

<?php if ($status === 'changes_requested' && $e['profile_review_note']): ?>
    <div class="alert alert-warning mt-2"><?= icon('alert') ?><div><strong>HR note:</strong> <?= e($e['profile_review_note']) ?></div></div>
<?php endif; ?>

<?php if ($editable): ?>
<h2 class="section">Complete your profile</h2>
<div class="card card-body">
    <ol class="steps-v">
        <li class="<?= $hasCnic && $hasEdu ? 'done' : '' ?>"><span class="n"><?= $hasCnic && $hasEdu ? '✓' : '1' ?></span><span>Upload your <b>CNIC</b> and <b>transcripts / degree</b></span></li>
        <li class="<?= $e['photo_path'] ? 'done' : '' ?>"><span class="n"><?= $e['photo_path'] ? '✓' : '2' ?></span><span>Add a <b>profile picture</b></span></li>
        <li class="<?= $hasSelfie ? 'done' : '' ?>"><span class="n"><?= $hasSelfie ? '✓' : '3' ?></span><span>Take a <b>live selfie</b> (used to verify you at sign-in)</span></li>
        <li><span class="n">4</span><span>Fill in your details and <b>submit for review</b></span></li>
    </ol>
</div>
<?php endif; ?>

<h2 class="section" id="documents">Documents</h2>
<div class="card">
    <?php foreach ($documents as $d): ?>
        <div class="list-item">
            <span class="stat-icon tone-blue"><?= icon('file') ?></span>
            <span class="li-main"><a class="li-title" href="<?= e(url('/portal/documents/' . $d['id'])) ?>" target="_blank" rel="noopener"><?= e($docTypes[$d['doc_type']] ?? $d['doc_type']) ?></a>
                <span class="li-sub" style="display:block"><?= e($d['title'] ?: $d['original_name']) ?> · <?= e(number_format($d['file_size'] / 1024)) ?> KB</span></span>
            <?php if ($editable): ?><form method="post" action="<?= e(url('/portal/documents/' . $d['id'] . '/delete')) ?>" data-confirm="Remove this document?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Remove</button></form><?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if (!$documents): ?><div class="card-body muted">No documents uploaded yet.</div><?php endif; ?>
    <form class="card-body" style="border-top:1px solid var(--border)" method="post" action="<?= e(url('/portal/documents')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="form-grid">
            <div class="field"><label for="doc_type">Document type</label><select id="doc_type" name="doc_type"><?php foreach ($docTypes as $k => $l): ?><option value="<?= $k ?>"<?= selected($k, !$hasCnic ? 'cnic' : ($hasEdu ? 'other' : 'transcript')) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="title">Title <span class="label-hint">(optional)</span></label><input id="title" name="title" maxlength="150" placeholder="e.g. BS Computer Science"></div>
        </div>
        <div class="field"><label for="document">File <span class="label-hint">(PDF, JPG or PNG, max 10 MB — photos are resized automatically)</span></label><input type="file" id="document" name="document" accept="application/pdf,image/jpeg,image/png,image/webp" data-resize="2000" required class="<?= has_error('document') ?>"><?= error_for('document') ?></div>
        <button class="btn btn-block" type="submit"><?= icon('upload', 'icon icon-sm') ?> Upload document</button>
    </form>
</div>
<?= error_for('documents') ?>

<form method="post" action="<?= e(url('/portal/profile')) ?>" enctype="multipart/form-data" novalidate>
    <?= csrf_field() ?>
<?php $oldSelfie = (string) old('selfie', ''); $oldSelfie = str_starts_with($oldSelfie, 'data:image/') ? $oldSelfie : ''; ?>
    <input type="hidden" name="selfie" value="<?= e($oldSelfie) ?>">
    <input type="hidden" name="face_descriptor" value="<?= $oldSelfie ? e((string) old('face_descriptor', '')) : '' ?>">

    <h2 class="section">Photos</h2>
    <div class="card card-body">
        <div class="grid grid-2">
            <div>
                <label>Profile picture *</label>
                <?php if ($editable): ?><input type="file" name="photo" accept="image/jpeg,image/png,image/webp" data-resize="1280" class="<?= has_error('photo') ?>"><div class="help">A clear, recent photo from your gallery or camera. Large photos are resized automatically.</div><?= error_for('photo') ?>
                <?php else: ?><div class="muted"><?= $e['photo_path'] ? 'Uploaded' : 'Not uploaded' ?></div><?php endif; ?>
            </div>
            <div style="text-align:center">
                <label>Live selfie *</label>
                <img id="selfie-preview" class="selfie-preview" alt=""<?= $oldSelfie ? ' src="' . e($oldSelfie) . '"' : ' hidden' ?>>
                <?php if ($oldSelfie): ?><div class="small" style="color:var(--green);margin:6px 0"><?= icon('check-circle', 'icon icon-sm') ?> Selfie kept — fix the highlighted fields and submit again</div><?php endif; ?>
                <?php if ($hasSelfie): ?><div class="small" style="color:var(--green);margin:6px 0"><?= icon('check-circle', 'icon icon-sm') ?> Selfie <?= $e['face_descriptor'] ? 'enrolled' : 'taken (awaiting approval)' ?></div><?php endif; ?>
                <?php if ($editable): ?><button class="btn btn-sm mt-1" type="button" data-enroll-selfie="selfie-preview"><?= icon('eye', 'icon icon-sm') ?> <?= $hasSelfie ? 'Retake selfie' : 'Take live selfie' ?></button>
                    <div class="help">Uses your camera. Only you, good light, no mask or sunglasses.</div><?= error_for('selfie') ?><?php endif; ?>
            </div>
        </div>
    </div>

    <h2 class="section">Personal details</h2>
    <div class="card card-body">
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
    </div>

    <h2 class="section">Emergency contact</h2>
    <div class="card card-body"><div class="form-grid">
        <?= $field('emergency_contact_name', 'Name') ?>
        <?= $field('emergency_contact_relation', 'Relation') ?>
        <?= $field('emergency_contact_phone', 'Phone', 'tel') ?>
    </div></div>

    <h2 class="section">Bank account (for salary)</h2>
    <div class="card card-body"><div class="form-grid">
        <?= $field('bank_name', 'Bank name', 'text', false) ?>
        <?= $field('account_title', 'Account title', 'text', false) ?>
        <?= $field('account_number', 'Account number', 'text', false) ?>
        <?= $field('iban', 'IBAN', 'text', false) ?>
    </div></div>

    <h2 class="section">Set by HR</h2>
    <div class="card card-body">
        <dl class="dl" style="grid-template-columns:140px 1fr"><dt>Joining date</dt><dd><?= format_date($e['joining_date']) ?></dd><dt>Department</dt><dd><?= e($e['department'] ?? '—') ?></dd><dt>Designation</dt><dd><?= e($e['designation'] ?: '—') ?></dd><dt>Employment</dt><dd><?= e(human_label($e['employment_type'])) ?></dd></dl>
        <p class="help">Salary, joining date and role are managed by HR.</p>
    </div>

    <?php if ($editable): ?>
        <button class="btn btn-primary btn-block mt-3" type="submit" style="height:52px"><?= icon('send', 'icon icon-sm') ?> Submit profile for review</button>
    <?php else: ?>
        <p class="help mt-3" style="text-align:center">Your profile is <?= $status === 'submitted' ? 'being reviewed by HR' : 'approved' ?>. To change details, contact HR.</p>
    <?php endif; ?>
</form>
