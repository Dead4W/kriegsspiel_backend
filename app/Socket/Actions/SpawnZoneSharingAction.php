<?php

namespace App\Socket\Actions;

use App\Enums\TeamEnum;
use App\Models\Room;
use App\Services\RoomOptionsService;

/**
 * While planning, a side sees what the umpire points at inside its spawn zone.
 * Anything outside of it may give away the other side, so it is cut here, on
 * the server. A side without a spawn zone sees nothing.
 */
class SpawnZoneSharingAction
{
    /**
     * @return array<int, array{from: array{x: float, y: float}, to: array{x: float, y: float}}>
     */
    public static function rects(Room $room, TeamEnum $team): array
    {
        if ($room->stage !== 'planning') {
            return [];
        }

        return app(RoomOptionsService::class)->getPlanningSpawnRectsFromPerTeamSettings($room)[$team->value] ?? [];
    }

    /**
     * @param array<string, mixed> $stroke
     * @return list<string> sides whose spawn zone holds the whole stroke
     */
    public static function paintTeams(Room $room, array $stroke): array
    {
        $coordinates = $stroke['points'] ?? null;
        if (!is_array($coordinates) || !$coordinates || count($coordinates) % 2 !== 0) {
            return [];
        }
        $points = array_map(
            fn (array $pair) => ['x' => $pair[0], 'y' => $pair[1]],
            array_chunk($coordinates, 2),
        );

        $teams = [];
        foreach ([TeamEnum::RED, TeamEnum::BLUE] as $team) {
            if (self::areInside($points, self::rects($room, $team))) {
                $teams[] = $team->value;
            }
        }

        return $teams;
    }

    /**
     * @param array<string, mixed> $cursor
     * @return array<string, mixed> only the part of the way inside the zone;
     *                              hiddenAt is when the cursor leaves it
     */
    public static function cutCursor(array $cursor, array $rects): array
    {
        $frames = [];
        $hiddenAt = 0;
        foreach (is_array($cursor['frames'] ?? null) ? $cursor['frames'] : [] as $frame) {
            if (self::isInside($frame['pos'] ?? null, $rects)) {
                $frames[] = $frame;
                $hiddenAt = null;
            } else {
                $hiddenAt ??= $frame['t'] ?? 0;
            }
        }

        $cursor['frames'] = $frames;
        unset($cursor['pos'], $cursor['hiddenAt']);
        if ($frames) {
            $cursor['pos'] = $frames[0]['pos'];
        }
        if ($hiddenAt !== null) {
            $cursor['hiddenAt'] = $hiddenAt;
        }

        return $cursor;
    }

    /**
     * @param array<string, mixed> $ruler
     * @return array<string, mixed> a recall of the ruler when a point is outside
     */
    public static function cutRuler(array $ruler, array $rects): array
    {
        $isRemoved = isset($ruler['removedAt']);
        if (!$isRemoved && !self::areInside($ruler['points'], $rects)) {
            $ruler['points'] = [];
            $ruler['addedAt'] = [];
            $ruler['removedAt'] = 0;
            $isRemoved = true;
        }

        $path = is_array($ruler['path'] ?? null) ? $ruler['path'] : [];
        $end = array_map(fn ($frame) => $frame['pos'] ?? null, $path);
        if (isset($ruler['preview'])) {
            $end[] = $ruler['preview'];
        }
        // The loose end follows the cursor and is hidden together with it.
        if ($isRemoved || !self::areInside($end, $rects)) {
            $ruler['preview'] = null;
            $ruler['path'] = [];
        }

        return $ruler;
    }

    /**
     * @param array<string, mixed> $selection
     * @return array<string, mixed> only the side's own units, which stand in its
     *                              zone while planning, and a frame wholly inside
     */
    public static function cutSelection(array $selection, array $rects, TeamEnum $team): array
    {
        $ownUnits = $selection['units'][$team->value] ?? null;
        $selection['units'] = is_array($ownUnits) ? [$team->value => $ownUnits] : [];

        $frame = $selection['frame'] ?? null;
        $points = is_array($frame) ? [
            $frame['from'] ?? null,
            $frame['to'] ?? null,
            ...array_map(
                fn ($step) => $step['pos'] ?? null,
                is_array($frame['path'] ?? null) ? array_values($frame['path']) : [],
            ),
        ] : [null];
        if (!self::areInside($points, $rects)) {
            $selection['frame'] = null;
        }

        return $selection;
    }

    private static function areInside(array $points, array $rects): bool
    {
        foreach ($points as $point) {
            if (!self::isInside($point, $rects)) {
                return false;
            }
        }

        return $rects !== [];
    }

    private static function isInside(mixed $point, array $rects): bool
    {
        if (!is_array($point) || !is_numeric($point['x'] ?? null) || !is_numeric($point['y'] ?? null)) {
            return false;
        }
        foreach ($rects as $rect) {
            if (
                $point['x'] >= $rect['from']['x']
                && $point['x'] <= $rect['to']['x']
                && $point['y'] >= $rect['from']['y']
                && $point['y'] <= $rect['to']['y']
            ) {
                return true;
            }
        }

        return false;
    }
}
