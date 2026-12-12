<?php

/** @var App\Core\Router $router */

use App\Controllers\Api\AttendanceApiController;
use App\Controllers\Api\SrmWebhookController;
use App\Controllers\Api\TrackerApiController;

// Machine-to-machine API (biometric devices / sync agents). API key required.
$router->group('/api', ['throttle:120,1'], function ($r): void {
    $r->get('/health', [AttendanceApiController::class, 'health']);
    $r->post('/biometric/logs', [AttendanceApiController::class, 'logs'], ['api:attendance:write']);
    $r->post('/attendance/import', [AttendanceApiController::class, 'import'], ['api:attendance:write']);
    $r->post('/attendance/sync', [AttendanceApiController::class, 'sync'], ['api:attendance:sync']);
    // Crew SRM webhook (SRM -> HR). Verified by HMAC signature inside the controller, not an API key.
    $r->post('/srm/webhook', [SrmWebhookController::class, 'handle']);
});

// Crew Tracker desktop app. Each remote worker's computer authenticates with its
// own agent token (AgentTokenMiddleware). Higher throttle for frequent heartbeats.
$router->group('/api/tracker', ['throttle:300,1', 'agent'], function ($r): void {
    $r->get('/config', [TrackerApiController::class, 'config']);
    $r->post('/start', [TrackerApiController::class, 'start']);
    $r->post('/beat', [TrackerApiController::class, 'beat']);
    $r->post('/shot', [TrackerApiController::class, 'shot']);
    $r->post('/shot-url', [TrackerApiController::class, 'shotUrl']);
    $r->post('/shot-done', [TrackerApiController::class, 'shotDone']);
    $r->post('/shot-failed', [TrackerApiController::class, 'shotFailed']);
    $r->post('/clip', [TrackerApiController::class, 'clip']);
    $r->post('/stop', [TrackerApiController::class, 'stop']);
    $r->get('/app-script', [TrackerApiController::class, 'appScript']);
});
