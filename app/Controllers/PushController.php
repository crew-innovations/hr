<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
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
        $results = App::get(PushService::class)->sendTestNow((int) $this->userId());
        if ($results === []) {
            return $this->json(['ok' => false, 'message' => 'No phone or browser is registered for your account yet. Press "Turn on notifications" and choose Allow first.'], 409);
        }
        $lines = [];
        foreach ($results as $r) {
            $lines[] = $r['device'] . ': ' . ($r['ok'] ? 'sent ✓'
                : (in_array($r['status'], [404, 410], true) ? 'this registration has expired and was removed — press "Turn on notifications" again'
                : 'failed (' . ($r['status'] ?: 'no connection') . ($r['answer'] !== '' ? ' — ' . $r['answer'] : '') . ')'));
        }
        $ok = (bool) array_filter($results, fn ($r) => $r['ok']);
        return $this->json(['ok' => $ok, 'message' => ($ok ? "Test sent. It should appear within a few seconds.\n\n" : "The test could not be delivered.\n\n") . implode("\n", $lines)
            . ($ok ? "\n\nNothing on the phone? Check that notifications for Crew / Chrome are allowed and Do Not Disturb or battery saver is off." : '')], $ok ? 200 : 502);
    }
}
