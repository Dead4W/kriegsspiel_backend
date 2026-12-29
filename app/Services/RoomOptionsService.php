<?php

namespace App\Services;

use App\Enums\TeamEnum;
use App\Models\Connection;
use App\Models\Room;
use App\Models\RoomMap;
use App\Models\RoomUser;

class RoomOptionsService
{
    public const KEY_PARAMS = 'params';
    public const KEY_MAX_PLAYERS_PER_TEAM = 'maxPlayersPerTeam';
    public const KEY_LOBBY_SLOTS = 'lobbySlots';
    public const KEY_TEAM_BRIEFING = 'teamBriefing';
    public const KEY_PER_TEAM_SETTINGS = 'perTeamSettings';
    public const KEY_TEAM_UNIT_LIMITS = 'teamUnitLimits';
    /** How the force allowance is counted: per-type limits only, or limits plus a purse. */
    public const KEY_UNIT_LIMIT_MODE = 'unitLimitMode';
    public const KEY_TEAM_UNIT_POINTS = 'teamUnitPoints';
    public const KEY_UNIT_COSTS = 'unitCosts';
    public const UNIT_LIMIT_MODE_STATIC = 'static';
    public const UNIT_LIMIT_MODE_SHOP = 'shop';
    public const KEY_TEAM_SPAWN_ZONES = 'teamSpawnZones';
    public const KEY_ACTIVE_ZONES = 'activeZones';
    public const KEY_MISSION = 'mission';

    /** @var list<string> */
    private const RETASKABLE_KEYS = [self::KEY_MISSION];
    public const KEY_RED_TEAM_NAME = 'redTeamName';
    public const KEY_BLUE_TEAM_NAME = 'blueTeamName';
    public const KEY_IS_PLAYER_ROOM_MAP = 'isPlayerRoomMap';
    public const KEY_SHARED_PLANNING_ROOM = 'sharedPlanningRoom';
    public const KEY_BLUE_WIN = 'blueWin';
    public const KEY_RED_WIN = 'redWin';
    public const KEY_BLUE_RESULT = 'blueResult';
    public const KEY_RED_RESULT = 'redResult';

    /**
     * Personal boards share one team picture while the room is still planning.
     *
     * @param array<string, mixed> $options
     */
    public static function isSharedPlanningRoomEnabled(array $options, ?string $stage): bool
    {
        return (bool) ($options[self::KEY_IS_PLAYER_ROOM_MAP] ?? false)
            && (bool) ($options[self::KEY_SHARED_PLANNING_ROOM] ?? false)
            && $stage === 'planning';
    }

    public function isSharedPlanningRoom(Room $room): bool
    {
        return self::isSharedPlanningRoomEnabled((array) $room->options, $room->stage);
    }

