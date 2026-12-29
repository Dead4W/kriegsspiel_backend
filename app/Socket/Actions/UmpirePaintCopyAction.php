<?php

namespace App\Socket\Actions;

use App\Enums\TeamEnum;
use App\Models\Connection;
use App\Models\Room;
use App\Models\RoomMap;
use App\Models\RoomMapItem;
use App\Services\RoomMapItemsService;
use App\Services\RoomOptionsService;

/**
 * Keeps a copy of the players' paint on the umpire board.
 */
class UmpirePaintCopyAction
{
    /**
     * Whose board a stroke was drawn on. Clients keep boards apart, so that an
     * eraser copied from one board does not wipe the paint of another.
     */
    public static function board(Room $room, Connection $author): string
    {
        $options = (array) $room->options;
        $hasPersonalMap = in_array($author->team, [TeamEnum::RED, TeamEnum::BLUE], true)
            && ($options['isPlayerRoomMap'] ?? false)
            && !RoomOptionsService::isSharedPlanningRoomEnabled($options, $room->stage)
            && $author->room_map_user_id;

        return $author->team->value . ($hasPersonalMap ? ":{$author->room_map_user_id}" : '');
    }

    /**
     * @param array<string, mixed> $stroke
     * @return bool whether the umpire should receive the stroke
     */
    public static function add(Room $room, Connection $author, array $stroke): bool
    {
        $umpireMapId = self::umpireMapId($room, $author);
        if ($umpireMapId === null) {
            return false;
        }

        $item = RoomMapItem::query()->firstOrNew([
            'room_map_id' => $umpireMapId,
            'type' => RoomMapItemsService::TYPE_PAINT,
            'item_id' => (string) $stroke['id'],
        ]);
        // Players know the ids of strokes shared with them, but may not rewrite them.
        if ($item->exists && !self::isDrawnBy($item, $author)) {
            return false;
        }
        $item->fill(['data' => $stroke, 'shared' => false])->save();

        return true;
    }

    /**
     * @return bool whether the umpire should drop the stroke
     */
    public static function remove(Room $room, Connection $author, string $strokeId): bool
    {
        $umpireMapId = self::umpireMapId($room, $author);
        if ($umpireMapId === null) {
            return false;
        }

        $item = RoomMapItem::query()
            ->where('room_map_id', $umpireMapId)
            ->where('type', RoomMapItemsService::TYPE_PAINT)
            ->where('item_id', $strokeId)
            ->first();
        if (!$item || !self::isDrawnBy($item, $author)) {
            return false;
        }
        $item->delete();

        return true;
    }

    /** By side, not by board: the board changes when shared planning ends. */
    private static function isDrawnBy(RoomMapItem $item, Connection $author): bool
    {
        return explode(':', (string) ($item->data['board'] ?? ''))[0] === $author->team->value;
    }

    private static function umpireMapId(Room $room, Connection $author): ?int
    {
        if (!in_array($author->team, [TeamEnum::RED, TeamEnum::BLUE], true)) {
            return null;
        }

        return RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', TeamEnum::ADMIN)
            ->value('id');
    }
}
