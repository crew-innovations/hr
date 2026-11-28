<div class="page-head"><h1>Finance — verify it's you</h1></div>
<div class="card card-body" style="max-width:420px">
    <p class="small muted">Enter the current 6-digit code from your authenticator app to open the finance module.</p>
    <form method="post" action="<?= e(url('/finance/2fa')) ?>"><?= csrf_field() ?>
        <div class="field"><label for="code">Authenticator code</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required style="letter-spacing:6px;font-size:20px;max-width:180px" autofocus></div>
        <button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Verify</button>
    </form>
</div>
