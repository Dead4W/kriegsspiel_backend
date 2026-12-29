<?php

namespace App\Services;

use App\Enums\TeamEnum;
use App\Models\Room;
use App\Models\RoomMap;
use App\Models\RoomMapItem;
use App\Services\RoomMapItemsService;

class RoomUnitLimitsService
{
    /** Held to its own limit in every mode, and never paid for with points. */
    public const GENERAL_TYPE = 'general';

    public function canSpawnUnit(Room $room, array $unitData): bool
    {
        $team = (string) ($unitData['team'] ?? '');
        if (!in_array($team, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)) {
            return true;
        }

        // A marker for the other side is not part of the force, so it spends
        // nobody's allowance and is not held to that side's spawn rects.
        if (($unitData['hypothetical'] ?? false) === true) {
            return true;
        }

        if ($room->stage === 'planning') {
            /** @var RoomOptionsService $roomOptionsService */
            $roomOptionsService = app(RoomOptionsService::class);
            if (!$roomOptionsService->isPlanningSpawnPointAllowed($room, $team, $unitData['pos'] ?? null)) {
                return false;
            }
        }

        $unitType = (string) ($unitData['type'] ?? '');
        if ($unitType === '') {
            return true;
        }

        $teamLimits = $this->getTeamUnitLimits($room)[$team] ?? [];
        $hasLimit = array_key_exists($unitType, $teamLimits);
        $limit = $teamLimits[$unitType] ?? null;
        if ($hasLimit && (!is_int($limit) || $limit <= 0)) {
            return false;
        }

        $costs = $this->getPlanningCosts($room);
        $cost = $costs[$unitType] ?? 0;
        if (!$hasLimit && $cost <= 0) {
            return true;
        }

        $teamUsage = $this->getUsageByTeamAndType($room)[$team] ?? [];
        if ($hasLimit && ($teamUsage[$unitType] ?? 0) + 1 > $limit) {
            return false;
        }
        if ($cost <= 0) {
            return true;
        }

        /** @var RoomOptionsService $roomOptionsService */
        $roomOptionsService = app(RoomOptionsService::class);
        $points = $roomOptionsService->getTeamUnitPoints($room)[$team];

        return self::spentPoints($costs, $teamUsage) + $cost <= $points;
    }

    /**
     * @param array<string, int> $costs
     * @param array<string, int> $teamUsage
     */
    public static function spentPoints(array $costs, array $teamUsage): int
    {
        $spent = 0;
        foreach ($teamUsage as $unitType => $used) {
            if ($unitType === self::GENERAL_TYPE) {
                continue;
            }
            $spent += ($costs[$unitType] ?? 0) * $used;
        }

        return $spent;
    }

    /**
     * @param array<string, int> $costs
     * @param array{red?: int, blue?: int} $points
     * @param array{red?: array<string, int>, blue?: array<string, int>} $usage
     * @return list<string>
     */
    public static function pointViolationsFromUsage(array $costs, array $points, array $usage): array
    {
        $violations = [];
        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            $spent = self::spentPoints($costs, $usage[$team] ?? []);
            $budget = $points[$team] ?? 0;
            if ($spent > $budget) {
                $violations[] = "{$team} points: {$spent} spent, budget {$budget}";
            }
        }

