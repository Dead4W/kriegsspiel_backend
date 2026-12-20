<?php

namespace Tests\Unit;

use App\Enums\TeamEnum;
use App\Services\PlayerUnitWriteService;
use PHPUnit\Framework\TestCase;

class PlayerUnitWriteServiceTest extends TestCase
{
    private PlayerUnitWriteService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PlayerUnitWriteService();
    }

    public function test_a_player_may_raise_its_own_force(): void
    {
        $this->assertTrue($this->service->playerMayCreate(
            ['team' => 'red'],
            TeamEnum::RED,
        ));
    }

    public function test_a_player_may_not_raise_the_other_side_as_a_real_force(): void
    {
        $this->assertFalse($this->service->playerMayCreate(
            ['team' => 'blue'],
            TeamEnum::RED,
        ));
    }

    public function test_a_player_may_place_a_hypothetical_opponent(): void
    {
        $this->assertTrue($this->service->playerMayCreate(
            ['team' => 'blue', 'hypothetical' => true],
            TeamEnum::RED,
        ));
    }

    public function test_a_player_may_move_a_hypothetical_opponent_it_already_placed(): void
    {
        $stored = ['team' => 'blue', 'hypothetical' => true];

        $this->assertTrue($this->service->playerMayUpdate(
            $stored,
            ['team' => 'blue', 'pos' => ['x' => 10, 'y' => 20]],
            TeamEnum::RED,
        ));
    }

    public function test_a_player_may_not_rewrite_a_real_spotted_enemy(): void
    {
        $this->assertFalse($this->service->playerMayUpdate(
            ['team' => 'blue'],
            ['team' => 'blue', 'hypothetical' => true],
            TeamEnum::RED,
        ));
    }

    public function test_a_player_may_delete_a_hypothetical_opponent(): void
    {
        $this->assertTrue($this->service->playerMayDelete(
            ['team' => 'blue', 'hypothetical' => true],
            TeamEnum::RED,
        ));
    }

    public function test_a_player_may_not_delete_a_real_spotted_enemy(): void
    {
        $this->assertFalse($this->service->playerMayDelete(
            ['team' => 'blue'],
            TeamEnum::RED,
        ));
    }

    public function test_the_umpire_keeps_writing_both_sides(): void
    {
        $this->assertTrue($this->service->playerMayCreate(['team' => 'blue'], TeamEnum::ADMIN));
        $this->assertTrue($this->service->playerMayUpdate(['team' => 'blue'], ['team' => 'blue'], TeamEnum::ADMIN));
    }

    public function test_an_own_unit_does_not_keep_a_hypothetical_flag(): void
    {
        $normalized = $this->service->normalizeHypotheticalFlag(
            ['team' => 'red', 'hypothetical' => true],
            TeamEnum::RED,
        );

        $this->assertArrayNotHasKey('hypothetical', $normalized);
    }
}
