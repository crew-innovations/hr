<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Controllers\HelpController;
use App\Core\App;
use App\Core\Request;
use App\Core\View;

/** The employee guide follows the office settings (v1.7.3). */
final class EmployeeGuideTest extends DatabaseTestCase
{
    public function testGuideUsesTheOfficeRulesAndRendersAsPdf(): void
    {
        App::settings()->set('office_location', '31.418715, 73.079109');
        App::settings()->set('office_radius_m', '20');
        App::settings()->set('office_check', 'location');
        $facts = (new \ReflectionMethod(HelpController::class, 'facts'))->invoke(new HelpController());
        $html = View::partial('help/_content', ['g' => $facts]);
        foreach (['08:50 AM', '09:15 AM', '12:00 PM', '06:00 PM', 'within 20 m', 'Take photo', 'I\'ll be late', '12 hours', '28th'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('office Wi-Fi</b>', $html, 'location-only office: no Wi-Fi step');

        $pdf = (new HelpController())->pdf(Request::capture());
        $body = (new \ReflectionProperty($pdf, 'body'))->getValue($pdf);
        $this->assertStringStartsWith('%PDF', $body);
    }
}
