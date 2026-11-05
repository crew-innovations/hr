<?php
/** Sign-in / sign-out hero card. @var array $ctx @var array $employee */
$r = $ctx['record'];
$signedIn = $r && $r['check_in'];
$signedOut = $r && $r['check_out'];
$hour = (int) date('G');
$url = url('/portal/attendance/punch');
$face = $ctx['face_required'] ? '1' : '0';
$strict = $ctx['face_required'] && setting('liveness_required') === '1' ? '1' : '0';
$nonce = \App\Controllers\PortalController::punchNonce();
// before the opening time, the only thing stopping sign-in is the clock → show a countdown
$waitingToOpen = !$signedIn && $ctx['opens_in'] > 0 && $ctx['opens_in'] < 6 * 3600 && $ctx['working_day'] && $ctx['enabled'];
$loc = $ctx['needs_location'] ? '1' : '0';
$locAttr = 'data-need-location="' . $loc . '" data-location-target="' . (int) $ctx['office_radius'] . '"';
$placeLabel = $ctx['place_ok'] ? ($ctx['ip_configured'] && $ctx['place_mode'] !== 'location' ? 'Office Wi-Fi' : 'Any network')
    : ($ctx['needs_location'] ? 'Location checked at sign-in' : 'Not on office Wi-Fi');
