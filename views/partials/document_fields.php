<?php
/**
 * Document type + file fields of a document upload form (employee app and HR).
 * CNIC: two photos, front and back, taken with the camera or chosen from the phone; they are
 * joined into one document. A single PDF / scan showing both sides also works.
 *
 * @var array<string,string> $docTypes
 * @var string $default preselected type
 * @var string $idp id prefix (several forms on one page)
 */
$idp ??= 'doc';
$default ??= 'cnic';
?>
<div class="field"><label for="<?= e($idp) ?>_type">Document type</label>
    <select id="<?= e($idp) ?>_type" name="doc_type"><?php foreach ($docTypes as $k => $l): ?><option value="<?= e($k) ?>"<?= selected($k, $default) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>

<div data-show-when="doc_type=cnic">
    <div class="cnic-sides">
        <?php foreach (['front' => 'Front side', 'back' => 'Back side'] as $side => $label): ?>
            <div class="cnic-side" data-cnic-side>
                <div class="cnic-title"><?= icon('file', 'icon icon-sm') ?> <?= e($label) ?> <span class="cnic-done" data-cnic-done hidden><?= icon('check-circle', 'icon icon-sm') ?> added</span></div>
                <img class="cnic-preview" data-cnic-preview alt="" hidden>
                <div class="cnic-buttons">
                    <label class="btn btn-sm btn-primary"><?= icon('camera', 'icon icon-sm') ?> Take photo
                        <input class="sr-file" type="file" name="cnic_<?= $side ?>" accept="image/*" capture="environment" data-resize="1600" data-cnic-input></label>
                    <label class="btn btn-sm"><?= icon('upload', 'icon icon-sm') ?> Choose photo
                        <input class="sr-file" type="file" name="cnic_<?= $side ?>_file" accept="image/jpeg,image/png,image/webp" data-resize="1600" data-cnic-input></label>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?= error_for('cnic') ?>
    <details class="small mt-1"><summary>Have one PDF or scan that already shows both sides?</summary>
        <input class="mt-1" type="file" name="cnic_scan" accept="application/pdf,image/jpeg,image/png,image/webp" data-resize="1600"></details>
    <div class="help">Place the card on a plain surface in good light and fill the frame. Both sides are joined into one document automatically.</div>
</div>

<div data-show-when="doc_type=<?= e(implode(',', array_diff(array_keys($docTypes), ['cnic']))) ?>">
    <div class="field"><label for="<?= e($idp) ?>_title">Title <span class="label-hint">(optional)</span></label><input id="<?= e($idp) ?>_title" name="title" maxlength="150" placeholder="e.g. BS Software Engineering transcript"></div>
    <div class="field"><label for="<?= e($idp) ?>_file">File <span class="label-hint">(photo or PDF, up to 10 MB — made smaller automatically)</span></label>
        <input type="file" id="<?= e($idp) ?>_file" name="document" accept="application/pdf,image/jpeg,image/png,image/webp" data-resize="1600" class="<?= has_error('document') ?>"><?= error_for('document') ?></div>
</div>
