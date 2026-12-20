<?php

namespace App\Socket\Actions;

use App\Enums\TeamEnum;
use App\Models\Connection;
use App\Models\Room;
use App\Models\RoomChat;
use App\Models\RoomMap;
use App\Models\RoomMapItem;
use App\Services\RoomMapItemsService;
use App\Services\RoomOptionsService;
use Illuminate\Support\Collection;

/**
 * Keeps the player boards and the umpire board in sync while the room is in the planning stage.
 */
class PlanningBoardSyncAction
{
    public static function resolveUmpireRoomMap(Room $room, Connection $connection): ?RoomMap
    {
        if ($room->stage !== 'planning') {
            return null;
        }
        if (!in_array($connection->team, [TeamEnum::BLUE, TeamEnum::RED], true)) {
            return null;
        }

        return RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', TeamEnum::ADMIN)
            ->first();
    }

    public static function isUmpireSource(Connection $connection): bool
    {
        return $connection->team === TeamEnum::ADMIN;
    }

    public static function syncUnitToUmpire(
        Room $room,
        RoomMap $umpireRoomMap,
        RoomMap $sourceRoomMap,
        TeamEnum $team,
        array $unit,
        array $frames,
        array &$messagesByTeam,
    ): void {
        if ($room->stage !== 'planning') {
            return;
        }

        $existingUmpire = RoomMapItem::query()
            ->where('room_map_id', $umpireRoomMap->id)
            ->where('type', RoomMapItemsService::TYPE_UNIT)
            ->where('item_id', (string) ($unit['id'] ?? ''))
            ->first();

        $authorId = self::resolveUnitAuthorId(
            $room,
            $unit,
            is_array($existingUmpire?->data) ? $existingUmpire->data : null,
            (int) ($sourceRoomMap->user_id ?? 0),
        );

        /** @var RoomMapItemsService $roomMapItemsService */
        $roomMapItemsService = app(RoomMapItemsService::class);
        $copyUnit = $roomMapItemsService->buildUnitCopy(
            $unit,
            $team,
            $authorId > 0 ? $authorId : $sourceRoomMap->user_id,
        );
        if ($copyUnit === null) {
            return;
        }

        RoomMapItem::query()->updateOrCreate(
            [
                'room_map_id' => $umpireRoomMap->id,
                'type' => RoomMapItemsService::TYPE_UNIT,
                'item_id' => (string) $copyUnit['id'],
            ],
            [
                'data' => $copyUnit,
            ]
        );

        $messagesByTeam[TeamEnum::ADMIN->value][] = [
            'type' => 'unit',
            'data' => $copyUnit,
            'frames' => $frames,
        ];
    }

    public static function removeUnitsFromUmpire(
        Room $room,
        RoomMap $umpireRoomMap,
        RoomMap $sourceRoomMap,
        TeamEnum $team,
        array $unitIds,
        array &$messagesByTeam,
    ): void {
        if ($room->stage !== 'planning') {
            return;
        }

        $unitIds = self::normalizeUnitIds($unitIds);
        if (!$unitIds) {
            return;
        }

        $removableIds = self::loadUnits($umpireRoomMap->id, $unitIds)
            ->filter(function (RoomMapItem $item) use ($team, $sourceRoomMap, $room): bool {
                $unit = $item->data;
                if (!self::isSyncableUnit($unit)) {
                    return false;
                }
                if (($unit['team'] ?? null) !== $team->value) {
                    return false;
                }
                if ($sourceRoomMap->user_id === null) {
                    return true;
                }
                if (RoomOptionsService::isSharedPlanningRoomEnabled((array) $room->options, $room->stage)) {
                    return true;
                }

                return (int) ($unit['roomMapUserId'] ?? 0) === (int) $sourceRoomMap->user_id;
            })
            ->map(fn (RoomMapItem $item) => (string) $item->item_id)
            ->values()
            ->all();

        if (!$removableIds) {
            return;
        }

        self::deleteUnits($umpireRoomMap->id, $removableIds);

        $messagesByTeam[TeamEnum::ADMIN->value][] = [
            'type' => 'unit-remove',
            'data' => $removableIds,
        ];
    }

