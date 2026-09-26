<?php

/** @var App\Core\Router $router */

use App\Controllers\Api\AttendanceApiController;

// Machine-to-machine API (biometric devices / sync agents). API key required.
$router->group('/api', ['throttle:120,1'], function ($r): void {
    $r->get('/health', [AttendanceApiController::class, 'health']);
    $r->post('/biometric/logs', [AttendanceApiController::class, 'logs'], ['api:attendance:write']);
    $r->post('/attendance/import', [AttendanceApiController::class, 'import'], ['api:attendance:write']);
    $r->post('/attendance/sync', [AttendanceApiController::class, 'sync'], ['api:attendance:sync']);
});
