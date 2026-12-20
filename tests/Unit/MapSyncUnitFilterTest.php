<?php

namespace Tests\Unit;

use App\Services\RoomMapItemsService;
use PHPUnit\Framework\TestCase;

class MapSyncUnitFilterTest extends TestCase
{
    public function test_a_map_transfer_keeps_that_sides_own_unit(): void
    {
        $this->assertTrue(RoomMapItemsService::isCopyableTeamUnit(
            ['team' => 'red', 'type' => 'infantry', 'roomMapUserId' => 7],
            7,
            'red',
        ));
    }

    public function test_a_map_transfer_leaves_the_other_side_behind(): void
    {
        $this->assertFalse(RoomMapItemsService::isCopyableTeamUnit(
            ['team' => 'blue', 'type' => 'infantry', 'roomMapUserId' => 7],
            7,
            'red',
        ));
    }

    public function test_a_map_transfer_leaves_an_opponent_marker_behind(): void
    {
        $this->assertFalse(RoomMapItemsService::isCopyableTeamUnit(
            ['team' => 'blue', 'type' => 'infantry', 'roomMapUserId' => 7, 'hypothetical' => true],
            7,
            'red',
        ));
    }

    public function test_a_map_transfer_leaves_another_players_unit_behind(): void
    {
        $this->assertFalse(RoomMapItemsService::isCopyableTeamUnit(
            ['team' => 'red', 'type' => 'infantry', 'roomMapUserId' => 8],
            7,
            'red',
        ));
    }
}