    public static function syncUnitToPlayers(
        Room $room,
        array $unit,
        array $frames,
        array &$messagesByTeam,
        array &$messagesByTeamUser,
    ): void {
        if ($room->stage !== 'planning') {
            return;
        }
        if (!self::isSyncableUnit($unit) || !($unit['id'] ?? null)) {
            return;
        }
        $team = TeamEnum::tryFrom((string) ($unit['team'] ?? ''));
        if (!in_array($team, [TeamEnum::BLUE, TeamEnum::RED], true)) {
            return;
        }

        foreach (self::resolveTargetRoomMaps($room, $team, $unit) as $targetRoomMap) {
            $existingUnit = RoomMapItem::query()
                ->where('room_map_id', $targetRoomMap->id)
                ->where('type', RoomMapItemsService::TYPE_UNIT)
                ->where('item_id', (string) $unit['id'])
                ->first();

            $targetUnit = is_array($existingUnit?->data) ? $existingUnit->data : [];
            foreach (RoomMapItemsService::UNIT_COPY_KEYS as $key) {
                $targetUnit[$key] = $unit[$key] ?? null;
            }
            $authorId = self::resolveUnitAuthorId(
                $room,
                $unit,
                is_array($existingUnit?->data) ? $existingUnit->data : null,
                RoomOptionsService::isSharedPlanningRoomEnabled((array) $room->options, $room->stage)
                    ? 0
                    : (int) ($targetRoomMap->user_id ?? 0),
            );
            if ($authorId > 0) {
                $targetUnit['roomMapUserId'] = $authorId;
            } elseif (!($unit['roomMapUserId'] ?? null)) {
                unset($targetUnit['roomMapUserId']);
            }

            RoomMapItem::query()->updateOrCreate(
                [
                    'room_map_id' => $targetRoomMap->id,
                    'type' => RoomMapItemsService::TYPE_UNIT,
                    'item_id' => (string) $unit['id'],
                ],
                [
                    'data' => $targetUnit,
                ]
            );

            self::pushToRoomMap($targetRoomMap, $team, [
                'type' => 'unit',
                'data' => $targetUnit,
                'frames' => $frames,
            ], $messagesByTeam, $messagesByTeamUser);
        }
    }

    public static function removeUnitsFromPlayers(
        Room $room,
        array $unitIds,
        array &$messagesByTeam,
        array &$messagesByTeamUser,
    ): void {
        if ($room->stage !== 'planning') {
            return;
        }

        $unitIds = self::normalizeUnitIds($unitIds);
        if (!$unitIds) {
            return;
        }

        $playerRoomMaps = RoomMap::query()
            ->where('room_id', $room->id)
            ->whereIn('team', [TeamEnum::BLUE, TeamEnum::RED])
            ->get();

        foreach ($playerRoomMaps as $playerRoomMap) {
            $removableIds = self::loadUnits($playerRoomMap->id, $unitIds)
                ->filter(fn (RoomMapItem $item) => self::isSyncableUnit($item->data))
                ->map(fn (RoomMapItem $item) => (string) $item->item_id)
                ->values()
                ->all();

            if (!$removableIds) {
                continue;
            }

            self::deleteUnits($playerRoomMap->id, $removableIds);

            self::pushToRoomMap($playerRoomMap, $playerRoomMap->team, [
                'type' => 'unit-remove',
                'data' => $removableIds,
            ], $messagesByTeam, $messagesByTeamUser);
        }
    }

