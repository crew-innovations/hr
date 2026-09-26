<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\AttendanceStatus as S;
use App\Services\Leave\LeaveBalanceResolver;
use PHPUnit\Framework\TestCase;

/**
 * Specification tests 5-7 plus the half-day walk-down from the spec.
 */
final class LeaveBalanceResolverTest extends TestCase
{
    public function testSpec5HalfDayLeaveFromTwoDays(): void
    {
        $r = LeaveBalanceResolver::resolve(4, [['id' => 1, 'date' => '2026-09-05', 'status' => S::HALF_DAY_LEAVE]]);
        $this->assertSame(['paid' => 1, 'unpaid' => 0], $r['records'][1]);
        $this->assertSame(3, $r['remaining']); // 1.5 days
    }

    public function testSpec6FullDayWithHalfDayBalance(): void
    {
        $r = LeaveBalanceResolver::resolve(1, [['id' => 1, 'date' => '2026-09-05', 'status' => S::LEAVE]]);
        $this->assertSame(['paid' => 1, 'unpaid' => 1], $r['records'][1]); // 0.5 paid + 0.5 unpaid
        $this->assertSame(0, $r['remaining']);
    }

    public function testSpec7FullDayWithZeroBalance(): void
    {
        $r = LeaveBalanceResolver::resolve(0, [['id' => 1, 'date' => '2026-09-05', 'status' => S::LEAVE]]);
        $this->assertSame(['paid' => 0, 'unpaid' => 2], $r['records'][1]);
    }

    public function testHalfDayLeavesWalkBalanceDownToZeroThenUnpaid(): void
    {
        $records = [];
        foreach ([3, 8, 12, 19, 25] as $i => $day) {
            $records[] = ['id' => $i + 1, 'date' => sprintf('2026-09-%02d', $day), 'status' => S::HALF_DAY_LEAVE];
        }
        $r = LeaveBalanceResolver::resolve(4, $records);
        $this->assertSame(0, $r['remaining']);
        $this->assertSame(4, $r['used']);
        $this->assertSame(['paid' => 0, 'unpaid' => 1], $r['records'][5]);
    }

    public function testHalfDayAbsentDoesNotConsumeBalance(): void
    {
        $r = LeaveBalanceResolver::resolve(4, [
            ['id' => 1, 'date' => '2026-09-02', 'status' => S::HALF_DAY_ABSENT],
            ['id' => 2, 'date' => '2026-09-03', 'status' => S::ABSENT],
        ]);
        $this->assertSame(4, $r['remaining']);
        $this->assertSame(['paid' => 0, 'unpaid' => 1], $r['records'][1]);
        $this->assertSame(['paid' => 0, 'unpaid' => 2], $r['records'][2]);
    }

    public function testUnpaidLeaveTypeNeverUsesBalance(): void
    {
        $r = LeaveBalanceResolver::resolve(4, [
            ['id' => 1, 'date' => '2026-09-02', 'status' => S::LEAVE, 'uses_balance' => 0],
        ]);
        $this->assertSame(['paid' => 0, 'unpaid' => 2], $r['records'][1]);
        $this->assertSame(4, $r['remaining']);
    }

    public function testBalanceIsConsumedChronologicallyRegardlessOfInputOrder(): void
    {
        $r = LeaveBalanceResolver::resolve(2, [
            ['id' => 2, 'date' => '2026-09-20', 'status' => S::LEAVE],
            ['id' => 1, 'date' => '2026-09-05', 'status' => S::LEAVE],
        ]);
        $this->assertSame(['paid' => 2, 'unpaid' => 0], $r['records'][1]);
        $this->assertSame(['paid' => 0, 'unpaid' => 2], $r['records'][2]);
    }

    public function testCarryForwardOpening(): void
    {
        $this->assertSame(['allocated' => 4, 'carried' => 0], LeaveBalanceResolver::opening(4, 3, false, 0));
        $this->assertSame(['allocated' => 4, 'carried' => 3], LeaveBalanceResolver::opening(4, 3, true, 0));
        $this->assertSame(['allocated' => 4, 'carried' => 2], LeaveBalanceResolver::opening(4, 3, true, 2));
    }
}
