<?php

namespace Tests\Unit;

use App\Services\BotRoomForceAllocator;
use PHPUnit\Framework\TestCase;

class BotRoomForceAllocatorTest extends TestCase
{
    public function test_a_force_always_has_one_general_and_every_type_named(): void
    {
        $allocator = new BotRoomForceAllocator($this->sequence([
            0.5, 0.5, 0.5, 0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7,
            0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8, 0.9, 0.15,
            0.25, 0.35, 0.45, 0.55, 0.65, 0.75, 0.85, 0.05,
        ]));

        $force = $allocator->allocate();

        $this->assertSame(1, $force['general']);
        $this->assertSame(
            ['general', 'infantry', 'militia', 'marine', 'artillery', 'cavalry', 'gatling'],
            array_keys($force)
        );
        $this->assertGreaterThanOrEqual(3, $force['infantry']);
        $this->assertContains($force['gatling'], [0, 1]);
    }

    public function test_a_low_roll_leaves_the_gatling_in_the_armoury(): void
    {
        $allocator = new BotRoomForceAllocator($this->sequence([
            0.4, 0.5, 0.99, 0.0, 0.2, 0.2, 0.2, 0.2, 0.2,
            0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1,
            0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1,
        ]));

        $this->assertSame(0, $allocator->allocate()['gatling']);
    }

    public function test_a_high_roll_can_requisition_a_single_gatling(): void
    {
        $allocator = new BotRoomForceAllocator($this->sequence([
            0.9, 0.8, 0.05, 0.0, 0.2, 0.2, 0.2, 0.2, 0.2,
            0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1,
            0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1,
        ]));

        $force = $allocator->allocate();
        $this->assertSame(1, $force['gatling']);
        $this->assertLessThanOrEqual(
            BotRoomForceAllocator::MAX_BUDGET + 1e-6,
            $allocator->spentFirepower($force)
        );
    }

    public function test_the_purse_is_not_overdrawn(): void
    {
        $allocator = new BotRoomForceAllocator();

        for ($i = 0; $i < 40; $i++) {
            $force = $allocator->allocate();
            $this->assertSame(1, $force['general']);
            $this->assertContains($force['gatling'], [0, 1]);
            $this->assertGreaterThanOrEqual(3, $force['infantry']);
            $this->assertLessThanOrEqual(
                BotRoomForceAllocator::MAX_BUDGET + BotRoomForceAllocator::COST_INFANTRY * 3 + 1e-6,
                $allocator->spentFirepower($force)
            );
        }
    }

    /**
     * @param list<float> $values
     * @return callable(): float
     */
    private function sequence(array $values): callable
    {
        $index = 0;
        return static function () use (&$index, $values): float {
            $value = $values[$index] ?? 0.5;
            $index++;
            return $value;
        };
    }
}