    /**
     * With separate player boards a unit belongs to the board of its creator,
     * otherwise to every board of its team.
     */
    private static function resolveTargetRoomMaps(Room $room, TeamEnum $team, array $unit): Collection
    {
        $query = RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', $team);

        if (
            ($room->options['isPlayerRoomMap'] ?? false)
            && !RoomOptionsService::isSharedPlanningRoomEnabled((array) $room->options, $room->stage)
        ) {
            $roomMapUserId = (int) ($unit['roomMapUserId'] ?? 0);
            if ($roomMapUserId <= 0) {
                return collect();
            }
            $query->where('user_id', $roomMapUserId);
        }

        return $query->get();
    }

    private static function pushToRoomMap(
        RoomMap $roomMap,
        TeamEnum $team,
        array $message,
        array &$messagesByTeam,
        array &$messagesByTeamUser,
    ): void {
        if ($roomMap->user_id) {
            $messagesByTeamUser[$team->value][$roomMap->user_id][] = $message;
        } else {
            $messagesByTeam[$team->value][] = $message;
        }
    }

    private static function isSyncableUnit(mixed $unit): bool
    {
        return is_array($unit) && ($unit['type'] ?? null) !== 'messenger';
    }

    private static function normalizeUnitIds(array $unitIds): array
    {
        return array_values(array_filter(array_map('strval', $unitIds), fn (string $id) => $id !== ''));
    }

    private static function loadUnits(int $roomMapId, array $unitIds): Collection
    {
        return RoomMapItem::query()
            ->where('room_map_id', $roomMapId)
            ->where('type', RoomMapItemsService::TYPE_UNIT)
            ->whereIn('item_id', $unitIds)
            ->get(['item_id', 'data']);
    }

    private static function deleteUnits(int $roomMapId, array $unitIds): void
    {
        RoomMapItem::query()
            ->where('room_map_id', $roomMapId)
            ->where('type', RoomMapItemsService::TYPE_UNIT)
            ->whereIn('item_id', $unitIds)
            ->delete();
    }

    /**
     * The first player who created a unit keeps it. Later edits and copies
     * must not stamp the editor's board in place of the author.
     *
     * @param array<string, mixed> $unit
     * @param array<string, mixed>|null $existingUnit
     */
    public static function pickUnitAuthorId(
        array $unit,
        ?array $existingUnit = null,
        ?int $fallbackUserId = null,
        ?int $storedAuthorId = null,
    ): int {
        foreach ([
            $existingUnit['roomMapUserId'] ?? null,
            $storedAuthorId,
            $unit['roomMapUserId'] ?? null,
            $fallbackUserId,
        ] as $candidate) {
            $authorId = (int) $candidate;
            if ($authorId > 0) {
                return $authorId;
            }
        }

        return 0;
    }

