<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\Migrator;
use App\Support\Crypto;

/**
 * One-time web installer. Disabled permanently once storage/installed.lock
 * exists (it returns 404 afterwards).
 */
final class InstallController extends Controller
{
    private function guard(): void
    {
        if (App::isInstalled()) {
            throw new HttpException(404);
        }
    }

    /** @return list<array{label:string,ok:bool,detail:string}> */
    private function requirements(): array
    {
        $checks = [
            ['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION],
            ['PDO MySQL extension', extension_loaded('pdo_mysql'), ''],
            ['mbstring extension', extension_loaded('mbstring'), ''],
            ['OpenSSL extension', extension_loaded('openssl'), ''],
            ['fileinfo extension', extension_loaded('fileinfo'), ''],
            ['GD extension (images in PDFs)', extension_loaded('gd'), 'recommended'],
            ['zip extension (Excel import/export)', class_exists(\ZipArchive::class), 'optional — CSV works without it'],
            ['Composer dependencies (vendor/)', class_exists(\Dompdf\Dompdf::class) && class_exists(\PHPMailer\PHPMailer\PHPMailer::class), ''],
            ['storage/ is writable', is_writable(storage_path()), storage_path()],
        ];
        return array_map(fn ($c) => ['label' => $c[0], 'ok' => (bool) $c[1], 'detail' => $c[2]], $checks);
    }

    public function show(Request $request): Response
    {
        $this->guard();
        $scheme = $request->isSecure() ? 'https' : 'http';
        return $this->view('install/index', [
            'title' => 'Install',
            'wide' => true,
            'requirements' => $this->requirements(),
            'envWritable' => is_writable(base_path()) || (is_file(base_path('.env')) && is_writable(base_path('.env'))),
            'defaults' => [
                'app_url' => $scheme . '://' . ($request->header('Host') ?? 'hr.crewinnovations.tech'),
                'db_host' => Env::get('DB_HOST', 'localhost'),
                'db_port' => Env::get('DB_PORT', '3306'),
                'db_database' => Env::get('DB_DATABASE', ''),
                'db_username' => Env::get('DB_USERNAME', ''),
            ],
            'envContent' => Session::get('_install_env'),
        ], 'layouts/minimal');
    }

    public function store(Request $request): Response
    {
        $this->guard();
        if (!Csrf::validate((string) $request->input('_token'))) {
            throw new HttpException(419);
        }
        foreach ($this->requirements() as $req) {
            if (!$req['ok'] && !in_array($req['detail'], ['recommended', 'optional — CSV works without it'], true)) {
                throw new ValidationException(['requirements' => 'Requirement not met: ' . $req['label']]);
            }
        }
        $data = Validator::validate($request->all(), [
            'app_url' => 'required|url|max:190',
            'db_host' => 'required|max:190', 'db_port' => 'required|int', 'db_database' => 'required|max:64', 'db_username' => 'required|max:64', 'db_password' => 'nullable|max:255',
            'company_name' => 'required|max:150', 'company_address' => 'nullable|max:255',
            'admin_name' => 'required|max:150', 'admin_email' => 'required|email|max:190', 'admin_password' => 'required|password',
        ], ['db_database' => 'Database name', 'db_username' => 'Database user', 'admin_password' => 'Admin password']);
        if ($data['admin_password'] !== $request->input('admin_password_confirmation')) {
            throw new ValidationException(['admin_password' => 'The passwords do not match.']);
        }
        $dbConfig = ['host' => $data['db_host'], 'port' => (int) $data['db_port'], 'database' => $data['db_database'], 'username' => $data['db_username'], 'password' => (string) $data['db_password']];
        try {
            $db = Database::connect($dbConfig);
        } catch (\PDOException $e) {
            throw new ValidationException(['db_host' => 'Could not connect to the database: ' . $e->getMessage()]);
        }
        App::set('db', $db);

        $appKey = (string) Env::get('APP_KEY', '') ?: Crypto::generateKey();
        Env::set('APP_KEY', $appKey);
        $env = $this->envFile($data, $appKey);
        $envPath = base_path('.env');
        $written = @file_put_contents($envPath, $env, LOCK_EX) !== false;
        if ($written) {
            @chmod($envPath, 0640);
        }

        (new Migrator($db, base_path('database/migrations')))->migrate();
        (require base_path('database/seeds/DefaultSeeder.php'))();
        App::settings()->flush();
        App::settings()->set('company_name', $data['company_name']);
        if ($data['company_address']) {
            App::settings()->set('company_address', $data['company_address']);
        }
        if (!$db->fetchValue('SELECT id FROM users WHERE email = :e', ['e' => $data['admin_email']])) {
            $roleId = $db->fetchValue("SELECT id FROM roles WHERE slug = 'super_admin'");
            $db->insert('users', [
                'role_id' => $roleId, 'name' => $data['admin_name'], 'email' => $data['admin_email'],
                'password_hash' => password_hash($data['admin_password'], PASSWORD_DEFAULT), 'password_changed_at' => date('Y-m-d H:i:s'),
            ]);
        }
        if (!$written) {
            // Show the .env content once so it can be uploaded manually; do not lock yet.
            Session::put('_install_env', $env);
            Session::flash('warning', 'The database is ready, but .env could not be written. Create the .env file with the content below, then reload this page and submit again.');
            return Response::redirect('/install');
        }
        file_put_contents(storage_path('installed.lock'), 'Installed ' . date('c'));
        Session::forget('_install_env');
        App::audit()->log('system.installed', 'system', null, 'Application installed');
        Session::flash('success', 'Installation complete. Sign in with your administrator account.');
        return Response::redirect('/login');
    }

    private function envFile(array $d, string $key): string
    {
        $q = fn (string $v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
        return implode("\n", [
            'APP_ENV=production',
            'APP_DEBUG=false',
            'APP_URL=' . rtrim($d['app_url'], '/'),
            'APP_TIMEZONE=Asia/Karachi',
            'APP_KEY=' . $key,
            '',
            'DB_HOST=' . $d['db_host'],
            'DB_PORT=' . $d['db_port'],
            'DB_DATABASE=' . $d['db_database'],
            'DB_USERNAME=' . $d['db_username'],
            'DB_PASSWORD=' . $q((string) $d['db_password']),
            '',
            'MAIL_HOST=smtp.hostinger.com',
            'MAIL_PORT=465',
            'MAIL_ENCRYPTION=ssl',
            'MAIL_USERNAME=',
            'MAIL_PASSWORD=',
            'MAIL_FROM_ADDRESS=',
            'MAIL_FROM_NAME=' . $q($d['company_name'] . ' HR'),
            '',
            'SESSION_LIFETIME=60',
            'CRON_TOKEN=' . bin2hex(random_bytes(20)),
            'WEB_SCHEDULER=true',
            'BACKUP_ENABLED=true',
            '',
        ]);
    }
}
