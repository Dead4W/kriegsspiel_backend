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

    public function test_a_force_inside_its_points_may_start_the_war(): void
    {
        $violations = RoomUnitLimitsService::pointViolationsFromUsage(
            ['infantry' => 10, 'marine' => 20],
            ['red' => 40, 'blue' => 0],
            ['red' => ['infantry' => 2, 'marine' => 1], 'blue' => []],
        );

        $this->assertSame([], $violations);
    }

    public function test_a_force_past_its_points_is_reported(): void
    {
        $violations = RoomUnitLimitsService::pointViolationsFromUsage(
            ['infantry' => 10],
            ['red' => 25, 'blue' => 100],
            ['red' => ['infantry' => 3], 'blue' => ['infantry' => 3]],
        );

        $this->assertSame(['red points: 30 spent, budget 25'], $violations);
    }

    public function test_a_general_spends_no_points(): void
    {
        $spent = RoomUnitLimitsService::spentPoints(
            ['general' => 500, 'infantry' => 10],
            ['general' => 1, 'infantry' => 2],
        );

        $this->assertSame(20, $spent);
    }
}
