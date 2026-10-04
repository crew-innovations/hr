<?php
/** The employee guide (page and PDF). @var array<string,mixed> $g office rules */
$where = $g['location'] && !$g['wifi'] ? 'inside the office (within ' . (int) $g['radius'] . ' m)'
    : ($g['location'] ? 'inside the office (within ' . (int) $g['radius'] . ' m) and on the office Wi-Fi' : 'connected to the office Wi-Fi');
?>
<div class="g-rules">
    <div><b><?= e($g['opens']) ?></b><span>Sign-in opens</span></div>
    <div><b><?= e($g['late_after']) ?></b><span>Late after</span></div>
    <?php if ($g['closes']): ?><div><b><?= e($g['closes']) ?></b><span>Sign-in closes → Absent</span></div><?php endif; ?>
    <div><b><?= e($g['end']) ?></b><span>Office ends — sign out</span></div>
</div>
<?php if (!empty($g['saturday'])): ?><p class="g-note"><b>Saturday hours:</b> <?= e($g['saturday']) ?>. On Saturdays sign-in, late time and sign-out follow these hours.</p><?php endif; ?>

<h2>1. Install the Crew app (once)</h2>
<p>Crew works only as an app on your phone, not in a normal browser tab. Open <b><?= e($g['url']) ?></b> on your phone:</p>
<ul>
    <li><b>Android (Chrome):</b> tap <b>Install app</b> on the screen, or the <b>⋮</b> menu → <b>Install app</b> / <b>Add to Home screen</b>.</li>
    <li><b>iPhone (Safari):</b> tap <b>Share</b> → <b>Add to Home Screen</b> → <b>Add</b>. (iOS 16.4 or newer is needed for notifications.)</li>
    <li>From now on always open <b>Crew</b> from your home screen.</li>
</ul>

<h2>2. First sign-in and your profile</h2>
<ol>
    <li>Sign in with the email and temporary password HR sent you, then choose your own password.</li>
    <li>Complete your profile in this order: <b>profile picture</b> → <b>live selfie</b> (look at the camera, turn your head when asked) → <b>documents</b> → <b>your details</b> → <b>Submit to HR</b>.</li>
    <li><b>CNIC:</b> add the <b>front</b> and the <b>back</b> — for each side tap <b>Take photo</b> (camera) or <b>Choose photo</b> (gallery). Both sides are joined into one document. Also add your transcript or degree.</li>
    <li>Wait for HR to approve. The rest of the app opens as soon as HR has added your joining date.</li>
</ol>

<h2>3. Turn on notifications</h2>
<p>Tap <b>Turn on notifications</b> and choose <b>Allow</b>. You will get absence alerts, leave decisions, payslips and allowance updates on your phone. If you blocked them by mistake: Android — long-press the Crew icon → <b>App info</b> → <b>Notifications</b>; iPhone — <b>Settings</b> → <b>Notifications</b> → <b>Crew</b>. To check, use the account menu (your picture, top right) → <b>Test notifications</b>.</p>

<h2>4. Every day: sign in and sign out</h2>
<ol>
    <li>Be <b><?= e($where) ?></b>.</li>
    <li>Open Crew → <b>Home</b> → <b>Sign in</b> (from <?= e($g['opens']) ?>).<?php if ($g['location']): ?> Allow <b>location</b> the first time — it is only checked when you press Sign in or Sign out.<?php endif; ?></li>
    <?php if ($g['face']): ?><li>The camera opens: look straight at it in good light, then <b>turn your head</b> when asked. No glasses or mask.</li><?php endif; ?>
    <li>You see <b>Present</b> (or late) straight away.</li>
    <li>Before leaving (after <?= e($g['end']) ?>), open Crew and tap <b>Sign out</b> the same way.</li>
    <?php if (!empty($g['no_signout_by'])): ?><li><b>Always sign out.</b><?= $g['remind_after'] ? ' If you forget, Crew reminds you ' . (int) $g['remind_after'] . ' minutes after the office closes.' : '' ?> Not signed out by <b><?= e($g['no_signout_by']) ?></b>: a Present day becomes <b>Half Day Absent</b>, and a late day becomes <b>Absent</b>. If you are still in the office, signing out later that day puts it back.</li><?php endif; ?>
</ol>
<table class="g-table">
    <thead><tr><th>You sign in</th><th>Your attendance</th></tr></thead>
    <tbody>
        <tr><td>By <?= e($g['late_after']) ?></td><td>Present</td></tr>
        <tr><td>After <?= e($g['late_after']) ?>, and you sent <b>"I'll be late"</b> before <?= e($g['start']) ?></td><td>Half Day Leave (paid, from your leave balance)</td></tr>
        <tr><td>After <?= e($g['late_after']) ?> without a late notice</td><td>Half Day Absent (half day unpaid)</td></tr>
        <?php if ($g['closes']): ?><tr><td>Not signed in by <?= e($g['closes']) ?></td><td><b>Absent</b> — sign-in closes; you and HR get an email</td></tr>
        <?php else: ?><tr><td>No sign-in all day</td><td><b>Absent</b> — you and HR get an email</td></tr><?php endif; ?>
    </tbody>
</table>

