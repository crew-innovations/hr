<?php

use App\Core\Env;

return [
    'name' => 'Crew HR',
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => (bool) Env::get('APP_DEBUG', false),
    'url' => rtrim((string) Env::get('APP_URL', ''), '/'),
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Karachi'),
    'version' => '1.54.1',
    // Security
    'login_max_attempts' => (int) Env::get('LOGIN_MAX_ATTEMPTS', 5),
    'login_lockout_minutes' => (int) Env::get('LOGIN_LOCKOUT_MINUTES', 15),
    'remember_days' => (int) Env::get('REMEMBER_DAYS', 14),
    'upload_max_kb' => (int) Env::get('UPLOAD_MAX_KB', 2048),
    'import_max_kb' => (int) Env::get('IMPORT_MAX_KB', 5120),
    // Requests to /cron/run?token=... trigger scheduled tasks (for hosts without CLI cron)
    'cron_token' => (string) Env::get('CRON_TOKEN', ''),
    // Run due scheduled tasks opportunistically during normal web requests
    'web_scheduler' => (bool) Env::get('WEB_SCHEDULER', true),
];
