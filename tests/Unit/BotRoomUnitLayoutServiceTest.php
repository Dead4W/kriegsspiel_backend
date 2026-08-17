<?php

namespace Tests\Unit;

use App\Services\BotRoomSetupService;
use App\Services\BotRoomUnitLayoutService;
use PHPUnit\Framework\TestCase;

class BotRoomUnitLayoutServiceTest extends TestCase
{
    public function test_a_force_is_stood_inside_its_own_rect_and_not_on_one_pixel(): void
    {
        $service = new BotRoomUnitLayoutService($this->ids());
        $rect = BotRoomSetupService::BLUE_SPAWNS[0];
        $units = $service->place($rect, 'blue', [
            'general' => 1,
            'infantry' => 6,
            'militia' => 2,
            'marine' => 1,
            'artillery' => 1,
            'cavalry' => 2,
            'gatling' => 0,
        ]);

        $this->assertCount(13, $units);
        $this->assertSame(13, count(array_unique(array_column($units, 'id'))));

        $positions = [];
        foreach ($units as $unit) {
            $this->assertTrue($this->inside($rect, $unit['pos']));
            $key = $unit['pos']['x'] . ':' . $unit['pos']['y'];
            $this->assertArrayNotHasKey($key, $positions);
            $positions[$key] = true;
        }

        $this->assertMinDistance($units, BotRoomUnitLayoutService::SPACING);
    }

    public function test_blue_puts_the_general_behind_the_line(): void
    {
        $service = new BotRoomUnitLayoutService($this->ids());
        $units = $service->place(BotRoomSetupService::BLUE_SPAWNS[0], 'blue', [
            'general' => 1,
            'infantry' => 4,
        ]);

        $infantryX = [];
        $generalX = null;
        foreach ($units as $unit) {
            if ($unit['type'] === 'infantry') {
                $infantryX[] = $unit['pos']['x'];
            }
            if ($unit['type'] === 'general') {
                $generalX = $unit['pos']['x'];
            }
        }

        $this->assertNotNull($generalX);
        $this->assertLessThan(min($infantryX), $generalX);
    }

    public function test_red_puts_the_general_behind_the_line(): void
    {
        $service = new BotRoomUnitLayoutService($this->ids());
        $units = $service->place(BotRoomSetupService::RED_SPAWNS[0], 'red', [
            'general' => 1,
            'infantry' => 4,
        ]);

        $infantryX = [];
        $generalX = null;
        foreach ($units as $unit) {
            if ($unit['type'] === 'infantry') {
                $infantryX[] = $unit['pos']['x'];
            }
            if ($unit['type'] === 'general') {
                $generalX = $unit['pos']['x'];
            }
        }

        $this->assertNotNull($generalX);
        $this->assertGreaterThan(max($infantryX), $generalX);
    }

    public function test_a_tight_rect_still_keeps_every_unit_on_its_own_point(): void
    {
        $service = new BotRoomUnitLayoutService($this->ids());
        $rect = [
            'from' => ['x' => 0.0, 'y' => 0.0],
            'to' => ['x' => 120.0, 'y' => 80.0],
        ];
        $units = $service->place($rect, 'blue', [
            'general' => 1,
            'infantry' => 8,
        ]);

        $this->assertCount(9, $units);
        $positions = [];
        foreach ($units as $unit) {
            $this->assertTrue($this->inside($rect, $unit['pos']));
            $key = $unit['pos']['x'] . ':' . $unit['pos']['y'];
            $this->assertArrayNotHasKey($key, $positions);
            $positions[$key] = true;
        }
    }

    public function test_each_essex_blue_spawn_can_hold_a_full_purse(): void
    {
        $service = new BotRoomUnitLayoutService($this->ids());
        $counts = [
            'general' => 1,
            'infantry' => 16,
            'militia' => 20,
            'marine' => 6,
            'artillery' => 4,
            'cavalry' => 8,
            'gatling' => 1,
        ];

        foreach (BotRoomSetupService::BLUE_SPAWNS as $rect) {
            $units = $service->place($rect, 'blue', $counts);
            $this->assertCount(56, $units);
            foreach ($units as $unit) {
                $this->assertTrue($this->inside($rect, $unit['pos']));
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $units
     */
    private function assertMinDistance(array $units, float $min): void
    {
        $n = count($units);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $dx = $units[$i]['pos']['x'] - $units[$j]['pos']['x'];
                $dy = $units[$i]['pos']['y'] - $units[$j]['pos']['y'];
                $this->assertGreaterThanOrEqual(
                    $min - 0.05,
                    hypot($dx, $dy)
                );
            }
        }
    }

    /**
     * @param array{from: array{x: float, y: float}, to: array{x: float, y: float}} $rect
     * @param array{x: float, y: float} $pos
     */
    private function inside(array $rect, array $pos): bool
    {
        $left = min($rect['from']['x'], $rect['to']['x']);
        $right = max($rect['from']['x'], $rect['to']['x']);
        $top = min($rect['from']['y'], $rect['to']['y']);
        $bottom = max($rect['from']['y'], $rect['to']['y']);

        return $pos['x'] >= $left
            && $pos['x'] <= $right
            && $pos['y'] >= $top
            && $pos['y'] <= $bottom;
    }

    /**
     * @return callable(): string
     */
    private function ids(): callable
    {
        $n = 0;
        return static function () use (&$n): string {
            $n++;
            return 'unit-' . $n;
        };
    }
}
