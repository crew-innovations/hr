<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\BackupService;
use App\Services\MailService;
use App\Services\PayrollLockService;
use App\Services\Scheduler;
use App\Services\UploadService;

final class SettingsController extends Controller
{
    private const GROUPS = [
        'company' => ['Company', 'Name, logo, address and currency', 'building'],
        'payroll' => ['Payroll', 'Working days, calculation method and rounding', 'wallet'],
        'attendance' => ['Attendance', 'Working hours, weekends, grace period and late rules', 'calendar-check'],
        'leave' => ['Leave', 'Monthly paid leave and carry forward', 'leave'],
        'finance' => ['Invoicing & Finance', 'Clients, invoices, multi-currency payments and 2FA (ships off)', 'wallet'],
        'email' => ['Email', 'SMTP server and payslip email template', 'mail'],
        'portal' => ['Employee portal', 'Self-service access, invitations and leave requests', 'user'],
        'sign_in' => ['Attendance sign-in', 'Office Wi-Fi IP, opening time, live selfie face check, auto absent', 'fingerprint'],
        'remote' => ['Remote work', 'Time tracker for remote workers: random screenshots, activity, hours', 'monitor'],
        'maintenance' => ['Maintenance', 'Off-server backups and background-job health alerts', 'database'],
        'integrations' => ['Slack', 'Late sign-in alerts, leave requests and error alerts in Slack', 'send'],
    ];

    public function index(Request $request): Response
    {
        return $this->view('settings/index', [
            'title' => 'Settings',
            'groups' => self::GROUPS,
            'tasks' => (new Scheduler())->status(),
        ]);
    }

    public function edit(Request $request, string $group): Response
    {
        if (!isset(self::GROUPS[$group])) {
            throw new HttpException(404);
        }
        $settings = App::settings();
        $definitions = $settings->definitions()[$group];
        $values = [];
        foreach ($definitions as $key => $def) {
            $values[$key] = $def['type'] === 'password' ? '' : $settings->get($key);
        }
        return $this->view('settings/edit', [
            'title' => self::GROUPS[$group][0] . ' settings',
            'group' => $group,
            'groups' => self::GROUPS,
            'definitions' => $definitions,
            'values' => $values,
            'passwordSet' => $settings->isStored('smtp_password') || (string) \App\Core\Env::get('MAIL_PASSWORD', '') !== '',
            'secretSet' => array_map(fn ($k) => $settings->isStored($k), array_combine(array_keys($definitions), array_keys($definitions))),
            'currentIp' => $request->ip(),
            'proxy' => $request->proxyDiagnostics(),
            'behindProxy' => $request->proxyDiagnostics()['warning'],
            'pushStatus' => $group === 'portal' ? App::get(\App\Services\PushService::class)->status() : null,
            'currentAllowed' => $group === 'sign_in' ? App::get(\App\Services\WebAttendanceService::class)->ipAllowed($request->ip()) : false,
            'otherNetworks' => $group === 'sign_in' ? App::get(\App\Services\WebAttendanceService::class)->otherNetworks() : [],
            'resolvedHosts' => $group === 'sign_in' ? $this->resolvedHosts() : [],
            'gdrive' => $group === 'remote' ? App::get(\App\Services\GoogleDriveStorage::class) : null,
        ]);
    }

    /** Start the Google Drive OAuth consent (for the external screenshot storage). */
    public function gdriveConnect(Request $request): Response
    {
        $drive = App::get(\App\Services\GoogleDriveStorage::class);
        if (!$drive->configured()) {
            return $this->redirect('/settings/remote', 'Enter the Google OAuth client ID and secret first, then connect.');
        }
        return Response::redirect($drive->authUrl());
    }

    public function gdriveCallback(Request $request): Response
    {
        $drive = App::get(\App\Services\GoogleDriveStorage::class);
        if ($request->query('error')) {
            return $this->redirect('/settings/remote', 'Google Drive was not connected: ' . (string) $request->query('error'));
        }
        $code = (string) $request->query('code');
        if ($code === '') {
            return $this->redirect('/settings/remote', 'Google Drive was not connected (no code returned).');
        }
        try {
            $drive->connect($code);
            App::settings()->set('remote_storage_driver', 'gdrive', $this->userId());
            App::audit()->log('settings.gdrive_connected', 'settings', 'remote', 'Google Drive connected for screenshot storage');
        } catch (\Throwable $e) {
            return $this->redirect('/settings/remote', 'Could not connect Google Drive: ' . $e->getMessage());
        }
        return $this->redirect('/settings/remote', 'Google Drive connected. New screenshots will be stored there.');
    }

