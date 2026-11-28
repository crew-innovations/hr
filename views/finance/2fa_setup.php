<?php /** @var string $secret_grouped @var string $uri @var string $issuer */ ?>
<div class="page-head"><h1>Protect the finance module with 2FA</h1></div>
<div class="card card-body" style="max-width:560px">
    <p>The Invoicing &amp; Finance module holds money and client data, so it needs <b>Google Authenticator</b> (or any TOTP app) in addition to your password.</p>
    <ol class="small" style="line-height:1.8">
        <li>Install <b>Google Authenticator</b> (or Authy / Microsoft Authenticator) on your phone.</li>
        <li>Open it, tap <b>+ Add</b> → <b>Scan a QR code</b>, and scan the code below.</li>
        <li>Then enter the 6-digit code it shows, at the bottom, to switch 2FA on.</li>
    </ol>
    <div style="text-align:center;margin:14px 0">
        <div id="qrcode" style="display:inline-block;padding:12px;background:#fff;border:1px solid #e5e7eb;border-radius:10px"></div>
        <div class="small muted" style="margin-top:8px">Can't scan? In the app choose <b>Enter a setup key</b> and type this key (Time based):</div>
        <div class="mono" style="font-size:16px;letter-spacing:2px;background:var(--surface-2,#f1f5f9);padding:9px 12px;border-radius:8px;user-select:all;display:inline-block;margin-top:6px"><?= e($secret_grouped) ?></div>
    </div>
    <script src="<?= e(url('/assets/vendor/qrcode.min.js')) ?>"></script>
    <script>
        (function () {
            try { new QRCode(document.getElementById('qrcode'), { text: <?= json_encode($uri) ?>, width: 190, height: 190, correctLevel: QRCode.CorrectLevel.M }); }
            catch (e) { document.getElementById('qrcode').innerHTML = '<div class="small muted">QR could not load — use the setup key below.</div>'; }
        })();
    </script>
    <form method="post" action="<?= e(url('/finance/2fa/setup')) ?>"><?= csrf_field() ?>
        <div class="field"><label for="code">6-digit code from the app</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required style="letter-spacing:6px;font-size:20px;max-width:180px" autofocus></div>
        <button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Turn on 2FA</button>
    </form>
</div>
