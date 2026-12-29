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

    public function test_an_automated_account_may_raise_a_scripted_unit(): void
    {
        $unit = ['team' => 'red', 'scripted' => true];

        $this->assertTrue($this->service->normalizeScriptedFlag($unit, TeamEnum::RED, true)['scripted']);
        $this->assertArrayNotHasKey(
            'scripted',
            $this->service->normalizeScriptedFlag($unit, TeamEnum::RED, false),
        );
    }

    public function test_only_a_side_raising_its_own_force_may_ask_for_the_scripted_flag(): void
    {
        $theirs = ['team' => 'blue', 'scripted' => true, 'hypothetical' => true];

        $this->assertArrayNotHasKey('scripted', $this->service->normalizeScriptedFlag($theirs, TeamEnum::RED, true));
        $this->assertArrayNotHasKey('scripted', $this->service->normalizeScriptedFlag(
            ['team' => 'red', 'scripted' => true],
            TeamEnum::ADMIN,
            true,
        ));
    }

    public function test_the_scripted_flag_does_not_change_after_the_unit_is_raised(): void
    {
        $lost = $this->service->normalizeScriptedFlag(['team' => 'red'], TeamEnum::ADMIN, false, ['scripted' => true]);
        $this->assertTrue($lost['scripted']);

        $gained = $this->service->normalizeScriptedFlag(
            ['team' => 'red', 'scripted' => true, 'contactScript' => ['script' => 'hold']],
            TeamEnum::RED,
            true,
            ['team' => 'red'],
        );
        $this->assertArrayNotHasKey('scripted', $gained);
        $this->assertArrayNotHasKey('contactScript', $gained);
    }

    public function test_the_umpire_goes_on_saving_what_a_scripted_unit_is_doing(): void
    {
        $saved = $this->service->normalizeScriptedFlag(
            ['team' => 'red', 'scripted' => true, 'contactScript' => ['script' => 'hold']],
            TeamEnum::ADMIN,
            false,
            ['scripted' => true],
        );

        $this->assertSame(['script' => 'hold'], $saved['contactScript']);
    }
}