    public function gdriveDisconnect(Request $request): Response
    {
        App::get(\App\Services\GoogleDriveStorage::class)->disconnect();
        if (App::settings()->get('remote_storage_driver') === 'gdrive') {
            App::settings()->set('remote_storage_driver', 'server', $this->userId());
        }
        App::audit()->log('settings.gdrive_disconnected', 'settings', 'remote', 'Google Drive disconnected');
        return $this->redirect('/settings/remote', 'Google Drive disconnected. Screenshots will be stored on this server unless you choose another option.');
    }

    /** @return array<string,list<string>> dynamic-DNS names in the office list and where they point now */
    private function resolvedHosts(): array
    {
        $out = [];
        foreach (\App\Support\IpMatcher::parseList((string) setting('office_ips')) as $entry) {
            if (\App\Support\IpMatcher::isHostname($entry)) {
                $out[$entry] = App::get(\App\Services\WebAttendanceService::class)->resolveHost($entry);
            }
        }
        return $out;
    }

    /** One click: make a network the office network (after the office internet address changed). */
    public function officeNetwork(Request $request): Response
    {
        $ip = trim((string) $request->input('ip'));
        $mode = $request->input('mode') === 'add' ? 'add' : 'replace';
        App::get(\App\Services\WebAttendanceService::class)->useAsOfficeNetwork($ip, $mode, $this->userId());
        return $this->back($request, $mode === 'replace'
            ? "Office network changed to $ip. Employees on the office Wi-Fi can sign in again."
            : "$ip added as an office network.", '/settings/sign_in');
    }

    public function update(Request $request, string $group): Response
    {
        if (!isset(self::GROUPS[$group])) {
            throw new HttpException(404);
        }
        $settings = App::settings();
        $definitions = $settings->definitions()[$group];
        $rules = [];
        foreach ($definitions as $key => $def) {
            if (!empty($def['hidden'])) {
                continue; // internal values (e.g. OAuth tokens) are never set from this form
            }
            $rules[$key] = match ($def['type']) {
                'int' => 'required|int|min_value:0|max_value:100000',
                'days' => 'required|half_step|min_value:0|max_value:31',
                'bool' => 'boolean',
                'email' => 'nullable|email|max:190',
                'time' => 'required|time',
                'select' => 'required|in:' . implode(',', array_keys($def['options'])),
                'text' => 'nullable|max:5000',
                'password' => 'nullable|max:255',
                'weekdays', 'file' => 'nullable',
                'iplist' => 'nullable|max:2000',
                default => 'nullable|max:255',
            };
        }
        $input = $request->all();
        $input['weekend_days'] = implode(',', array_filter(array_map('intval', $request->array('weekend_days')), fn ($d) => $d >= 1 && $d <= 7));
        $data = Validator::validate($input, $rules, array_map(fn ($d) => $d['label'] ?? '', $definitions));

        if ($group === 'sign_in') {
            $bad = array_filter(preg_split('/[\s,;]+/', (string) $data['office_ips']) ?: [], fn ($x) => $x !== '' && !\App\Support\IpMatcher::isValidEntry($x));
            if ($bad) {
                throw new ValidationException(['office_ips' => 'Not a valid IP address, range or network name: ' . implode(', ', $bad)]);
            }
            $data['office_ips'] = implode("\n", \App\Support\IpMatcher::parseList((string) $data['office_ips']));
            $location = trim((string) ($data['office_location'] ?? ''));
            if ($location !== '') {
                $parsed = \App\Services\WebAttendanceService::parseLocation($location);
                if ($parsed === null) {
                    throw new ValidationException(['office_location' => 'Enter latitude and longitude separated by a comma, e.g. 31.418715, 73.079109.']);
                }
                $data['office_location'] = sprintf('%.6f, %.6f', $parsed[0], $parsed[1]);
            }
            if (isset($data['office_radius_m']) && ((int) $data['office_radius_m'] < 10 || (int) $data['office_radius_m'] > 5000)) {
                throw new ValidationException(['office_radius_m' => 'Use a distance between 10 and 5000 metres.']);
            }
            if (in_array($data['office_check'] ?? '', ['location', 'both'], true) && $location === '') {
                throw new ValidationException(['office_location' => 'Set the office location first (or choose a Wi-Fi check).']);
            }
            if (!$this->db()->fetchValue('SELECT id FROM leave_types WHERE code = :c', ['c' => strtoupper((string) $data['late_notice_leave_type'])])) {
                throw new ValidationException(['late_notice_leave_type' => 'Unknown leave type code (see Leaves → Leave types).']);
            }
            $data['late_notice_leave_type'] = strtoupper((string) $data['late_notice_leave_type']);
        }
        if ($group === 'integrations') {
            if (($data['slack_webhook_url'] ?? '') !== '' && !preg_match('#^https://hooks\.slack\.com/services/[A-Za-z0-9/_-]+$#', (string) $data['slack_webhook_url'])) {
                throw new ValidationException(['slack_webhook_url' => 'Paste the full webhook URL from Slack (https://hooks.slack.com/services/…).']);
            }
            if (($data['slack_bot_token'] ?? '') !== '' && !preg_match('/^xoxb-[A-Za-z0-9-]+$/', (string) $data['slack_bot_token'])) {
                throw new ValidationException(['slack_bot_token' => 'A bot token starts with xoxb-.']);
            }
            foreach (['slack_webhook_url', 'slack_bot_token'] as $secret) {
                if ($request->input('clear_' . $secret)) {
                    $settings->set($secret, '', $this->userId());
                }
            }
        }
        if ($group === 'payroll' && (float) $data['working_days'] <= 0) {
            throw new ValidationException(['working_days' => 'Working days must be greater than zero.']);
        }
        if ($group === 'company' && !in_array((string) $data['timezone'], timezone_identifiers_list(), true)) {
            throw new ValidationException(['timezone' => 'Unknown timezone (e.g. Asia/Karachi).']);
        }
        $old = [];
        $new = [];
        foreach ($definitions as $key => $def) {
            if (!empty($def['hidden'])) {
                continue;
            }
            if ($def['type'] === 'file') {
                if ($file = $request->file($key)) {
                    $name = App::get(UploadService::class)->storeImage($file, 'company', $key);
                    App::get(UploadService::class)->delete('company', (string) $settings->get($key, ''));
                    $settings->set($key, $name, $this->userId());
                    $new[$key] = 'uploaded';
                } elseif ($request->input('remove_' . $key)) {
                    App::get(UploadService::class)->delete('company', (string) $settings->get($key, ''));
                    $settings->set($key, '', $this->userId());
                    $new[$key] = 'removed';
                }
                continue;
            }
            if ($def['type'] === 'password' && ($data[$key] ?? '') === '') {
                continue; // keep existing secret
            }
            $value = $data[$key] === null ? '' : (string) $data[$key];
            $current = (string) $settings->get($key, '');
            if ($value !== $current) {
                $old[$key] = $def['type'] === 'password' ? '[secret]' : $current;
                $new[$key] = $def['type'] === 'password' ? '[secret]' : $value;
                $settings->set($key, $value, $this->userId());
            }
        }
        if ($new) {
            App::audit()->log('settings.updated', 'settings', $group, self::GROUPS[$group][0] . ' settings updated', $old, $new);
            if (in_array($group, ['payroll', 'attendance', 'leave'], true)) {
                App::get(PayrollLockService::class)->markDirty();
            }
            // Company office hours changed → tell the SRM (it uses them for the attendance deadline).
            if (isset($new['work_start_time']) || isset($new['work_end_time'])) {
                App::get(\App\Services\Srm\SrmService::class)->syncOfficeHours();
            }
        }
        return $this->redirect('/settings/' . $group, $new ? 'Settings saved.' : 'No changes.');
    }

