<?php

namespace App\Services;

use App\Enums\TeamEnum;
use App\Models\Room;
use App\Models\RoomMap;
use App\Models\RoomMapItem;
use App\Services\RoomMapItemsService;

class RoomUnitLimitsService
{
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

        $limits = $this->getTeamUnitLimits($room);
        $teamLimits = $limits[$team] ?? [];
        $unitType = (string) ($unitData['type'] ?? '');
        if ($unitType === '' || !array_key_exists($unitType, $teamLimits)) {
            return true;
        }

        $limit = $teamLimits[$unitType];
        if (!is_int($limit) || $limit <= 0) {
            return false;
        }

        $usage = $this->getUsageByTeamAndType($room);
        return (($usage[$team][$unitType] ?? 0) + 1) <= $limit;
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
        return self::violationsFromUsage(
            $this->getTeamUnitLimits($room),
            $this->getUsageByTeamAndType($room),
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
