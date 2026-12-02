<div class="page-head"><h1>Finance — verify it's you</h1></div>
<div class="card card-body" style="max-width:420px">
    <p class="small muted">Enter the current 6-digit code from your authenticator app to open the finance module.</p>
    <form method="post" action="<?= e(url('/finance/2fa')) ?>"><?= csrf_field() ?>
        <div class="field"><label for="code">Authenticator code</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required style="letter-spacing:6px;font-size:20px;max-width:180px" autofocus></div>
        <button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Verify</button>
    </form>
    <hr style="margin:16px 0;border:none;border-top:1px solid var(--border,#e5e7eb)">
    <details>
        <summary class="small muted" style="cursor:pointer">Lost your phone or authenticator?</summary>
        <p class="small muted" style="margin:8px 0">This clears your current 2FA so you can scan a brand-new QR code on the next screen. You'll need your authenticator app to finish.</p>
        <form method="post" action="<?= e(url('/finance/2fa/reset')) ?>" onsubmit="return confirm('Reset your 2FA and set up a new QR code now?')"><?= csrf_field() ?>
            <button class="btn btn-ghost btn-xs" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Reset &amp; scan a new QR</button>
        </form>
    </details>
</div>