    /** @return list<string> migrations present on disk but not applied */
    private function pendingMigrations(): array
    {
        $files = array_map(fn ($f) => basename($f, '.sql'), glob(base_path('database/migrations/*.sql')) ?: []);
        sort($files);
        $done = $this->db()->fetchColumn('SELECT migration FROM migrations');
        return array_values(array_diff($files, $done));
    }

    public function system(Request $request): Response
    {
        return $this->view('settings/system', [
            'title' => 'System update',
            'version' => \App\Core\Config::get('app.version'),
            'pending' => $this->pendingMigrations(),
            'applied' => $this->db()->fetchAll('SELECT * FROM migrations ORDER BY id'),
            'php' => PHP_VERSION,
            'db' => (string) $this->db()->fetchValue('SELECT VERSION()'),
            'ip' => $request->ip(),
        ]);
    }

    public function runUpdate(Request $request): Response
    {
        if (!App::auth()->isSuperAdmin()) {
            throw new HttpException(403, 'Only a Super Admin can run system updates.');
        }
        App::get(BackupService::class)->run();
        $applied = (new \App\Services\Migrator($this->db(), base_path('database/migrations')))->migrate();
        (require base_path('database/seeds/DefaultSeeder.php'))();
        App::audit()->log('system.updated', 'system', null, 'Database updated: ' . ($applied ? implode(', ', $applied) : 'nothing to apply'));
        return $this->redirect('/settings/system', $applied ? 'Update complete: ' . implode(', ', $applied) . '. A backup was taken first.' : 'Database is already up to date.');
    }

