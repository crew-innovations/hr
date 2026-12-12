<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\Controller;
use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\Srm\SrmClient;
use App\Services\Srm\SrmService;

/**
 * Public webhook that receives each closed/changed SRM attendance day (SRM → HR).
 *
 *  - No session, CSRF-exempt (it lives under /api), HTTPS only.
 *  - The body is verified with HMAC-SHA256 over the RAW bytes (secret = the HR API key),
 *    constant-time compared, BEFORE parsing. A wrong/absent signature → 401.
 *  - Answers 2xx fast; duplicates are normal (upsert by data.id).
 *  - When the module is OFF it answers 200 and stores nothing.
 */
final class SrmWebhookController extends Controller
{
    public function handle(Request $request): Response
    {
        $srm = App::get(SrmService::class);
        if (!$srm->enabled()) {
            return $this->json(['ok' => true, 'ignored' => 'module off'], 200);
        }
        $key = App::get(SrmClient::class)->apiKey();
        $raw = $request->rawBody();
        $sig = (string) ($request->header('X-SRM-Signature') ?? '');
        if ($key === '' || !$this->validSignature($raw, $sig, $key)) {
            return $this->json(['code' => 'BAD_SIGNATURE'], 401);
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload) || ($payload['event'] ?? '') !== 'attendance.day' || !is_array($payload['data'] ?? null)) {
            return $this->json(['ok' => true, 'ignored' => 'unrecognised event'], 200);
        }
        try {
            $srm->upsertDay($payload['data'], 'webhook');
        } catch (\Throwable $e) {
            \App\Core\Logger::exception($e, ['context' => 'srm webhook']);
            // 500 makes the SRM retry (up to 6 times) — acceptable; the upsert is idempotent
            return $this->json(['code' => 'PROCESSING_ERROR'], 500);
        }
        return $this->json(['ok' => true], 200);
    }

    private function validSignature(string $raw, string $header, string $key): bool
    {
        $expected = 'sha256=' . hash_hmac('sha256', $raw, $key);
        return $header !== '' && hash_equals($expected, $header);
    }
}