        return $violations;
    }

    /**
     * What each type costs right now. The purse is spent while planning; a unit
     * raised after that is a reinforcement, held only to its type limit.
     *
     * @return array<string, int>
     */
    private function getPlanningCosts(Room $room): array
    {
        /** @var RoomOptionsService $roomOptionsService */
        $roomOptionsService = app(RoomOptionsService::class);
        if ($room->stage !== 'planning' || !$roomOptionsService->isUnitShopEnabled($room)) {
            return [];
        }

        return $roomOptionsService->getUnitCosts($room);
    }

    /**
     * Whether every side is inside its allowance.
     *
     * Spawn already refuses a unit past the limit, but the allowance can be
     * lowered afterwards, and a board can pick up extra units by other paths.
     * War must not start on a force the room no longer allows.
     *
     * @return list<string>
     */
    public function findLimitViolations(Room $room): array
    {
        /** @var RoomOptionsService $roomOptionsService */
        $roomOptionsService = app(RoomOptionsService::class);
        $usage = $this->getUsageByTeamAndType($room);

        return array_merge(
            self::violationsFromUsage($this->getTeamUnitLimits($room), $usage),
            self::pointViolationsFromUsage(
                $this->getPlanningCosts($room),
                $roomOptionsService->getTeamUnitPoints($room),
                $usage,
            ),
        );
    }

    /**
     * @param array{red?: array<string, int|null>, blue?: array<string, int|null>} $limits
     * @param array{red?: array<string, int>, blue?: array<string, int>} $usage
     * @return list<string>
     */
    public static function violationsFromUsage(array $limits, array $usage): array
    {
        $violations = [];

        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            foreach ($limits[$team] ?? [] as $unitType => $limit) {
                $used = (int) ($usage[$team][$unitType] ?? 0);
                if ($used <= 0) {
                    continue;
                }
                if (!is_int($limit) || $limit <= 0) {
                    $violations[] = "{$team} {$unitType}: {$used} placed, none allowed";
                    continue;
                }
                if ($used > $limit) {
                    $violations[] = "{$team} {$unitType}: {$used} placed, limit {$limit}";
                }
            }
        }

        return $violations;
    }

    public function warStartLimitError(Room $room): ?string
    {
        $violations = $this->findLimitViolations($room);
        if (!$violations) {
            return null;
        }

        return 'Cannot start war: unit limits exceeded. ' . implode('; ', $violations);
    }

    public function buildUsagePayload(Room $room): array
    {
        $limits = $this->getTeamUnitLimits($room);
        $usage = $this->getUsageByTeamAndType($room);

        $payload = [
            TeamEnum::RED->value => [],
            TeamEnum::BLUE->value => [],
        ];
        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            $allTypes = array_unique(array_merge(
                array_keys($limits[$team] ?? []),
                array_keys($usage[$team] ?? []),
            ));
            foreach ($allTypes as $unitType) {
                $payload[$team][$unitType] = [
                    'used' => (int) ($usage[$team][$unitType] ?? 0),
                    'limit' => $limits[$team][$unitType] ?? null,
                ];
            }
        }

        return $payload;
    }

    /**
     * @return array{red: array<string, int|null>, blue: array<string, int|null>}
     */
    private function getTeamUnitLimits(Room $room): array
    {
        /** @var RoomOptionsService $roomOptionsService */
        $roomOptionsService = app(RoomOptionsService::class);
        return $roomOptionsService->getTeamUnitLimits($room);
    }

    /**
     * @return array{red: array<string, int>, blue: array<string, int>}
     */
    private function getUsageByTeamAndType(Room $room): array
    {
        $result = [
            TeamEnum::RED->value => [],
            TeamEnum::BLUE->value => [],
        ];

        $adminRoomMapId = (int) RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', TeamEnum::ADMIN)
            ->value('id');
        if ($adminRoomMapId <= 0) {
            return $result;
        }

        $units = RoomMapItem::query()
            ->where('room_map_id', $adminRoomMapId)
            ->where('type', RoomMapItemsService::TYPE_UNIT)
            ->get(['data']);

        foreach ($units as $unitItem) {
            $unitData = is_array($unitItem->data) ? $unitItem->data : [];
            $team = (string) ($unitData['team'] ?? '');
            $unitType = (string) ($unitData['type'] ?? '');
            if (
                !in_array($team, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)
                || $unitType === ''
                || ($unitData['hypothetical'] ?? false) === true
            ) {
                continue;
            }
            $result[$team][$unitType] = (int) ($result[$team][$unitType] ?? 0) + 1;
        }

        return $result;
    }
}
