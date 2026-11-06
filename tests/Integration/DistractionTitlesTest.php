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

    public function testAllowedAppIsNotFlaggedForThatEmployeeOnly(): void
    {
        $this->createAdmin();
        App::settings()->set('remote_distraction_words', 'youtube, whatsapp');
        $t = App::get(TimeTrackerService::class);
        // customer-support agent may use WhatsApp; a normal remote worker may not
        $support = $this->createEmployee('Support Agent', '50000', '2025-01-01', ['attendance_provider' => 'remote', 'allowed_distractions' => 'whatsapp']);
        $other = $this->createEmployee('Normal Worker', '50000', '2025-01-01', ['attendance_provider' => 'remote']);

        // WhatsApp is allowed for support, still a distraction for everyone else
        $this->assertSame('work', $t->classifyApp('(3) WhatsApp - Google Chrome', $support)['category']);
        $this->assertSame('distraction', $t->classifyApp('(3) WhatsApp - Google Chrome', $other)['category']);
        // YouTube is still a distraction even for the support agent (only WhatsApp was allowed)
        $this->assertSame('distraction', $t->classifyApp('Funny cats - YouTube', $support)['category']);

        // the allowed word is dropped from the list the agent receives, for that employee only
        $this->assertNotContains('whatsapp', $t->distractionWords($support));
        $this->assertContains('whatsapp', $t->distractionWords($other));
        $this->assertContains('youtube', $t->distractionWords($support));
    }
}