    /**
     * Hide enemy-team tactical options for player responses.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sanitizeOptionsForTeam(array $options, TeamEnum|string|null $team): array
    {
        $teamValue = $team instanceof TeamEnum ? $team->value : (string) $team;
        if (!in_array($teamValue, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)) {
            return $options;
        }

        $sanitized = $options;
        if (array_key_exists(self::KEY_TEAM_BRIEFING, $sanitized)) {
            $briefing = $this->normalizeTeamBriefing($sanitized[self::KEY_TEAM_BRIEFING]);
            $sanitized[self::KEY_TEAM_BRIEFING] = [
                $teamValue => $briefing[$teamValue] ?? '',
            ];
        }
        if (array_key_exists(self::KEY_PER_TEAM_SETTINGS, $sanitized)) {
            $perTeamSettings = is_array($sanitized[self::KEY_PER_TEAM_SETTINGS])
                ? $sanitized[self::KEY_PER_TEAM_SETTINGS]
                : [];
            $sanitized[self::KEY_PER_TEAM_SETTINGS] = $this->sanitizePerTeamSettingsForTeam(
                $perTeamSettings,
                $teamValue
            );
        }

        if (array_key_exists(self::KEY_TEAM_UNIT_LIMITS, $sanitized)) {
            $limits = $this->normalizeTeamUnitLimits($sanitized[self::KEY_TEAM_UNIT_LIMITS]);
            $sanitized[self::KEY_TEAM_UNIT_LIMITS] = [
                $teamValue => $limits[$teamValue] ?? [],
            ];
        }

        if (array_key_exists(self::KEY_TEAM_UNIT_POINTS, $sanitized)) {
            $points = $this->normalizeTeamUnitPoints($sanitized[self::KEY_TEAM_UNIT_POINTS]);
            $sanitized[self::KEY_TEAM_UNIT_POINTS] = [
                $teamValue => $points[$teamValue],
            ];
        }

        if (array_key_exists(self::KEY_TEAM_SPAWN_ZONES, $sanitized)) {
            $zones = $this->normalizeTeamSpawnZones($sanitized[self::KEY_TEAM_SPAWN_ZONES]);
            $sanitized[self::KEY_TEAM_SPAWN_ZONES] = [
                $teamValue => $zones[$teamValue] ?? [],
            ];
        }

        if (array_key_exists(self::KEY_LOBBY_SLOTS, $sanitized)) {
            $slots = $this->normalizeLobbySlots($sanitized[self::KEY_LOBBY_SLOTS]);
            $sanitized[self::KEY_LOBBY_SLOTS] = array_values(array_filter(
                $slots,
                fn (array $slot) => ($slot['team'] ?? null) === $teamValue
            ));
        }

        return $sanitized;
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizeAdminPatch(array $patch): array
    {
        $normalized = [];

        if (array_key_exists(self::KEY_RED_TEAM_NAME, $patch)) {
            $normalized[self::KEY_RED_TEAM_NAME] = trim((string) $patch[self::KEY_RED_TEAM_NAME]);
        }
        if (array_key_exists(self::KEY_BLUE_TEAM_NAME, $patch)) {
            $normalized[self::KEY_BLUE_TEAM_NAME] = trim((string) $patch[self::KEY_BLUE_TEAM_NAME]);
        }

        if (array_key_exists(self::KEY_MAX_PLAYERS_PER_TEAM, $patch)) {
            $normalized[self::KEY_MAX_PLAYERS_PER_TEAM] = $this->normalizePositiveIntOrNull(
                $patch[self::KEY_MAX_PLAYERS_PER_TEAM]
            );
        }
        if (array_key_exists(self::KEY_LOBBY_SLOTS, $patch)) {
            $normalized[self::KEY_LOBBY_SLOTS] = $this->normalizeLobbySlots(
                $patch[self::KEY_LOBBY_SLOTS]
            );
        }

        if (array_key_exists(self::KEY_TEAM_BRIEFING, $patch)) {
            $normalized[self::KEY_TEAM_BRIEFING] = $this->normalizeTeamBriefing(
                $patch[self::KEY_TEAM_BRIEFING]
            );
        }

        if (array_key_exists(self::KEY_TEAM_UNIT_LIMITS, $patch)) {
            $normalized[self::KEY_TEAM_UNIT_LIMITS] = $this->normalizeTeamUnitLimits(
                $patch[self::KEY_TEAM_UNIT_LIMITS]
            );
        }

        if (array_key_exists(self::KEY_UNIT_LIMIT_MODE, $patch)) {
            $normalized[self::KEY_UNIT_LIMIT_MODE] = $this->normalizeUnitLimitMode(
                $patch[self::KEY_UNIT_LIMIT_MODE]
            );
        }
        if (array_key_exists(self::KEY_TEAM_UNIT_POINTS, $patch)) {
            $normalized[self::KEY_TEAM_UNIT_POINTS] = $this->normalizeTeamUnitPoints(
                $patch[self::KEY_TEAM_UNIT_POINTS]
            );
        }
        if (array_key_exists(self::KEY_UNIT_COSTS, $patch)) {
            $normalized[self::KEY_UNIT_COSTS] = $this->normalizeUnitCosts(
                $patch[self::KEY_UNIT_COSTS]
            );
        }

        if (array_key_exists(self::KEY_TEAM_SPAWN_ZONES, $patch)) {
            $normalized[self::KEY_TEAM_SPAWN_ZONES] = $this->normalizeTeamSpawnZones(
                $patch[self::KEY_TEAM_SPAWN_ZONES]
            );
        }

        return $normalized;
    }

    /**
     * @return array{red: string, blue: string}
     */
    public function getTeamBriefing(Room $room): array
    {
        return $this->normalizeTeamBriefing($room->options[self::KEY_TEAM_BRIEFING] ?? []);
    }

