<?php

namespace App\Services;

use App\Enums\TeamEnum;

/**
 * Stands a force inside a spawn rect as a shallow block facing the enemy.
 *
 * Spacing is 50px when the rect can hold the whole list. If it cannot, the
 * gap shrinks just enough that every unit still sits inside the rect and on
 * its own point.
 */
class BotRoomUnitLayoutService
{
    public const SPACING = 50.0;

    /** @var list<list<string>> front rank first */
    private const RANKS = [
        ['infantry', 'militia', 'marine'],
        ['cavalry'],
        ['artillery', 'gatling'],
        ['general'],
    ];

    private const TITLES = [
        'general' => 'General',
        'infantry' => 'Infantry',
        'militia' => 'Militia',
        'marine' => 'Marines',
        'artillery' => 'Artillery',
        'cavalry' => 'Cavalry',
        'gatling' => 'Gatling',
    ];

    /** @var callable(): string */
    private $uuidFactory;

    /**
     * @param callable(): string|null $uuidFactory
     */
    public function __construct(?callable $uuidFactory = null)
    {
        $this->uuidFactory = $uuidFactory ?? static fn (): string => (string) \Illuminate\Support\Str::uuid();
    }

    /**
     * @param array{from: array{x: float, y: float}, to: array{x: float, y: float}} $rect
     * @param array<string, int> $counts
     * @return list<array<string, mixed>>
     */
    public function place(array $rect, string $team, array $counts, ?int $roomMapUserId = null): array
    {
        $ranks = $this->expandRanks($counts);
        $count = array_sum(array_map('count', $ranks));
        if ($count === 0) {
            return [];
        }

        $box = $this->normalizeRect($rect);
        $points = $this->gridPoints($box, $team, $ranks);
        $serial = [];
        $units = [];
        $pointIndex = 0;

        foreach ($ranks as $rankTypes) {
            foreach ($rankTypes as $type) {
                $serial[$type] = ($serial[$type] ?? 0) + 1;
                $point = $points[$pointIndex];
                $pointIndex++;
                $units[] = [
                    'id' => ($this->uuidFactory)(),
                    'type' => $type,
                    'team' => $team,
                    'pos' => [
                        'x' => round($point['x'], 2),
                        'y' => round($point['y'], 2),
                    ],
                    'label' => (self::TITLES[$type] ?? ucfirst($type)) . ' ' . $serial[$type],
                    'angle' => $team === TeamEnum::RED->value ? (3 * M_PI / 2) : (M_PI / 2),
                    'formation' => $type === 'cavalry' ? 'onHorse' : 'default',
                    'roomMapUserId' => $roomMapUserId,
                ];
            }
        }

        return $units;
    }

    /**
     * @param array<string, int> $counts
     * @return list<list<string>>
     */
    private function expandRanks(array $counts): array
    {
        $ranks = [];
        foreach (self::RANKS as $rank) {
            $types = [];
            foreach ($rank as $type) {
                $n = max(0, (int) ($counts[$type] ?? 0));
                for ($i = 0; $i < $n; $i++) {
                    $types[] = $type;
                }
            }
            if ($types) {
                $ranks[] = $types;
            }
        }

        return $ranks;
    }

    /**
     * @param array{left: float, right: float, top: float, bottom: float} $box
     * @param list<list<string>> $ranks
     * @return list<array{x: float, y: float}>
     */
    private function gridPoints(array $box, string $team, array $ranks): array
    {
        $count = array_sum(array_map('count', $ranks));
        $width = $box['right'] - $box['left'];
        $height = $box['bottom'] - $box['top'];
        $spacing = $this->spacingFor($width, $height, $count);

        $maxAlongFront = max(1, (int) floor($height / $spacing));
        $depthRows = 0;
        foreach ($ranks as $rankTypes) {
            $depthRows += (int) ceil(count($rankTypes) / $maxAlongFront);
        }
        $depthRows = max(1, $depthRows);

        $widest = 1;
        foreach ($ranks as $rankTypes) {
            $widest = max($widest, min($maxAlongFront, count($rankTypes)));
        }

        $formationHeight = ($widest - 1) * $spacing;
        $formationWidth = ($depthRows - 1) * $spacing;
        $centerY = $box['top'] + $height / 2;

        $facesEast = $team !== TeamEnum::RED->value;
        $rearX = $box['left'] + ($width - $formationWidth) / 2;
        $frontX = $rearX + $formationWidth;

        $points = [];
        $depth = 0;
        foreach ($ranks as $rankTypes) {
            $remaining = count($rankTypes);
            while ($remaining > 0) {
                $lineWidth = min($maxAlongFront, $remaining);
                $startY = $centerY - (($lineWidth - 1) * $spacing) / 2;
                $x = $facesEast
                    ? $frontX - $depth * $spacing
                    : $rearX + $depth * $spacing;
                for ($slot = 0; $slot < $lineWidth; $slot++) {
                    $points[] = [
                        'x' => $this->clamp($x, $box['left'], $box['right']),
                        'y' => $this->clamp($startY + $slot * $spacing, $box['top'], $box['bottom']),
                    ];
                }
                $remaining -= $lineWidth;
                $depth++;
            }
        }

        return $points;
    }

    private function spacingFor(float $width, float $height, int $count): float
    {
        $preferred = self::SPACING;
        $cols = max(1, (int) floor($width / $preferred));
        $rows = max(1, (int) floor($height / $preferred));
        if ($count <= $cols * $rows) {
            return $preferred;
        }

        $alongFront = max(1, $rows);
        $ranks = (int) ceil($count / $alongFront);
        $spacingX = $ranks > 1 ? $width / $ranks : $width;
        $spacingY = $alongFront > 1 ? $height / $alongFront : $height;

        return max(1.0, min($spacingX, $spacingY, $preferred));
    }

    /**
     * @param array{from: array{x: float, y: float}, to: array{x: float, y: float}} $rect
     * @return array{left: float, right: float, top: float, bottom: float}
     */
    private function normalizeRect(array $rect): array
    {
        $fromX = (float) $rect['from']['x'];
        $fromY = (float) $rect['from']['y'];
        $toX = (float) $rect['to']['x'];
        $toY = (float) $rect['to']['y'];

        return [
            'left' => min($fromX, $toX),
            'right' => max($fromX, $toX),
            'top' => min($fromY, $toY),
            'bottom' => max($fromY, $toY),
        ];
    }

    private function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }
}