<?php if (!empty($g['break'])): ?><p><b>Daily break:</b> <?= e($g['break']) ?> (not counted as work).</p><?php endif; ?>

<h2>5. Fix my attendance</h2>
<p>Forgot to sign out, or a phone problem stopped you signing in? Open <b>Leave</b> → <b>Fix attendance</b>, choose the day and the correct times, and send it. Nothing changes until HR approves; then the normal rules apply to those times.</p>

<?php if (!empty($g['remote'])): ?>
<h2>6. Working from home (time tracker)</h2>
<p>If you are a remote worker, or HR approved a <b>work-from-home</b> day for you, you track time on your <b>computer</b> (Google Chrome or Microsoft Edge), not your phone:</p>
<ol>
    <li>Open Crew on the computer → <b>Time tracker</b> → <b>Start work</b>.</li>
    <li>Choose <b>Entire screen</b> and press <b>Share</b>, and allow the activity check. Keep the tab open (you can minimise it).</li>
    <li>Screenshots of your screen are taken at random moments while you work. Time without keyboard or mouse, and the daily break, do not count.</li>
    <li>A full day is about <?= e(rtrim(rtrim(number_format((float) $g['remote_hours'], 1), '0'), '.')) ?> hours of active time. Less than that is Half Day Absent; much less is Absent.</li>
    <li>If you stop sharing or close the tab, HR is told and that time does not count. If you are away for more than an hour you get a reminder.</li>
</ol>
<?php endif; ?>

<h2>7. Running late</h2>
<p>Before <?= e($g['start']) ?>: <b>Leave</b> → <b>I'll be late</b> → add a short reason and send it. Then a late sign-in counts as a paid half day instead of Half Day Absent.</p>

<h2>8. Leaving early</h2>
<p>Need to go before <?= e($g['end']) ?>? <b>Ask HR first:</b> <b>Leave</b> → <b>Leave early</b> → choose the time and give a reason. Only when HR <b>approves</b> can you sign out early and stay <b>Present</b>. Signing out early without approval makes the day <b>Half Day Absent</b> (the app warns you before you sign out). If HR approves later the same day, it becomes Present again.</p>

<h2>9. Leave</h2>
<ul>
    <li>You get <b><?= e($g['paid_leave']) ?> paid leave days every month</b>. See how many are left under <b>Leave</b>.</li>
    <li><b>Apply:</b> <b>Leave</b> → <b>Apply</b> → choose the type, the date(s), full or half day, and a reason → <b>Send request</b>. You get a notification when HR approves or rejects it.</li>
    <li><b><?= e($g['casual']) ?>:</b> apply at least <b><?= (int) $g['casual_hours'] ?> hours</b> before the day starts.</li>
    <li><b><?= e($g['sick']) ?>:</b> any time, also for up to <?= (int) $g['sick_days'] ?> days back.</li>
    <li>A day with a <b>pending</b> request is not marked Absent while HR decides.</li>
</ul>

<h2>10. Payslips</h2>
<p><b>Payslips</b> tab → tap the month to download the PDF. You also get it by email when payroll is finalised.</p>

<h2>11. Allowances (if you have one)</h2>
<p><b>Home</b> → <b>Allowances</b>. Receipts can be uploaded from the <b><?= (int) $g['receipts_day'] ?>th</b> until the end of each month (you get a reminder): choose the allowance, the date and amount, add a clear photo of the receipt → <b>Submit</b>.<?= $g['receipts_auto'] ? ' Within your monthly amount it is added to that month\'s salary straight away.' : ' HR reviews it and you are notified.' ?></p>

<h2>12. Your account</h2>
<ul>
    <li><b>Profile</b> tab: your details and documents. If HR asks you for a document (or to upload one again), you get a notification — open <b>Profile</b> and tap <b>Upload now</b>.</li>
    <li><b>Change password:</b> account menu → <b>Change password</b>. Forgot it? On the sign-in page tap <b>Forgot password?</b>.</li>
    <li>Never share your password. Every sign-in is recorded.</li>
</ul>

<h2>13. If something does not work</h2>
<table class="g-table">
    <thead><tr><th>Problem</th><th>What to do</th></tr></thead>
    <tbody>
        <?php if ($g['location']): ?><tr><td>"You are … from the office" / location blocked</td><td>Turn on Location/GPS (high accuracy), allow location for Crew, step near a window and try again.</td></tr><?php endif; ?>
        <?php if ($g['wifi']): ?><tr><td>"Not connected to the office Wi-Fi"</td><td>Connect to the office Wi-Fi (not mobile data). HR is told automatically if the office connection changed.</td></tr><?php endif; ?>
        <tr><td>Face not recognised</td><td>Good light on your face, no glasses/mask, hold the phone at eye level, try again.</td></tr>
        <tr><td>Camera does not open</td><td>Allow the camera for Crew in the phone settings, close and reopen the app.</td></tr>
        <tr><td>No notifications</td><td>Account menu → Test notifications. Allow notifications for Crew; turn off battery saver / Do Not Disturb.</td></tr>
        <tr><td>Anything else, or you could not sign in</td><td><b>Tell HR the same day</b> — HR can record your attendance by hand.</td></tr>
    </tbody>
</table>