    public static function findStoredUnitAuthor(Room $room, string $unitId): int
    {
        if ($unitId === '') {
            return 0;
        }

        $roomMapIds = RoomMap::query()
            ->where('room_id', $room->id)
            ->pluck('id');
        if ($roomMapIds->isEmpty()) {
            return 0;
        }

        $items = RoomMapItem::query()
            ->whereIn('room_map_id', $roomMapIds)
            ->where('type', RoomMapItemsService::TYPE_UNIT)
            ->where('item_id', $unitId)
            ->orderBy('id')
            ->get(['data']);

        foreach ($items as $item) {
            $authorId = (int) (is_array($item->data) ? ($item->data['roomMapUserId'] ?? 0) : 0);
            if ($authorId > 0) {
                return $authorId;
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $unit
     * @param array<string, mixed>|null $existingUnit
     */
    public static function resolveUnitAuthorId(
        Room $room,
        array $unit,
        ?array $existingUnit,
        ?int $fallbackUserId = null,
    ): int {
        $known = self::pickUnitAuthorId($unit, $existingUnit);
        if ($known > 0) {
            return $known;
        }

        $stored = self::findStoredUnitAuthor($room, (string) ($unit['id'] ?? ''));
        if ($stored > 0) {
            return $stored;
        }

        return (int) ($fallbackUserId ?? 0);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function stampUnitAuthor(array $data, int $authorId): array
    {
        if ($authorId > 0) {
            $data['roomMapUserId'] = $authorId;
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $currentData
     * @param array<string, mixed> $incomingData
     * @return array<string, mixed>
     */
    public static function mergeSharedPlanningUnitData(array $currentData, array $incomingData): array
    {
        $authorId = self::pickUnitAuthorId($incomingData, $currentData);
        $merged = $incomingData;
        if ($authorId > 0) {
            $merged['roomMapUserId'] = $authorId;
        }
        return $merged;
    }

    /**
     * @return Collection<int, RoomMap>
     */
    public static function playerTeamMaps(Room $room, TeamEnum $team): Collection
    {
        return RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', $team)
            ->get();
    }

    public static function mirrorItemToTeamMaps(
        Room $room,
        TeamEnum $team,
        string $type,
        string $itemId,
        array $data,
        int $exceptRoomMapId,
        bool $shared = false,
    ): void {
        if (!RoomOptionsService::isSharedPlanningRoomEnabled((array) $room->options, $room->stage)) {
            return;
        }
        if ($itemId === '') {
            return;
        }
        if (
            $type === RoomMapItemsService::TYPE_UNIT
            && (string) ($data['team'] ?? '') !== $team->value
        ) {
            return;
        }

        foreach (self::playerTeamMaps($room, $team) as $targetRoomMap) {
            if ((int) $targetRoomMap->id === $exceptRoomMapId) {
                continue;
            }

            $targetData = $data;
            if ($type === RoomMapItemsService::TYPE_UNIT) {
                $existingUnit = RoomMapItem::query()
                    ->where('room_map_id', $targetRoomMap->id)
                    ->where('type', RoomMapItemsService::TYPE_UNIT)
                    ->where('item_id', $itemId)
                    ->first();
                $targetData = self::mergeSharedPlanningUnitData(
                    is_array($existingUnit?->data) ? $existingUnit->data : [],
                    $data,
                );
            }

            RoomMapItem::query()->updateOrCreate(
                [
                    'room_map_id' => $targetRoomMap->id,
                    'type' => $type,
                    'item_id' => $itemId,
                ],
                [
                    'data' => $targetData,
                    'shared' => $shared,
                ]
            );
        }
    }

    /**
     * @param list<string> $itemIds
     */
    public static function removeItemsFromTeamMaps(
        Room $room,
        TeamEnum $team,
        string $type,
        array $itemIds,
    ): void {
        if (!RoomOptionsService::isSharedPlanningRoomEnabled((array) $room->options, $room->stage)) {
            return;
        }

        $itemIds = self::normalizeUnitIds($itemIds);
        if (!$itemIds) {
            return;
        }

        $roomMapIds = self::playerTeamMaps($room, $team)->pluck('id');
        if ($roomMapIds->isEmpty()) {
            return;
        }

        RoomMapItem::query()
            ->whereIn('room_map_id', $roomMapIds)
            ->where('type', $type)
            ->whereIn('item_id', $itemIds)
            ->delete();
    }

    public static function attachChatToTeamMaps(RoomChat $roomChat, Room $room, TeamEnum $team): void
    {
        if (!RoomOptionsService::isSharedPlanningRoomEnabled((array) $room->options, $room->stage)) {
            return;
        }

        $roomMapIds = self::playerTeamMaps($room, $team)->pluck('id')->all();
        if ($roomMapIds) {
            $roomChat->roomMaps()->syncWithoutDetaching($roomMapIds);
        }
    }

    public static function seedNewPlayerMap(Room $room, RoomMap $roomMap): void
    {
        if (!RoomOptionsService::isSharedPlanningRoomEnabled((array) $room->options, $room->stage)) {
            return;
        }
        if (!in_array($roomMap->team, [TeamEnum::BLUE, TeamEnum::RED], true)) {
            return;
        }

        $siblingIds = RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', $roomMap->team)
            ->where('id', '!=', $roomMap->id)
            ->pluck('id');
        if ($siblingIds->isEmpty()) {
            return;
        }

        $seen = [];
        $siblingItems = RoomMapItem::query()
            ->whereIn('room_map_id', $siblingIds)
            ->orderBy('id')
            ->get();
        foreach ($siblingItems as $item) {
            $key = $item->type . ':' . $item->item_id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            RoomMapItem::query()->firstOrCreate(
                [
                    'room_map_id' => $roomMap->id,
                    'type' => $item->type,
                    'item_id' => $item->item_id,
                ],
                [
                    'data' => $item->data,
                    'shared' => (bool) $item->shared,
                ]
            );
        }

        $chatIds = RoomChat::query()
            ->where('room_id', $room->id)
            ->where('team', $roomMap->team)
            ->whereHas('roomMaps', function ($query) use ($siblingIds) {
                $query->whereIn('room_maps.id', $siblingIds);
            })
            ->pluck('id');
        if ($chatIds->isNotEmpty()) {
            $roomMap->chats()->syncWithoutDetaching($chatIds->all());
        }
    }

    /**
     * Copy the shared planning picture onto every personal board before war
     * isolates those boards again.
     */
    public static function freezeTeamBoards(Room $room): void
    {
        if (!($room->options['isPlayerRoomMap'] ?? false)) {
            return;
        }
        if (!($room->options[RoomOptionsService::KEY_SHARED_PLANNING_ROOM] ?? false)) {
            return;
        }

        foreach ([TeamEnum::RED, TeamEnum::BLUE] as $team) {
            $teamMaps = RoomMap::query()
                ->where('room_id', $room->id)
                ->where('team', $team)
                ->whereNotNull('user_id')
                ->get();
            if ($teamMaps->count() < 2) {
                continue;
            }

            $mapIds = $teamMaps->pluck('id');
            $itemsByKey = [];
            $authorsByKey = [];
            $teamItems = RoomMapItem::query()
                ->whereIn('room_map_id', $mapIds)
                ->orderBy('id')
                ->get();
            foreach ($teamItems as $item) {
                $key = $item->type . ':' . $item->item_id;
                if ($item->type === RoomMapItemsService::TYPE_UNIT && !isset($authorsByKey[$key])) {
                    $authorId = (int) (is_array($item->data) ? ($item->data['roomMapUserId'] ?? 0) : 0);
                    if ($authorId > 0) {
                        $authorsByKey[$key] = $authorId;
                    }
                }
                $current = $itemsByKey[$key] ?? null;
                if (
                    $current === null
                    || $item->updated_at > $current->updated_at
                    || (
                        $item->updated_at == $current->updated_at
                        && $item->id > $current->id
                    )
                ) {
                    $itemsByKey[$key] = $item;
                }
            }
            foreach ($itemsByKey as $key => $item) {
                if ($item->type !== RoomMapItemsService::TYPE_UNIT || !isset($authorsByKey[$key])) {
                    continue;
                }
                $data = is_array($item->data) ? $item->data : [];
                $data['roomMapUserId'] = $authorsByKey[$key];
                $item->data = $data;
            }

            foreach ($teamMaps as $teamMap) {
                foreach ($itemsByKey as $item) {
                    if (
                        $item->type === RoomMapItemsService::TYPE_UNIT
                        && (string) (is_array($item->data) ? ($item->data['team'] ?? '') : '') !== $team->value
                    ) {
                        continue;
                    }
                    RoomMapItem::query()->updateOrCreate(
                        [
                            'room_map_id' => $teamMap->id,
                            'type' => $item->type,
                            'item_id' => $item->item_id,
                        ],
                        [
                            'data' => $item->data,
                            'shared' => (bool) $item->shared,
                        ]
                    );
                }
            }

            $chatIds = RoomChat::query()
                ->where('room_id', $room->id)
                ->where('team', $team)
                ->pluck('id');
            if ($chatIds->isNotEmpty()) {
                foreach ($teamMaps as $teamMap) {
                    $teamMap->chats()->syncWithoutDetaching($chatIds->all());
                }
            }
        }
    }
}
