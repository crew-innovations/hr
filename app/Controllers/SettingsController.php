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
        'email' => ['Email', 'SMTP server and payslip email template', 'mail'],
        'portal' => ['Employee portal', 'Self-service access for employees', 'user'],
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
        ]);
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
                default => 'nullable|max:255',
            };
        }
        $input = $request->all();
        $input['weekend_days'] = implode(',', array_filter(array_map('intval', $request->array('weekend_days')), fn ($d) => $d >= 1 && $d <= 7));
        $data = Validator::validate($input, $rules, array_map(fn ($d) => $d['label'], $definitions));

        if ($group === 'payroll' && (float) $data['working_days'] <= 0) {
            throw new ValidationException(['working_days' => 'Working days must be greater than zero.']);
        }
        if ($group === 'company' && !in_array((string) $data['timezone'], timezone_identifiers_list(), true)) {
            throw new ValidationException(['timezone' => 'Unknown timezone (e.g. Asia/Karachi).']);
        }
        $old = [];
        $new = [];
        foreach ($definitions as $key => $def) {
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
        }
        return $this->redirect('/settings/' . $group, $new ? 'Settings saved.' : 'No changes.');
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

    public function backups(Request $request): Response
    {
        return $this->view('settings/backups', ['title' => 'Backups', 'backups' => App::get(BackupService::class)->list()]);
    }

    public function createBackup(Request $request): Response
    {
        $file = App::get(BackupService::class)->run();
        return $this->redirect('/settings/backups', 'Backup created: ' . basename($file));
    }

    public function downloadBackup(Request $request, string $name): Response
    {
        $path = App::get(BackupService::class)->path($name);
        if ($path === null) {
            throw new HttpException(404);
        }
        App::audit()->log('backup.downloaded', 'backup', $name, 'Backup downloaded');
        return Response::download($path, $name, 'application/gzip');
    }
}
