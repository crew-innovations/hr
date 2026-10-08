<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotifyService;

final class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        $userId = (int) $this->userId();
        $items = App::get(NotifyService::class)->latest($userId, 60);
        $layout = App::auth()->can('dashboard.view') ? 'layouts/app' : 'layouts/portal';
        return $this->view('notifications/index', ['title' => 'Notifications', 'items' => $items], $layout);
    }

    /** Marks one notification read and follows its link (internal paths only). */
    public function open(Request $request, string $id): Response
    {
        $userId = (int) $this->userId();
        $n = $this->findOrFail('SELECT * FROM notifications WHERE id = :id AND user_id = :u', ['id' => $this->intParam($id), 'u' => $userId]);
        App::get(NotifyService::class)->markRead($userId, (int) $n['id']);
        $url = (string) ($n['url'] ?? '');
        return $this->redirect(str_starts_with($url, '/') && !str_starts_with($url, '//') ? $url : '/notifications');
    }

    public function readAll(Request $request): Response
    {
        App::get(NotifyService::class)->markRead((int) $this->userId());
        return $this->back($request, 'All notifications marked as read.', '/notifications');
    }

    /** HR: compose a direct notification (app + phone, optional email) to one employee or everyone. */
    public function compose(Request $request): Response
    {
        return $this->view('notifications/send', [
            'title' => 'Send message',
            'employees' => $this->messageableEmployees(),
        ], 'layouts/app');
    }

    public function send(Request $request): Response
    {
        $title = trim((string) $request->input('title'));
        $body = trim((string) $request->input('message'));
        $target = (string) $request->input('target', 'all');
        $email = $request->input('email') === '1';
        if ($title === '' || mb_strlen($title) > 120 || $body === '' || mb_strlen($body) > 1000) {
            \App\Core\Session::flash('error', 'Give a title (up to 120 characters) and a message (up to 1000).');
            return $this->redirect('/notifications/send');
        }
        $notify = App::get(NotifyService::class);
        $recipients = $target === 'all'
            ? array_map('intval', array_column($this->messageableEmployees(), 'id'))
            : [$this->intParam($target)];
        $sent = 0;
        foreach ($recipients as $employeeId) {
            $exists = $this->db()->fetchValue("SELECT 1 FROM employees WHERE id = :id AND deleted_at IS NULL AND status = 'active'", ['id' => $employeeId]);
            if (!$exists) {
                continue;
            }
            $notify->toEmployee($employeeId, $title, $body, '/notifications', $email);
            $sent++;
        }
        App::audit()->log('notification.sent', 'employee', $target === 'all' ? null : (int) $target,
            'Sent a message to ' . ($target === 'all' ? 'all staff' : 'one employee') . ': ' . mb_substr($title, 0, 80), null, ['recipients' => $sent, 'email' => $email]);
        return $this->redirect('/notifications/send', $sent > 0
            ? "Message sent to $sent employee(s)" . ($email ? ' (app, phone and email).' : ' (app and phone).')
            : 'No active employees with an app login to send to.');
    }

    /** Active employees who have an app login (so they can actually receive it). @return list<array<string,mixed>> */
    private function messageableEmployees(): array
    {
        return $this->db()->fetchAll(
            "SELECT e.id, e.full_name, e.employee_code FROM employees e
             JOIN users u ON u.employee_id = e.id AND u.status = 'active'
             WHERE e.deleted_at IS NULL AND e.status = 'active' ORDER BY e.full_name"
        );
    }
}
