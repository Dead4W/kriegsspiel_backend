<?php

namespace Tests\Unit;

use App\Services\RoomUnitLimitsService;
use PHPUnit\Framework\TestCase;

class RoomUnitLimitsServiceTest extends TestCase
{
    public function test_a_force_inside_the_allowance_may_start_the_war(): void
    {
        $violations = RoomUnitLimitsService::violationsFromUsage(
            ['red' => ['infantry' => 3], 'blue' => ['infantry' => 2]],
            ['red' => ['infantry' => 3], 'blue' => ['infantry' => 1]],
        );

        $this->assertSame([], $violations);
    }

    public function test_a_force_over_the_allowance_is_reported(): void
    {
        $violations = RoomUnitLimitsService::violationsFromUsage(
            ['red' => ['infantry' => 2], 'blue' => []],
            ['red' => ['infantry' => 3], 'blue' => []],
        );

        $this->assertSame(['red infantry: 3 placed, limit 2'], $violations);
    }

    public function test_a_forbidden_type_still_on_the_board_is_reported(): void
    {
        $violations = RoomUnitLimitsService::violationsFromUsage(
            ['red' => ['militia' => null], 'blue' => []],
            ['red' => ['militia' => 1], 'blue' => []],
        );

        $this->assertSame(['red militia: 1 placed, none allowed'], $violations);
    }
}
