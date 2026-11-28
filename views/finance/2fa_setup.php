<?php /** @var string $secret_grouped @var string $uri @var string $issuer */ ?>
<div class="page-head"><h1>Protect the finance module with 2FA</h1></div>
<div class="card card-body" style="max-width:560px">
    <p>The Invoicing &amp; Finance module holds money and client data, so it needs <b>Google Authenticator</b> (or any TOTP app) in addition to your password.</p>
    <ol class="small" style="line-height:1.8">
        <li>Install <b>Google Authenticator</b> (or Authy / Microsoft Authenticator) on your phone.</li>
        <li>In the app choose <b>Add</b> → <b>Enter a setup key</b>.</li>
        <li>Account: <b><?= e($issuer) ?></b>. Key: paste the code below. Type: <b>Time based</b>.</li>
        <li>Enter the 6-digit code it shows, below, to switch 2FA on.</li>
    </ol>
    <div class="field"><label>Your setup key</label>
        <div class="mono" style="font-size:18px;letter-spacing:2px;background:var(--surface-2,#f1f5f9);padding:10px 12px;border-radius:8px;user-select:all"><?= e($secret_grouped) ?></div>
    </div>
    <details class="small" style="margin:6px 0 14px"><summary>Or paste this setup link into your app</summary>
        <div class="mono" style="word-break:break-all;background:var(--surface-2,#f1f5f9);padding:8px;border-radius:8px;user-select:all;margin-top:6px"><?= e($uri) ?></div>
    </details>
    <form method="post" action="<?= e(url('/finance/2fa/setup')) ?>"><?= csrf_field() ?>
        <div class="field"><label for="code">6-digit code from the app</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required style="letter-spacing:6px;font-size:20px;max-width:180px" autofocus></div>
        <button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Turn on 2FA</button>
    </form>
</div>
