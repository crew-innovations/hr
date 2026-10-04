<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\WebAttendanceService;
use Dompdf\Dompdf;
use Dompdf\Options;

/** "How to use Crew": the employee guide, as a page and as a PDF to share. Times and rules come from the settings. */
final class HelpController extends Controller
{
    /** @return array<string,mixed> the office rules the guide mentions */
    private function facts(): array
    {
        $s = App::settings();
        $fmt = fn (string $time) => date('h:i A', strtotime('2000-01-01 ' . $time));
        $weekday = date('Y-m-d', strtotime('monday this week'));
        $start = \App\Services\WorkHours::start($weekday);
        $grace = $s->int('grace_minutes', 15);
        $closes = App::get(WebAttendanceService::class)->signInClosesAt($weekday);
        $casual = App::db()->fetch("SELECT name, min_notice_hours FROM leave_types WHERE code = 'CL'");
        $sick = App::db()->fetch("SELECT name, backdate_days FROM leave_types WHERE code = 'SL'");
        $mode = (string) $s->get('office_check', 'either');
        $hasLocation = App::get(WebAttendanceService::class)->officeLocation() !== null;
        return [
            'company' => (string) $s->get('company_name', 'CREW INNOVATIONS'),
            'opens' => $fmt(\App\Services\WorkHours::opensAt($weekday)),
            'start' => $fmt($start),
            'late_after' => $fmt(date('H:i', strtotime("2000-01-01 $start +$grace minutes"))),
            'closes' => $closes?->format('h:i A'),
            'end' => $fmt(\App\Services\WorkHours::end($weekday)),
            'saturday' => \App\Services\WorkHours::saturdayLabel(),
            'remote' => $s->bool('remote_tracking_enabled'),
            'remote_hours' => \App\Services\WorkHours::workMinutes($weekday) / 60,
            'break' => ($b = \App\Services\WorkHours::breakWindow($weekday)) ? $b[0]->format('h:i A') . ' – ' . $b[1]->format('h:i A') : null,
            'remind_after' => max(0, $s->int('signout_reminder_minutes', 15)),
            'no_signout_by' => ($m = max(0, $s->int('missing_signout_after_minutes', 60))) > 0
                ? $fmt(date('H:i', strtotime('2000-01-01 ' . \App\Services\WorkHours::end($weekday) . " +$m minutes"))) : null,
            'paid_leave' => rtrim(rtrim((string) $s->get('monthly_paid_leave', '2'), '0'), '.'),
            'casual' => $casual['name'] ?? 'Casual Leave',
            'casual_hours' => (int) ($casual['min_notice_hours'] ?? 12),
            'sick' => $sick['name'] ?? 'Sick Leave',
            'sick_days' => (int) ($sick['backdate_days'] ?? 7),
            'location' => $hasLocation && $mode !== 'wifi',
            'wifi' => $mode === 'wifi' || $mode === 'both' || !$hasLocation,
            'radius' => App::get(WebAttendanceService::class)->officeRadius(),
            'face' => $s->bool('face_verification_enabled'),
            'receipts_day' => $s->int('allowance_receipts_open_day', 28),
            'receipts_auto' => $s->bool('allowance_claims_auto_approve'),
            'url' => rtrim((string) \App\Core\Config::get('app.url'), '/') ?: 'https://hr.crewinnovations.tech',
        ];
    }

    public function guide(Request $request): Response
    {
        $staff = App::auth()->can('dashboard.view');
        return $this->view('help/guide', ['title' => 'How to use Crew', 'g' => $this->facts(), 'staff' => $staff], $staff ? 'layouts/app' : 'layouts/portal');
    }

    public function pdf(Request $request): Response
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'Helvetica');
        $options->set('chroot', base_path());
        $options->set('tempDir', storage_path('cache'));
        $options->set('fontCache', storage_path('cache'));
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(View::render('pdf/guide', ['g' => $this->facts()], null), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        return new Response((string) $dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="Crew-employee-guide.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
