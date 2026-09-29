<?php /* Push notifications: the public key browsers subscribe with, and where to register them. */ ?>
<meta name="push-key" content="<?= e(App\Core\App::get(App\Services\PushService::class)->publicKey()) ?>">
<meta name="push-url" content="<?= e(url('/push')) ?>">
