<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\AnnouncementService;

/** HR: post and manage company announcements (notice board). */
final class AnnouncementController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->view('announcements/index', [
            'title' => 'Announcements',
            'items' => App::get(AnnouncementService::class)->all(),
        ]);
    }

    public function store(Request $request): Response
    {
        App::get(AnnouncementService::class)->create($request->all(), $this->userId());
        return $this->redirect('/announcements', 'Announcement posted. Employees have been notified.');
    }

    public function pin(Request $request, string $id): Response
    {
        $pinned = App::get(AnnouncementService::class)->togglePin($this->intParam($id), $this->userId());
        return $this->redirect('/announcements', $pinned ? 'Pinned to the top.' : 'Unpinned.');
    }

    public function delete(Request $request, string $id): Response
    {
        App::get(AnnouncementService::class)->delete($this->intParam($id), $this->userId());
        return $this->redirect('/announcements', 'Announcement removed.');
    }
}
