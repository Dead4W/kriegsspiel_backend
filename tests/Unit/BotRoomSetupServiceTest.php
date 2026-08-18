<?php

namespace Tests\Unit;

use App\Services\BotRoomForceAllocator;
use App\Services\BotRoomSetupService;
use App\Services\RoomOptionsService;
use PHPUnit\Framework\TestCase;

class BotRoomSetupServiceTest extends TestCase
{
    public function test_essex_is_laid_out_with_the_required_rules_on(): void
    {
        $service = new BotRoomSetupService(
            new BotRoomForceAllocator($this->constant(0.4)),
            $this->constant(0.0)
        );

        $options = $service->buildOptions(
            "Welcome to the player and umpire bot test.\nYour objective is to destroy the enemy force."
        );

        $this->assertTrue($options['generalVisionUpdate']);
        $this->assertTrue($options['timeModifiers']);
        $this->assertTrue($options['weatherModifiers']);
        $this->assertTrue($options['autoStatsUpdate']);
        $this->assertTrue($options['fatigue']);
        $this->assertFalse($options['isPlayerRoomMap']);
        $this->assertSame(BotRoomSetupService::ESSEX_MAP_URL, $options['mapUrl']);
        $this->assertSame(BotRoomSetupService::ESSEX_HEIGHT_MAP_URL, $options['heightMapUrl']);
        $this->assertSame(5.38, $options['metersPerPixel']);
        $this->assertSame(
            BotRoomSetupService::DEFAULT_PUBLIC_ASSET_ORIGIN . '/assets/default_map_objects.png',
            $options['objectMapUrl']
        );
        $this->assertSame(
            BotRoomSetupService::DEFAULT_PUBLIC_ASSET_ORIGIN . '/assets/default_map_objects_meta.json',
            $options['objectMapMetaUrl']
        );
        $this->assertSame(
            [BotRoomSetupService::ACTIVE_ZONE],
            $options[RoomOptionsService::KEY_ACTIVE_ZONES]
        );
        $this->assertSame(
            [BotRoomSetupService::ACTIVE_ZONE],
            $options[RoomOptionsService::KEY_PARAMS][RoomOptionsService::KEY_ACTIVE_ZONES]
        );
    }

    public function test_both_sides_draw_the_same_allowance_and_the_same_briefing(): void
    {
        $service = new BotRoomSetupService(
            new BotRoomForceAllocator($this->constant(0.4)),
            $this->constant(0.25)
        );
        $briefing = 'Hold the ridge.';
        $options = $service->buildOptions($briefing);

        $this->assertSame(
            $options[RoomOptionsService::KEY_TEAM_UNIT_LIMITS]['red'],
            $options[RoomOptionsService::KEY_TEAM_UNIT_LIMITS]['blue']
        );
        $this->assertSame(1, $options[RoomOptionsService::KEY_TEAM_UNIT_LIMITS]['blue']['general']);
        $this->assertSame($briefing, $options[RoomOptionsService::KEY_TEAM_BRIEFING]['red']);
        $this->assertSame($briefing, $options[RoomOptionsService::KEY_TEAM_BRIEFING]['blue']);
        $this->assertSame($briefing, $options[RoomOptionsService::KEY_PER_TEAM_SETTINGS]['red']['briefing']);
        $this->assertSame($briefing, $options[RoomOptionsService::KEY_PER_TEAM_SETTINGS]['blue']['briefing']);
    }

    public function test_each_side_is_given_one_of_its_own_spawn_rects(): void
    {
        $service = new BotRoomSetupService(
            new BotRoomForceAllocator($this->constant(0.4)),
            $this->constant(0.0)
        );
        $options = $service->buildOptions('x');

        $this->assertSame(
            [BotRoomSetupService::BLUE_SPAWNS[0]],
            $options[RoomOptionsService::KEY_PER_TEAM_SETTINGS]['blue']['spawns']
        );
        $this->assertSame(
            [BotRoomSetupService::RED_SPAWNS[0]],
            $options[RoomOptionsService::KEY_PER_TEAM_SETTINGS]['red']['spawns']
        );
    }

    public function test_a_blank_briefing_falls_back_to_the_stock_orders(): void
    {
        $service = new BotRoomSetupService();
        $this->assertSame(BotRoomSetupService::DEFAULT_BRIEFING, $service->normalizeBriefing('   '));
    }

    public function test_a_bad_origin_is_not_written_into_the_map_urls(): void
    {
        $service = new BotRoomSetupService();
        $this->assertSame(
            BotRoomSetupService::DEFAULT_PUBLIC_ASSET_ORIGIN,
            $service->normalizeOrigin('javascript:alert(1)')
        );
        $this->assertSame(
            BotRoomSetupService::DEFAULT_PUBLIC_ASSET_ORIGIN,
            $service->normalizeOrigin('')
        );
        $this->assertSame(
            'https://game.example/kriegsspiel_frontend/public',
            $service->normalizeOrigin('https://game.example/kriegsspiel_frontend/public/')
        );
    }

    /**
     * @return callable(): float
     */
    private function constant(float $value): callable
    {
        return static fn (): float => $value;
    }
}
