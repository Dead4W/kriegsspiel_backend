<?php

namespace App\Services;

/**
 * Builds a mirrored force list for a bot room from a random firepower purse.
 *
 * General is always present and free. Gatling is a rare 20% requisition.
 * The rest of the purse is spent through a random doctrine so the mix
 * stays a recognisable army rather than a pile of the cheapest unit.
 */
class BotRoomForceAllocator
{
    public const COST_INFANTRY = 1.0;
    public const COST_MILITIA = 0.5;
    public const COST_MARINE = 2.0;
    public const COST_ARTILLERY = 1.5;
    public const COST_CAVALRY = 1.2;
    public const COST_GATLING = 15.0;

    public const GATLING_CHANCE = 0.20;

    public const MIN_BUDGET = 18.0;
    public const MAX_BUDGET = 38.0;

    public const COSTS = [
        'infantry' => self::COST_INFANTRY,
        'militia' => self::COST_MILITIA,
        'marine' => self::COST_MARINE,
        'artillery' => self::COST_ARTILLERY,
        'cavalry' => self::COST_CAVALRY,
        'gatling' => self::COST_GATLING,
    ];

    private const CAPS = [
        'infantry' => 16,
        'militia' => 20,
        'marine' => 6,
        'artillery' => 4,
        'cavalry' => 8,
        'gatling' => 1,
    ];

    private const DOCTRINES = [
        'line' => [
            'infantry' => 5.0,
            'militia' => 2.0,
            'cavalry' => 1.0,
            'artillery' => 1.0,
            'marine' => 0.5,
        ],
        'levy' => [
            'militia' => 6.0,
            'infantry' => 2.0,
            'cavalry' => 1.0,
            'artillery' => 0.5,
            'marine' => 0.2,
        ],
        'horse' => [
            'cavalry' => 4.0,
            'infantry' => 3.0,
            'militia' => 1.0,
            'artillery' => 0.8,
            'marine' => 0.3,
        ],
        'guns' => [
            'artillery' => 3.0,
            'infantry' => 4.0,
            'militia' => 1.0,
            'cavalry' => 1.0,
            'marine' => 0.5,
        ],
        'elite' => [
            'marine' => 3.0,
            'infantry' => 3.0,
            'artillery' => 1.2,
            'cavalry' => 1.0,
            'militia' => 0.5,
        ],
    ];

    /** @var callable(): float */
    private $unitRandom;

    /**
     * @param callable(): float|null $unitRandom returns a number in [0, 1)
     */
    public function __construct(?callable $unitRandom = null)
    {
        $this->unitRandom = $unitRandom ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
    }

    /**
     * @return array{
     *     general: int,
     *     infantry: int,
     *     militia: int,
     *     marine: int,
     *     artillery: int,
     *     cavalry: int,
     *     gatling: int
     * }
     */
    public function allocate(): array
    {
        $counts = [
            'general' => 1,
            'infantry' => 0,
            'militia' => 0,
            'marine' => 0,
            'artillery' => 0,
            'cavalry' => 0,
            'gatling' => 0,
        ];

        $budget = $this->rollBudget();

        // A thin infantry line is reserved first so a gun-heavy roll cannot
        // leave a side with nothing that can hold ground.
        $coreInfantry = 3;
        $budget -= $coreInfantry * self::COST_INFANTRY;
        $counts['infantry'] = $coreInfantry;

        if ($this->random() < self::GATLING_CHANCE && $budget >= self::COST_GATLING) {
            $counts['gatling'] = 1;
            $budget -= self::COST_GATLING;
        }

        $weights = $this->rollDoctrineWeights();
        $this->spendBudget($counts, $budget, $weights);

        return $counts;
    }

    public function spentFirepower(array $counts): float
    {
        $spent = 0.0;
        foreach (self::COSTS as $type => $cost) {
            $spent += $cost * (int) ($counts[$type] ?? 0);
        }

        return $spent;
    }

    private function rollBudget(): float
    {
        $roll = $this->random();
        if ($roll < 0.30) {
            return $this->randomBetween(self::MIN_BUDGET, 22.0);
        }
        if ($roll < 0.80) {
            return $this->randomBetween(22.0, 30.0);
        }

        return $this->randomBetween(30.0, self::MAX_BUDGET);
    }

    /**
     * @return array<string, float>
     */
    private function rollDoctrineWeights(): array
    {
        $names = array_keys(self::DOCTRINES);
        $doctrine = self::DOCTRINES[$names[$this->randomInt(0, count($names) - 1)]];

        $weights = [];
        foreach ($doctrine as $type => $weight) {
            $noise = 0.7 + $this->random() * 0.6;
            $weights[$type] = max(0.05, $weight * $noise);
        }

        return $weights;
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, float> $weights
     */
    private function spendBudget(array &$counts, float $budget, array $weights): void
    {
        $guard = 0;
        while ($budget + 1e-9 >= self::COST_MILITIA && $guard < 80) {
            $guard++;
            $affordable = [];
            foreach ($weights as $type => $weight) {
                $cost = self::COSTS[$type];
                $used = $counts[$type] ?? 0;
                $cap = self::CAPS[$type];
                if ($used >= $cap || $cost > $budget + 1e-9) {
                    continue;
                }
                $affordable[$type] = $weight;
            }

            if (!$affordable) {
                break;
            }

            $type = $this->pickWeighted($affordable);
            $counts[$type]++;
            $budget -= self::COSTS[$type];
        }
    }

    /**
     * @param array<string, float> $weights
     */
    private function pickWeighted(array $weights): string
    {
        $total = array_sum($weights);
        $ticket = $this->random() * $total;
        $running = 0.0;
        $lastType = array_key_last($weights);
        foreach ($weights as $type => $weight) {
            $running += $weight;
            if ($ticket < $running) {
                return $type;
            }
        }

        return (string) $lastType;
    }

    private function random(): float
    {
        $value = (float) ($this->unitRandom)();
        if ($value < 0.0) {
            return 0.0;
        }
        if ($value >= 1.0) {
            return 0.999999;
        }

        return $value;
    }

    private function randomBetween(float $min, float $max): float
    {
        return $min + $this->random() * ($max - $min);
    }

    private function randomInt(int $min, int $max): int
    {
        return $min + (int) floor($this->random() * ($max - $min + 1));
    }
}
