<?php

namespace App\Socket\Actions;

use App\Enums\TeamEnum;
use App\Models\Connection;
use App\Models\Room;
use App\Services\RoomOptionsService;
use Carbon\Carbon;
use OpenSwoole\WebSocket\Server;

/**
 * Relays messages that leave no trace on the board (cursor, ruler, selection,
 * live unit drag; where a dragged unit ends up comes in a usual unit message).
 *
 * They arrive several times a second from every active player, so they skip the
 * transaction and the board handling of SocketOnMessageCallback: reads only.
 */
class RelayEphemeralMessagesAction
{
    private const TYPES = ['cursor', 'ruler', 'selection', 'unit_drag'];

    /** Presence is still kept, but not written on every pointer move. */
    private const PRESENCE_REFRESH_SECONDS = 60;

    /**
     * @return array{0: array<int, mixed>, 1: array<int, mixed>} ephemeral messages and all the others
     */
    public static function split(array $messages): array
    {
        $ephemeral = [];
        $rest = [];
        foreach ($messages as $message) {
            if (in_array($message['type'] ?? null, self::TYPES, true)) {
                $ephemeral[] = $message;
            } else {
                $rest[] = $message;
            }
        }

        return [$ephemeral, $rest];
    }

    /**
     * @return bool false when the sender has no registered connection
     */
    public static function run(Server $server, int $fd, array $messages): bool
    {
        /** @var Connection|null $sender */
        $sender = Connection::query()->with('user')->where('id', $fd)->first();
        if ($sender === null) {
            return false;
        }
        self::refreshPresence($sender);

        /** @var Room $room */
        $room = Room::query()
            ->where('id', $sender->room_id)
            ->firstOrFail(['id', 'stage', 'options']);

        $messages = self::prepare($messages, $sender, $room);
        if (!$messages) {
            return true;
        }

        $recipients = Connection::query()
            ->where('id', '!=', $sender->id)
            ->where('room_id', $sender->room_id)
            ->get(['id', 'team', 'room_map_user_id']);
        foreach ($recipients as $recipient) {
            $visible = self::visibleTo($recipient, $messages, $sender, $room);
            // The recipient may have dropped since the query.
            if (!$visible || !$server->isEstablished((int) $recipient->id)) {
                continue;
            }
            $server->push((int) $recipient->id, json_encode([
                'type' => 'messages',
                'messages' => $visible,
            ]));
        }

        return true;
    }

    /**
     * Drops what the sender may not send and signs messages with the real author.
     */
    public static function prepare(array $messages, Connection $sender, Room $room): array
    {
        $prepared = [];
        foreach ($messages as $message) {
            if (!is_array($message['data'] ?? null)) {
                continue;
            }
            if ($message['type'] === 'selection' && !is_array($message['data']['units'] ?? null)) {
                continue;
            }
            if ($message['type'] === 'unit_drag') {
                if ($sender->team === TeamEnum::SPECTATOR || $room->stage === 'end') {
                    continue;
                }
                $message['data'] = self::prepareUnitDrag($message['data'], $sender);
                if (!$message['data']['units']) {
                    continue;
                }
            } elseif (in_array($message['type'], ['cursor', 'selection'], true)) {
                $message['data']['team'] = $sender->team->value;
                $message['data']['name'] = $sender->name;
            } elseif (
                $sender->team === TeamEnum::SPECTATOR
                || $room->stage === 'end'
                || !is_array($message['data']['points'] ?? null)
            ) {
                continue;
            }
            $prepared[] = $message;
        }

        return $prepared;
    }