    /**
     * @return array{red: array<string, int|null>, blue: array<string, int|null>}
     */
    public function getTeamUnitLimits(Room $room): array
    {
        return $this->normalizeTeamUnitLimits($room->options[self::KEY_TEAM_UNIT_LIMITS] ?? []);
    }

    public function isUnitShopEnabled(Room $room): bool
    {
        return $this->normalizeUnitLimitMode($room->options[self::KEY_UNIT_LIMIT_MODE] ?? null)
            === self::UNIT_LIMIT_MODE_SHOP;
    }

    /**
     * @return array{red: int, blue: int}
     */
    public function getTeamUnitPoints(Room $room): array
    {
        return $this->normalizeTeamUnitPoints($room->options[self::KEY_TEAM_UNIT_POINTS] ?? []);
    }

    /**
     * @return array<string, int>
     */
    public function getUnitCosts(Room $room): array
    {
        return $this->normalizeUnitCosts($room->options[self::KEY_UNIT_COSTS] ?? []);
    }

    /**
     * @return array{red: array<int, array<int, array{x: float, y: float}>>, blue: array<int, array<int, array{x: float, y: float}>>}
     */
    public function getTeamSpawnZones(Room $room): array
    {
        return $this->normalizeTeamSpawnZones($room->options[self::KEY_TEAM_SPAWN_ZONES] ?? []);
    }

    public function getMaxPlayersPerTeam(Room $room): ?int
    {
        return $this->normalizePositiveIntOrNull($room->options[self::KEY_MAX_PLAYERS_PER_TEAM] ?? null) ?? 0;
    }

    /**
     * @return array<int, array{id: int, team: string|null, spawn: array{from: array{x: float, y: float}, to: array{x: float, y: float}}|null}>
     */
    public function getLobbySlots(Room $room): array
    {
        return $this->normalizeLobbySlots($room->options[self::KEY_LOBBY_SLOTS] ?? []);
    }

    public function canJoinTeam(Room $room, TeamEnum $team, ?int $userId): bool
    {
        if (!in_array($team, [TeamEnum::RED, TeamEnum::BLUE], true)) {
            return true;
        }
        if (!$userId) {
            return false;
        }

        $lobbySlots = $this->getLobbySlots($room);
        $hasLobbySlots = count($lobbySlots) > 0;
        $limit = $this->getMaxPlayersPerTeam($room);
        if ($hasLobbySlots) {
            $teamValue = $team->value;
            $limit = count(array_filter(
                $lobbySlots,
                fn (array $slot) => ($slot['team'] ?? null) === $teamValue
            ));
        }
        if ($limit === null) {
            return true;
        }
        if ($limit <= 0) {
            return false;
        }

        $isPlayerRoomMap = (bool) ($room->options['isPlayerRoomMap'] ?? false);
        if ($hasLobbySlots) {
            if ($isPlayerRoomMap) {
                $alreadyInTeam = RoomMap::query()
                    ->where('room_id', $room->id)
                    ->where('team', $team)
                    ->where('user_id', $userId)
                    ->exists();
                if ($alreadyInTeam) {
                    return true;
                }

                $currentCount = RoomMap::query()
                    ->where('room_id', $room->id)
                    ->where('team', $team)
                    ->whereNotNull('user_id')
                    ->distinct('user_id')
                    ->count('user_id');
            } else {
                $alreadyInTeam = Connection::query()
                    ->where('room_id', $room->id)
                    ->where('team', $team)
                    ->where('room_map_user_id', $userId)
                    ->exists();
                if ($alreadyInTeam) {
                    return true;
                }

                $currentCount = Connection::query()
                    ->where('room_id', $room->id)
                    ->where('team', $team)
                    ->whereNotNull('room_map_user_id')
                    ->distinct('room_map_user_id')
                    ->count('room_map_user_id');
            }
        } else {
            $alreadyInTeam = RoomUser::query()
                ->where('room_id', $room->id)
                ->where('team', $team)
                ->where('user_id', $userId)
                ->exists();
            if ($alreadyInTeam) {
                return true;
            }

            $currentCount = RoomUser::query()
                ->where('room_id', $room->id)
                ->where('team', $team)
                ->distinct('user_id')
                ->count('user_id');
        }

        return $currentCount < $limit;
    }

