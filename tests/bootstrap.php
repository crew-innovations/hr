<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

date_default_timezone_set('Asia/Karachi');
define('BASE_PATH', dirname(__DIR__));
App\Core\Config::init(BASE_PATH . '/config');
App\Core\View::init(BASE_PATH . '/views');
App\Core\Env::set('APP_KEY', 'base64:' . base64_encode(str_repeat('k', 32)));