    public function testEmail(Request $request): Response
    {
        $data = $this->validate($request, ['to' => 'required|email']);
        try {
            App::get(MailService::class)->send($data['to'], null, 'Test email from ' . App::settings()->get('company_name') . ' HR',
                "This is a test email.\n\nIf you received it, SMTP is configured correctly.");
        } catch (\Throwable $e) {
            App::audit()->log('email.test_failed', 'settings', 'email', 'Test email failed: ' . $e->getMessage());
            throw new \App\Exceptions\BusinessRuleException('Test email failed: ' . $e->getMessage());
        }
        App::audit()->log('email.test', 'settings', 'email', 'Test email sent to ' . $data['to']);
        return $this->redirect('/settings/email', 'Test email sent to ' . $data['to'] . (App::settings()->get('mail_driver') === 'log' ? ' (log driver: written to the log, not delivered)' : '') . '.');
    }

    public function testSlack(Request $request): Response
    {
        $slack = App::get(\App\Services\SlackService::class);
        $sent = [];
        try {
            if ($slack->channelConfigured()) {
                $slack->deliver('channel', null, ':white_check_mark: Test message from ' . App::settings()->get('company_name') . ' HR — Slack alerts are working.');
                $sent[] = 'the HR channel';
            }
            $member = App::auth()->employeeId() ? (string) $this->db()->fetchValue('SELECT slack_user_id FROM employees WHERE id = :id', ['id' => App::auth()->employeeId()]) : '';
            if ($slack->dmConfigured() && $member !== '') {
                $slack->deliver('dm', $member, ':wave: Test direct message from the HR system.');
                $sent[] = 'you (direct message)';
            }
        } catch (\Throwable $e) {
            App::audit()->log('slack.test_failed', 'settings', 'integrations', 'Slack test failed: ' . $e->getMessage());
            throw new \App\Exceptions\BusinessRuleException('Slack test failed: ' . $e->getMessage());
        }
        if (!$sent) {
            throw new \App\Exceptions\BusinessRuleException('Add the Slack webhook URL (and save) before testing.');
        }
        App::audit()->log('slack.test', 'settings', 'integrations', 'Slack test sent to ' . implode(' and ', $sent));
        return $this->redirect('/settings/integrations', 'Test message sent to ' . implode(' and ', $sent) . '.');
    }

    private function assertSuperAdmin(): void
    {
        if (!App::auth()->isSuperAdmin()) {
            throw new HttpException(403, 'Only a Super Admin can clear data.');
        }
    }

    public function data(Request $request): Response
    {
        $this->assertSuperAdmin();
        return $this->view('settings/data', ['title' => 'Clear data', 'counts' => App::get(\App\Services\DataResetService::class)->counts()]);
    }

    public function clearData(Request $request): Response
    {
        $this->assertSuperAdmin();
        $data = $this->validate($request, ['mode' => 'required|in:activity,everything', 'confirm' => 'required', 'password' => 'required']);
        if (trim((string) $data['confirm']) !== 'CLEAR') {
            throw new ValidationException(['confirm' => 'Type CLEAR in capital letters to confirm.']);
        }
        $hash = (string) $this->db()->fetchValue('SELECT password_hash FROM users WHERE id = :id', ['id' => $this->userId()]);
        if (!password_verify((string) $data['password'], $hash)) {
            App::audit()->log('system.data_clear_denied', 'system', null, 'Clear data refused: wrong password');
            throw new ValidationException(['password' => 'Your password is not correct.']);
        }
        $result = App::get(\App\Services\DataResetService::class)->clear((string) $data['mode'], (bool) $request->input('clear_audit'), (int) $this->userId());
        return $this->redirect('/settings/data', 'Data cleared. A full backup was saved first (' . $result['backup'] . ' in Settings → Backups) in case you need anything back.');
    }

    public function backups(Request $request): Response
    {
        return $this->view('settings/backups', ['title' => 'Backups', 'backups' => App::get(BackupService::class)->list()]);
    }

    public function createBackup(Request $request): Response
    {
        $file = App::get(BackupService::class)->run();
        return $this->redirect('/settings/backups', 'Backup created: ' . basename($file));
    }

    public function createFullBackup(Request $request): Response
    {
        $file = App::get(BackupService::class)->runFull((bool) $request->input('include_selfies'));
        return $this->redirect('/settings/backups', 'Full backup created: ' . basename($file) . ' (' . number_format(filesize($file) / 1048576, 1) . ' MB). Download it and keep it off the server.');
    }

    public function downloadBackup(Request $request, string $name): Response
    {
        $path = App::get(BackupService::class)->path($name);
        if ($path === null) {
            throw new HttpException(404);
        }
        App::audit()->log('backup.downloaded', 'backup', $name, 'Backup downloaded');
        return Response::download($path, $name, str_ends_with($name, '.zip') ? 'application/zip' : 'application/gzip');
    }
}