    /**
     * @return array{red?: array<string, mixed>, blue?: array<string, mixed>}
     */
    public function normalizePerTeamSettingsPatch(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            if (!array_key_exists($team, $value)) {
                continue;
            }
            $result[$team] = $this->normalizePerTeamSettingsTeamValue($value[$team]);
        }

        return $result;
    }

    /**
     * Per-team settings that may still be changed once the fighting has begun.
     *
     * Everything else in there describes how a side was set up, and rewriting
     * it afterwards would edit a game already in progress. A side's task is not
     * a setup artefact — it is the order the side is under — so it stays
     * editable, which is what lets it be changed during a game.
     *
     * @param array{red?: array<string, mixed>, blue?: array<string, mixed>} $patch
     * @return array{red?: array<string, mixed>, blue?: array<string, mixed>}
     */
    public function keepRetaskableSettings(array $patch): array
    {
        $result = [];
        foreach ($patch as $team => $teamSettings) {
            if (!is_array($teamSettings)) {
                continue;
            }
            $kept = array_intersect_key($teamSettings, array_flip(self::RETASKABLE_KEYS));
            if ($kept) {
                $result[$team] = $kept;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $value
     * @return array{red?: array<string, mixed>, blue?: array<string, mixed>}
     */
    public function sanitizePerTeamSettingsPatchForTeam(array $value, TeamEnum|string|null $team): array
    {
        $teamValue = $team instanceof TeamEnum ? $team->value : (string) $team;
        $normalized = $this->normalizePerTeamSettingsPatch($value);
        if (!in_array($teamValue, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)) {
            return $normalized;
        }
        return [
            $teamValue => $normalized[$teamValue] ?? [],
        ];
    }

    /**
     * @return array{red: array<int, array{from: array{x: float, y: float}, to: array{x: float, y: float}}>, blue: array<int, array{from: array{x: float, y: float}, to: array{x: float, y: float}}>}
     */
    public function getPlanningSpawnRectsFromPerTeamSettings(Room $room): array
    {
        $result = [
            TeamEnum::RED->value => [],
            TeamEnum::BLUE->value => [],
        ];

        $perTeamSettings = is_array($room->options[self::KEY_PER_TEAM_SETTINGS] ?? null)
            ? $room->options[self::KEY_PER_TEAM_SETTINGS]
            : [];

        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            $teamSettings = is_array($perTeamSettings[$team] ?? null)
                ? $perTeamSettings[$team]
                : [];
            $result[$team] = $this->normalizePlanningSpawnRects($teamSettings['spawns'] ?? null);
        }

        return $result;
    }

    public function isPlanningSpawnPointAllowed(Room $room, TeamEnum|string|null $team, mixed $pos): bool
    {
        $teamValue = $team instanceof TeamEnum ? $team->value : (string) $team;
        if (!in_array($teamValue, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)) {
            return true;
        }

        $point = $this->normalizePoint($pos);
        if ($point === null) {
            return false;
        }

        $allRects = $this->getPlanningSpawnRectsFromPerTeamSettings($room);
        $teamRects = $allRects[$teamValue] ?? [];
        if (!$teamRects) {
            return true;
        }

        foreach ($teamRects as $rect) {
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

    /**
     * @return array<string, mixed>
     */
    public function normalizeRoomParamsPatch(array $patch): array
    {
        $normalized = [];
        if (array_key_exists(self::KEY_ACTIVE_ZONES, $patch)) {
            $normalized[self::KEY_ACTIVE_ZONES] = $this->normalizePlanningSpawnRects(
                $patch[self::KEY_ACTIVE_ZONES]
            );
        }

        return $normalized;
    }

    /**
     * @return array<string, float|array<string, string>>
     */
    public function normalizeEndResults(array $patch): array
    {
        $normalized = [];
        foreach ([self::KEY_BLUE_WIN, self::KEY_RED_WIN] as $key) {
            if (!array_key_exists($key, $patch) || !is_numeric($patch[$key])) {
                continue;
            }
            $normalized[$key] = max(0.0, min(1.0, (float) $patch[$key]));
        }
        foreach ([self::KEY_BLUE_RESULT, self::KEY_RED_RESULT] as $key) {
            if (!array_key_exists($key, $patch)) {
                continue;
            }
            $descriptions = [];
            $rawDescriptions = is_array($patch[$key])
                ? $patch[$key]
                : ['en' => $patch[$key]];
            foreach ($rawDescriptions as $language => $value) {
                if (!is_string($language) || !is_scalar($value)) {
                    continue;
                }
                $language = trim($language);
                $description = trim((string) $value);
                if ($language !== '' && $description !== '') {
                    $descriptions[$language] = mb_substr($description, 0, 2000);
                }
            }
            if ($descriptions) {
                $normalized[$key] = $descriptions;
            }
        }

        return $normalized;
    }

    /**
     * @return array<string, float|array<string, string>>
     */
    public function getEndResults(Room $room): array
    {
        return $this->normalizeEndResults((array) $room->options);
    }

    /**
     * @return array<string, mixed>
     */
    public function getRoomParams(Room $room): array
    {
        $roomOptions = is_array($room->options) ? $room->options : [];
        $rawParams = is_array($roomOptions[self::KEY_PARAMS] ?? null)
            ? $roomOptions[self::KEY_PARAMS]
            : [];

        $hasActiveZones = array_key_exists(self::KEY_ACTIVE_ZONES, $rawParams)
            || array_key_exists(self::KEY_ACTIVE_ZONES, $roomOptions);
        if (!$hasActiveZones) {
            return [];
        }

        return [
            self::KEY_ACTIVE_ZONES => $this->normalizePlanningSpawnRects(
                $rawParams[self::KEY_ACTIVE_ZONES] ?? ($roomOptions[self::KEY_ACTIVE_ZONES] ?? null)
            ),
        ];
    }

    /**
     * @return array<int, array{from: array{x: float, y: float}, to: array{x: float, y: float}}>
     */
    public function getActiveZoneRects(Room $room): array
    {
        $params = $this->getRoomParams($room);
        return is_array($params[self::KEY_ACTIVE_ZONES] ?? null)
            ? $params[self::KEY_ACTIVE_ZONES]
            : [];
    }

    public function isPointInsideActiveZone(Room $room, mixed $pos): bool
    {
        $point = $this->normalizePoint($pos);
        if ($point === null) {
            return false;
        }

        $activeRects = $this->getActiveZoneRects($room);
        if (!$activeRects) {
            return true;
        }

        foreach ($activeRects as $rect) {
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

    /**
     * @param mixed $value
     * @return array<int, array{id: int, team: string|null, spawn: array{from: array{x: float, y: float}, to: array{x: float, y: float}}|null}>
     */
    private function normalizeLobbySlots(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $index => $slot) {
            if (!is_array($slot)) {
                continue;
            }
            $rawId = $slot['id'] ?? null;
            $id = is_numeric($rawId) ? max(1, (int) floor((float) $rawId)) : ((int) $index + 1);

            $rawTeam = $slot['team'] ?? null;
            $team = in_array($rawTeam, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)
                ? (string) $rawTeam
                : null;

            $spawn = null;
            if (isset($slot['spawn'])) {
                $spawn = $this->normalizeLobbySlotSpawn($slot['spawn']);
            }

            $result[] = [
                'id' => $id,
                'team' => $team,
                'spawn' => $spawn,
            ];
        }

        return array_values($result);
    }

    /**
     * @param mixed $value
     * @return array{from: array{x: float, y: float}, to: array{x: float, y: float}}|null
     */
    private function normalizeLobbySlotSpawn(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        // New rectangle format: { from: {x,y}, to: {x,y} }
        $from = is_array($value['from'] ?? null) ? $value['from'] : null;
        $to = is_array($value['to'] ?? null) ? $value['to'] : null;
        if ($from !== null && $to !== null) {
            $fromX = $from['x'] ?? null;
            $fromY = $from['y'] ?? null;
            $toX = $to['x'] ?? null;
            $toY = $to['y'] ?? null;
            if (is_numeric($fromX) && is_numeric($fromY) && is_numeric($toX) && is_numeric($toY)) {
                $left = min((float) $fromX, (float) $toX);
                $right = max((float) $fromX, (float) $toX);
                $top = min((float) $fromY, (float) $toY);
                $bottom = max((float) $fromY, (float) $toY);
                return [
                    'from' => [
                        'x' => $left,
                        'y' => $top,
                    ],
                    'to' => [
                        'x' => $right,
                        'y' => $bottom,
                    ],
                ];
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private function normalizePositiveIntOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
        }
        if (!is_numeric($value)) {
            return null;
        }

        $normalized = (int) floor((float) $value);
        if ($normalized <= 0) {
            return null;
        }
        return $normalized;
    }

    /**
     * @param mixed $value
     * @return array{red: string, blue: string}
     */
    private function normalizeTeamBriefing(mixed $value): array
    {
        $result = [
            TeamEnum::RED->value => '',
            TeamEnum::BLUE->value => '',
        ];
        if (!is_array($value)) {
            return $result;
        }

        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            if (array_key_exists($team, $value)) {
                $result[$team] = (string) $value[$team];
            }
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return array{red: array<string, int|null>, blue: array<string, int|null>}
     */
    private function normalizeTeamUnitLimits(mixed $value): array
    {
        $result = [
            TeamEnum::RED->value => [],
            TeamEnum::BLUE->value => [],
        ];
        if (!is_array($value)) {
            return $result;
        }

        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            $teamLimits = $value[$team] ?? null;
            if (!is_array($teamLimits)) {
                continue;
            }
            foreach ($teamLimits as $unitType => $limit) {
                $result[$team][(string) $unitType] = $this->normalizePositiveIntOrNull($limit);
            }
        }

        return $result;
    }

    private function normalizeUnitLimitMode(mixed $value): string
    {
        return $value === self::UNIT_LIMIT_MODE_SHOP
            ? self::UNIT_LIMIT_MODE_SHOP
            : self::UNIT_LIMIT_MODE_STATIC;
    }

    /**
     * @return array{red: int, blue: int}
     */
    private function normalizeTeamUnitPoints(mixed $value): array
    {
        $source = is_array($value) ? $value : [];

        return [
            TeamEnum::RED->value => $this->normalizePositiveIntOrNull($source[TeamEnum::RED->value] ?? null) ?? 0,
            TeamEnum::BLUE->value => $this->normalizePositiveIntOrNull($source[TeamEnum::BLUE->value] ?? null) ?? 0,
        ];
    }

    /**
     * The general is never bought, so it has no price to store.
     *
     * @return array<string, int>
     */
    private function normalizeUnitCosts(mixed $value): array
    {
        $result = [];
        foreach (is_array($value) ? $value : [] as $unitType => $cost) {
            if ($unitType === RoomUnitLimitsService::GENERAL_TYPE) {
                continue;
            }
            $result[(string) $unitType] = $this->normalizePositiveIntOrNull($cost) ?? 0;
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return array{red: array<int, array<int, array{x: float, y: float}>>, blue: array<int, array<int, array{x: float, y: float}>>}
     */
    private function normalizeTeamSpawnZones(mixed $value): array
    {
        $result = [
            TeamEnum::RED->value => [],
            TeamEnum::BLUE->value => [],
        ];
        if (!is_array($value)) {
            return $result;
        }

        foreach ([TeamEnum::RED->value, TeamEnum::BLUE->value] as $team) {
            $zones = $value[$team] ?? null;
            if (!is_array($zones)) {
                continue;
            }

            foreach ($zones as $zone) {
                if (!is_array($zone)) {
                    continue;
                }

                $points = [];
                foreach ($zone as $point) {
                    if (!is_array($point)) {
                        continue;
                    }
                    $x = isset($point['x']) && is_numeric($point['x']) ? (float) $point['x'] : null;
                    $y = isset($point['y']) && is_numeric($point['y']) ? (float) $point['y'] : null;
                    if ($x === null || $y === null) {
                        continue;
                    }
                    $points[] = ['x' => $x, 'y' => $y];
                }

                if (count($points) >= 3) {
                    $result[$team][] = $points;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private function sanitizePerTeamSettingsForTeam(array $value, string $teamValue): array
    {
        if (!in_array($teamValue, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)) {
            return $this->normalizePerTeamSettingsPatch($value);
        }

        $normalized = $this->normalizePerTeamSettingsPatch($value);
        return [
            $teamValue => $normalized[$teamValue] ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePerTeamSettingsTeamValue(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $key => $itemValue) {
            $normalizedKey = trim((string) $key);
            if ($normalizedKey === '') {
                continue;
            }
            $result[$normalizedKey] = $this->normalizePerTeamSettingsValue($itemValue);
        }

        return $result;
    }

    private function normalizePerTeamSettingsValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth >= 6) {
            return null;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        if (!is_array($value)) {
            return (string) $value;
        }

        $isSequential = array_is_list($value);
        $result = [];
        foreach ($value as $key => $item) {
            if ($isSequential) {
                $result[] = $this->normalizePerTeamSettingsValue($item, $depth + 1);
                continue;
            }
            $normalizedKey = trim((string) $key);
            if ($normalizedKey === '') {
                continue;
            }
            $result[$normalizedKey] = $this->normalizePerTeamSettingsValue($item, $depth + 1);
        }

        return $result;
    }

    /**
     * @return array<int, array{from: array{x: float, y: float}, to: array{x: float, y: float}}>
     */
    private function normalizePlanningSpawnRects(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            $from = $this->normalizePoint($item['from'] ?? null);
            $to = $this->normalizePoint($item['to'] ?? null);
            if ($from === null || $to === null) {
                continue;
            }
            $result[] = [
                'from' => [
                    'x' => min($from['x'], $to['x']),
                    'y' => min($from['y'], $to['y']),
                ],
                'to' => [
                    'x' => max($from['x'], $to['x']),
                    'y' => max($from['y'], $to['y']),
                ],
            ];
        }

        return $result;
    }

    /**
     * @return array{x: float, y: float}|null
     */
    private function normalizePoint(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        if (!array_key_exists('x', $value) || !array_key_exists('y', $value)) {
            return null;
        }
        if (!is_numeric($value['x']) || !is_numeric($value['y'])) {
            return null;
        }

        return [
            'x' => (float) $value['x'],
            'y' => (float) $value['y'],
        ];
    }
}
