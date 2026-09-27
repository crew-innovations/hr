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
}
