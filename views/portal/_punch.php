<?php
/** Sign-in / sign-out hero card. @var array $ctx @var array $employee */
$r = $ctx['record'];
$signedIn = $r && $r['check_in'];
$signedOut = $r && $r['check_out'];
$hour = (int) date('G');
?>
<div class="hero">
    <div class="hello"><?= $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening') ?></div>
    <div class="name"><?= e(explode(' ', $employee['full_name'])[0]) ?></div>
    <div class="clock" data-clock="<?= time() + (int) date('Z') ?>"><?= e(date('h:i A')) ?></div>
    <div class="meta"><?= e(date('l, d F Y')) ?> · Office <?= e($ctx['work_start']) ?> – <?= e($ctx['work_end']) ?></div>

    <?php if ($signedIn): ?>
        <div class="meta" style="margin-top:10px;font-size:14px;opacity:1">
            <?= icon('check-circle', 'icon icon-sm') ?> Signed in at <b><?= e(date('h:i A', strtotime($r['check_in']))) ?></b>
            <?php if ($signedOut): ?> · Signed out at <b><?= e(date('h:i A', strtotime($r['check_out']))) ?></b><?php endif; ?>
            · <?= e(App\Models\AttendanceStatus::meta($r['status'])['label']) ?>
        </div>
        <?php if (!$signedOut): ?>
            <button class="btn-punch out" type="button" data-punch="out" data-url="<?= e(url('/portal/attendance/punch')) ?>" data-need-face="<?= $ctx['face_required'] ? '1' : '0' ?>" <?= $ctx['can_sign_out'] ? '' : 'disabled' ?>><?= icon('logout') ?> Sign out</button>
        <?php endif; ?>
    <?php else: ?>
        <button class="btn-punch" type="button" data-punch="in" data-url="<?= e(url('/portal/attendance/punch')) ?>" data-need-face="<?= $ctx['face_required'] ? '1' : '0' ?>" <?= $ctx['can_sign_in'] ? '' : 'disabled' ?>><?= icon('fingerprint') ?> Sign in</button>
        <?php if ($ctx['block_reason']): ?><div class="meta" style="margin-top:10px;opacity:1"><?= icon('info', 'icon icon-sm') ?> <?= e($ctx['block_reason']) ?></div><?php endif; ?>
    <?php endif; ?>

    <div class="chips">
        <span class="chip <?= $ctx['ip_allowed'] ? '' : 'bad' ?>"><?= icon($ctx['ip_allowed'] ? 'check' : 'x') ?> <?= $ctx['ip_allowed'] ? ($ctx['ip_configured'] ? 'Office Wi-Fi' : 'Any network') : 'Not on office Wi-Fi' ?></span>
        <?php if ($ctx['face_required']): ?><span class="chip <?= $ctx['face_enrolled'] ? '' : 'bad' ?>"><?= icon($ctx['face_enrolled'] ? 'check' : 'x') ?> Face <?= $ctx['face_enrolled'] ? 'enrolled' : 'not enrolled' ?></span><?php endif; ?>
        <span class="chip"><?= icon('clock') ?> Late after <?= e($ctx['late_after']) ?></span>
        <?php if ($ctx['late_notice']): ?><span class="chip"><?= icon('send') ?> Late notice sent</span><?php endif; ?>
    </div>
</div>
<div id="punch-result" class="alert" hidden style="margin-top:12px"></div>