    /**
     * @param array<int, array<string, mixed>> $messages result of prepare()
     */
    public static function visibleTo(Connection $recipient, array $messages, Connection $sender, Room $room): array
    {
        $isOwnAudience = self::isOwnAudience($recipient, $sender, $room);
        $isPlayerSender = in_array($sender->team, [TeamEnum::RED, TeamEnum::BLUE], true);
        $isUmpireSide = in_array($recipient->team, [TeamEnum::ADMIN, TeamEnum::SPECTATOR], true);
        // The umpire side sees what players do while the game is on.
        $isFullyVisible = $isOwnAudience || ($isPlayerSender && $isUmpireSide && $room->stage !== 'end');
        $spawnRects = $sender->team === TeamEnum::ADMIN && !$isUmpireSide
            ? SpawnZoneSharingAction::rects($room, $recipient->team)
            : [];

        $visible = [];
        foreach ($messages as $message) {
            if ($message['type'] === 'unit_drag') {
                $message['data'] = self::cutUnitDrag($message['data'], $recipient, $sender, $room, $isOwnAudience);
                if ($message['data']['units']) {
                    $visible[] = $message;
                }
                continue;
            }

            $isRuler = $message['type'] === 'ruler';
            // Same audience as paint: the umpire may show a ruler to everyone.
            $isShared = $isRuler
                && $sender->team === TeamEnum::ADMIN
                && !empty($message['data']['sharedForPlayers']);
            if ($isRuler) {
                unset($message['data']['sharedForPlayers']);
            }

            if (!$isFullyVisible && !$isShared) {
                if (!$spawnRects) {
                    continue;
                }
                $message['data'] = match ($message['type']) {
                    'cursor' => SpawnZoneSharingAction::cutCursor($message['data'], $spawnRects),
                    'ruler' => SpawnZoneSharingAction::cutRuler($message['data'], $spawnRects),
                    'selection' => SpawnZoneSharingAction::cutSelection(
                        $message['data'],
                        $spawnRects,
                        $recipient->team,
                    ),
                };
            }
            $visible[] = $message;
        }

        return $visible;
    }

    /** A player may only move the units of their own side. */
    private static function prepareUnitDrag(array $drag, Connection $sender): array
    {
        $isPlayerSender = in_array($sender->team, [TeamEnum::RED, TeamEnum::BLUE], true);
        $drag['units'] = array_values(array_filter(
            is_array($drag['units'] ?? null) ? $drag['units'] : [],
            fn ($unit) => is_array($unit)
                && is_string($unit['id'] ?? null)
                && is_array($unit['frames'] ?? null)
                && (!$isPlayerSender || ($unit['team'] ?? null) === $sender->team->value),
        ));

        return $drag;
    }

    /**
     * Same audience as the unit message itself: PlanningBoardSyncAction copies
     * units between the players and the umpire only while planning, and a
     * personal board receives only the units of its owner.
     */
    private static function cutUnitDrag(
        array $drag,
        Connection $recipient,
        Connection $sender,
        Room $room,
        bool $isOwnAudience,
    ): array {
        if ($isOwnAudience) {
            return $drag;
        }

        $isUmpireSide = in_array($recipient->team, [TeamEnum::ADMIN, TeamEnum::SPECTATOR], true);
        if ($room->stage !== 'planning' || ($sender->team !== TeamEnum::ADMIN && !$isUmpireSide)) {
            return ['units' => []] + $drag;
        }
        if ($isUmpireSide) {
            return $drag;
        }

        $options = (array) $room->options;
        $hasPersonalMap = ($options['isPlayerRoomMap'] ?? false)
            && !RoomOptionsService::isSharedPlanningRoomEnabled($options, $room->stage);
        $drag['units'] = array_values(array_filter(
            $drag['units'],
            fn (array $unit) => ($unit['team'] ?? null) === $recipient->team->value
                && (!$hasPersonalMap || (
                    $recipient->room_map_user_id !== null
                    && (int) ($unit['roomMapUserId'] ?? 0) === (int) $recipient->room_map_user_id
                )),
        ));

        return $drag;
    }

    /** Those who share the sender's board. */
    private static function isOwnAudience(Connection $recipient, Connection $sender, Room $room): bool
    {
        $umpireSide = [TeamEnum::ADMIN, TeamEnum::SPECTATOR];
        if (in_array($sender->team, $umpireSide, true)) {
            return in_array($recipient->team, $umpireSide, true);
        }
        if ($recipient->team !== $sender->team) {
            return false;
        }

        $options = (array) $room->options;
        $hasPersonalMap = ($options['isPlayerRoomMap'] ?? false)
            && !RoomOptionsService::isSharedPlanningRoomEnabled($options, $room->stage);
        if (!$hasPersonalMap) {
            return true;
        }

        return $sender->room_map_user_id !== null
            && (int) $recipient->room_map_user_id === (int) $sender->room_map_user_id;
    }

    private static function refreshPresence(Connection $sender): void
    {
        $now = Carbon::now();
        if ($sender->last_message_at?->gt($now->copy()->subSeconds(self::PRESENCE_REFRESH_SECONDS))) {
            return;
        }
        $sender->last_message_at = $now;
        $sender->save();
        $sender->user?->forceFill(['last_online_at' => $now])->save();
    }
}