?>
<div class="hero">
    <div class="hello"><?= $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening') ?></div>
    <div class="name"><?= e(explode(' ', $employee['full_name'])[0]) ?></div>
    <div class="clock" data-clock="<?= time() + (int) date('Z') ?>"><?= e(date('h:i A')) ?></div>
    <div class="meta"><?= e(date('l, d F Y')) ?> · Office <?= e($ctx['work_start']) ?> – <?= e($ctx['work_end']) ?></div>

    <div class="punch-row">
        <?php if ($signedIn): ?>
            <div class="punch-done"><?= icon('check-circle') ?><span><small>Signed in</small><?= e(date('h:i A', strtotime($r['check_in']))) ?></span></div>
        <?php else: ?>
            <button class="btn-punch" type="button" data-punch="in" data-url="<?= e($url) ?>" data-need-face="<?= $face ?>" data-liveness-required="<?= $strict ?>" <?= $locAttr ?> data-nonce="<?= e($nonce) ?>" <?= $ctx['can_sign_in'] ? '' : 'disabled' ?>><?= icon('login') ?> Sign in</button>
        <?php endif; ?>
        <?php if ($signedOut): ?>
            <div class="punch-done out"><?= icon('check-circle') ?><span><small>Signed out</small><?= e(date('h:i A', strtotime($r['check_out']))) ?></span></div>
        <?php else: ?>
            <button class="btn-punch out" type="button" data-punch="out" data-url="<?= e($url) ?>" data-need-face="<?= $face ?>" data-liveness-required="<?= $strict ?>" <?= $locAttr ?> data-nonce="<?= e($nonce) ?>" <?= $ctx['can_sign_out'] ? '' : 'disabled' ?>
                <?php if ($r && $r['status'] === 'present'):
                    $erApproved = ($ctx['early_request'] ?? null) && $ctx['early_request']['status'] === 'approved';
                    $earlyMsg = $erApproved
                        ? 'It is before ' . $ctx['sign_out_from_label'] . '. HR approved your early leave, so signing out now counts as HALF DAY LEAVE (0.5 from your leave balance). Sign out from ' . $ctx['sign_out_from_label'] . ' to keep it a full Present day. Sign out now?'
                        : 'It is before ' . $ctx['sign_out_from_label'] . ' and HR has not approved you to leave early. If you sign out now you will be marked HALF DAY ABSENT. Ask HR first: Leave → Leave early. Sign out anyway?';
                ?>data-early-before="<?= (int) $ctx['sign_out_from'] ?>" data-early-msg="<?= e($earlyMsg) ?>"<?php endif; ?>
                title="<?= $signedIn ? '' : 'Sign in first' ?>"><?= icon('logout') ?> Sign out</button>
        <?php endif; ?>
    </div>

    <?php if ($signedIn): ?>
        <div class="meta" style="margin-top:10px;opacity:1">Today: <b><?= e(App\Models\AttendanceStatus::meta($r['status'])['label']) ?></b><?= $r['worked_minutes'] ? ' · worked ' . intdiv((int) $r['worked_minutes'], 60) . 'h ' . ((int) $r['worked_minutes'] % 60) . 'm' : '' ?></div>
        <?php if (!$signedOut): $er = $ctx['early_request']; ?>
            <div class="meta" style="margin-top:6px;opacity:1"><?= icon('clock', 'icon icon-sm') ?>
                <?php if ($er && $er['status'] === 'approved'): ?>HR approved leaving early: sign out before <b><?= e($ctx['sign_out_from_label']) ?></b> counts as a paid Half Day Leave; from <b><?= e($ctx['sign_out_from_label']) ?></b> it stays a full Present day.
                <?php elseif ($er): ?>Your "Leave early" request (<?= e(date('h:i A', strtotime('2000-01-01 ' . $er['leave_at']))) ?>) is waiting for HR — until it is approved, leaving before <?= e($ctx['sign_out_from_label']) ?> is Half Day Absent.
                <?php else: ?>Sign out from <b><?= e($ctx['sign_out_from_label']) ?></b>. Need to leave earlier? <a href="<?= e(url('/portal/leave?tab=early')) ?>" style="color:inherit;text-decoration:underline">Ask HR first</a>.<?php endif; ?></div>
        <?php endif; ?>
        <?php if (!$signedOut && !$ctx['place_ok'] && !$ctx['needs_location']): ?><div class="meta" style="margin-top:6px;opacity:1"><?= icon('info', 'icon icon-sm') ?> Connect to the office Wi-Fi to sign out.</div><?php endif; ?>
    <?php elseif ($waitingToOpen): ?>
        <div class="opens" data-opens-in="<?= (int) $ctx['opens_in'] ?>"><?= icon('clock', 'icon icon-sm') ?> Sign-in opens at <b><?= e($ctx['opens_at']) ?></b> · <span data-countdown></span></div>
    <?php elseif ($ctx['block_reason']): ?>
        <div class="meta" style="margin-top:10px;opacity:1"><?= icon('info', 'icon icon-sm') ?> <?= e($ctx['block_reason']) ?></div>
    <?php endif; ?>

    <div class="chips">
        <span class="chip <?= $ctx['place_ok'] || $ctx['needs_location'] ? '' : 'bad' ?>"><?= icon($ctx['place_ok'] ? 'check' : ($ctx['needs_location'] ? 'map-pin' : 'x')) ?> <?= e($placeLabel) ?></span>
        <?php if ($ctx['face_required']): ?><span class="chip <?= $ctx['face_enrolled'] ? '' : 'bad' ?>"><?= icon($ctx['face_enrolled'] ? 'check' : 'x') ?> Face <?= $ctx['face_enrolled'] ? 'enrolled' : 'not enrolled' ?></span><?php endif; ?>
        <span class="chip"><?= icon('clock') ?> Opens <?= e($ctx['opens_at']) ?> · late after <?= e($ctx['late_after']) ?><?= $ctx['closes_at'] ? ' · closes ' . e($ctx['closes_at']) : '' ?></span>
        <?php if ($ctx['late_notice']): ?><span class="chip"><?= icon('send') ?> Late notice sent</span><?php endif; ?>
    </div>
</div>
<?php if ($ctx['needs_location'] && !$signedOut): ?>
    <p class="small muted" style="margin:8px 4px 0"><?= icon('map-pin', 'icon icon-sm') ?> Sign in / Sign out only works <b>at the office</b>: your phone's location is checked when you press the button. Allow location for the Crew app when asked.</p>
<?php elseif (!$ctx['place_ok'] && !$signedOut): ?>
    <p class="small muted" style="margin:8px 4px 0">You can use this app from anywhere. Only <b>Sign in / Sign out</b> needs the office Wi-Fi.</p>
<?php endif; ?>
<div id="punch-result" class="alert" hidden style="margin-top:12px"></div>
<?php if (!$signedOut && $ctx['working_day']): ?>
    <p class="small muted" style="margin:8px 4px 0">Problem signing in or out (camera, location or Wi-Fi)? Tell HR — they can record your attendance manually.</p>
<?php endif; ?>
