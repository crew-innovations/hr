<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotifyService;
use App\Services\PushService;

/** Registers phones / browsers for push notifications. */
final class PushController extends Controller
{
    public function subscribe(Request $request): Response
    {
        $raw = json_decode((string) $request->input('subscription', ''), true);
        App::get(PushService::class)->subscribe((int) $this->userId(), is_array($raw) ? $raw : [], $request->userAgent());
        return $this->json(['ok' => true]);
    }

    public function unsubscribe(Request $request): Response
    {
        App::get(PushService::class)->unsubscribe((int) $this->userId(), (string) $request->input('endpoint', ''));
        return $this->json(['ok' => true]);
    }

    public function test(Request $request): Response
    {
        if (!App::get(PushService::class)->isSubscribed((int) $this->userId())) {
            return $this->json(['ok' => false, 'message' => 'Notifications are not turned on on this device yet.'], 409);
        }
        App::get(NotifyService::class)->toUser((int) $this->userId(), 'Notifications are working', 'You will get alerts like this on this device.', '/notifications');
        return $this->json(['ok' => true, 'message' => 'Test notification sent. It should appear within a few seconds.']);
    }
}
