<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\FaceMatcher;
use App\Support\IpMatcher;
use PHPUnit\Framework\TestCase;

final class MatchersTest extends TestCase
{
    public function testIpMatching(): void
    {
        $list = IpMatcher::parseList("203.0.113.25\n198.51.100.0/24, 2001:db8::/32 junk");
        $this->assertSame(['203.0.113.25', '198.51.100.0/24', '2001:db8::/32'], $list);
        $this->assertTrue(IpMatcher::matches('203.0.113.25', $list));
        $this->assertTrue(IpMatcher::matches('198.51.100.77', $list));
        $this->assertTrue(IpMatcher::matches('2001:db8:1::5', $list));
        $this->assertFalse(IpMatcher::matches('203.0.113.26', $list));
        $this->assertFalse(IpMatcher::matches('198.51.101.1', $list));
        $this->assertFalse(IpMatcher::matches('not-an-ip', $list));
        $this->assertTrue(IpMatcher::matches('10.1.2.3', ['10.0.0.0/8']));
        $this->assertFalse(IpMatcher::isValidEntry('10.0.0.0/33'));
    }

    public function testFaceDistance(): void
    {
        $a = array_map(fn ($i) => sin($i) * 0.1, range(0, 127));
        $b = array_map(fn ($v) => $v + 0.01, $a);
        $this->assertEqualsWithDelta(0.1131, FaceMatcher::distance(FaceMatcher::parse($a), FaceMatcher::parse($b)), 0.001);
        $this->assertSame(0.0, FaceMatcher::distance(FaceMatcher::parse(json_encode($a)), FaceMatcher::parse($a)));
    }

    public function testRejectsInvalidDescriptors(): void
    {
        foreach ([null, [], array_fill(0, 127, 0.1), array_fill(0, 128, 0.0), array_merge(array_fill(0, 127, 0.1), ['x']), array_merge(array_fill(0, 127, 0.1), [99])] as $bad) {
            try {
                FaceMatcher::parse($bad);
                $this->fail('Accepted invalid descriptor');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
