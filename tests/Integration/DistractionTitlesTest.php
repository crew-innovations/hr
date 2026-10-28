<?php
declare(strict_types=1);
namespace Tests\Integration;
use App\Core\App;
use App\Services\TimeTrackerService;
final class DistractionTitlesTest extends DatabaseTestCase
{
    public function testRealBrowserTitles(): void
    {
        $this->createAdmin();
        App::settings()->set('remote_distraction_words', 'youtube, netflix, facebook, instagram, tiktok, prime video, twitch, whatsapp');
        $t = App::get(TimeTrackerService::class);
        foreach ([
            'WhatsApp',
            'WhatsApp Web',
            '(3) WhatsApp - Google Chrome',
            'WhatsApp - Personal - Microsoft​ Edge',
            'Funny cats - YouTube - Google Chrome',
            'YouTube - Mozilla Firefox',
        ] as $title) {
            $this->assertSame('distraction', $t->classifyApp($title)['category'], $title . ' must be a distraction');
        }
        // real work stays work
        $this->assertSame('work', $t->classifyApp('main.py - Visual Studio Code')['category']);
        $this->assertSame('work', $t->classifyApp('Inbox (2) - Gmail - Google Chrome')['category']);
    }
}
