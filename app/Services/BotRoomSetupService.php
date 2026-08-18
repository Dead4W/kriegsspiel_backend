<?php

namespace App\Services;

use App\Enums\TeamEnum;
use App\Models\RoomMap;
use App\Models\RoomMapItem;

class BotRoomSetupService
{
    public const DEFAULT_TIME = '1882-06-12 09:00:00';
    public const DEFAULT_NAME = 'Bot match';

    public const ESSEX_MAP_URL = 'https://dead4w.github.io/kriegsspiel_frontend/public/assets/default_map.jpeg';
    public const ESSEX_HEIGHT_MAP_URL = 'https://dead4w.github.io/kriegsspiel_frontend/public/assets/default_height_map.png';
    public const DEFAULT_PUBLIC_ASSET_ORIGIN = 'https://dead4w.github.io/kriegsspiel_frontend/public';
    public const ESSEX_METERS_PER_PIXEL = 5.38;

    public const ACTIVE_ZONE = [
        'from' => ['x' => 3564.11, 'y' => 883.11],
        'to' => ['x' => 4913.85, 'y' => 2157.69],
    ];

    public const BLUE_SPAWNS = [
        ['from' => ['x' => 3580.91, 'y' => 1792.22], 'to' => ['x' => 4000.89, 'y' => 2142.79]],
        ['from' => ['x' => 3584.44, 'y' => 912.25], 'to' => ['x' => 3829.14, 'y' => 1691.04]],
        ['from' => ['x' => 3580.91, 'y' => 902.84], 'to' => ['x' => 4137.36, 'y' => 1088.71]],
        ['from' => ['x' => 3570.32, 'y' => 1313.06], 'to' => ['x' => 4056.19, 'y' => 1609.52]],
    ];

    public const RED_SPAWNS = [
        ['from' => ['x' => 4443.23, 'y' => 925.3], 'to' => ['x' => 4898.51, 'y' => 1105.3]],
        ['from' => ['x' => 4700.87, 'y' => 928.83], 'to' => ['x' => 4894.98, 'y' => 1673.04]],
        ['from' => ['x' => 4441.59, 'y' => 1775.04], 'to' => ['x' => 4890.98, 'y' => 2139.73]],
        ['from' => ['x' => 4471.0, 'y' => 1368.7], 'to' => ['x' => 4898.04, 'y' => 1661.63]],
    ];

    public const DEFAULT_BRIEFING = "Welcome to the player and umpire bot test.\nYour objective is to destroy the enemy force.";

    private BotRoomForceAllocator $allocator;
    private BotRoomUnitLayoutService $layoutService;

    /** @var callable(): float */
    private $unitRandom;

    /**
     * @param callable(): float|null $unitRandom returns a number in [0, 1)
     */
    public function __construct(
        ?BotRoomForceAllocator $allocator = null,
        ?callable $unitRandom = null,
        ?BotRoomUnitLayoutService $layoutService = null
    ) {
        $this->unitRandom = $unitRandom ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
        $this->allocator = $allocator ?? new BotRoomForceAllocator($this->unitRandom);
        $this->layoutService = $layoutService ?? new BotRoomUnitLayoutService();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildOptions(string $briefing): array
    {
        return $this->buildLayout($briefing)['options'];
    }

    /**
     * @return array{
     *     options: array<string, mixed>,
     *     limits: array<string, int>,
     *     spawns: array{red: array{from: array{x: float, y: float}, to: array{x: float, y: float}}, blue: array{from: array{x: float, y: float}, to: array{x: float, y: float}}}
     * }
     */
    public function buildLayout(string $briefing): array
    {
        $limits = $this->allocator->allocate();
        $teamLimits = [
            TeamEnum::RED->value => $limits,
            TeamEnum::BLUE->value => $limits,
        ];
        $blueSpawn = $this->pick(self::BLUE_SPAWNS);
        $redSpawn = $this->pick(self::RED_SPAWNS);
        $origin = $this->publicAssetOrigin();

        return [
            'limits' => $limits,
            'spawns' => [
                TeamEnum::RED->value => $redSpawn,
                TeamEnum::BLUE->value => $blueSpawn,
            ],
            'options' => [
                'redTeamName' => 'Britain',
                'blueTeamName' => 'USA',
                'generalVisionUpdate' => true,
                'timeModifiers' => true,
                'weatherModifiers' => true,
                'autoStatsUpdate' => true,
                'fatigue' => true,
                'isPlayerRoomMap' => false,
                'limitedAmmo' => false,
                'mapUrl' => self::ESSEX_MAP_URL,
                'heightMapUrl' => self::ESSEX_HEIGHT_MAP_URL,
                'objectMapUrl' => $origin . '/assets/default_map_objects.png',
                'objectMapMetaUrl' => $origin . '/assets/default_map_objects_meta.json',
                'metersPerPixel' => self::ESSEX_METERS_PER_PIXEL,
                RoomOptionsService::KEY_TEAM_BRIEFING => [
                    TeamEnum::RED->value => $briefing,
                    TeamEnum::BLUE->value => $briefing,
                ],
                RoomOptionsService::KEY_TEAM_UNIT_LIMITS => $teamLimits,
                RoomOptionsService::KEY_PER_TEAM_SETTINGS => [
                    TeamEnum::RED->value => [
                        'briefing' => $briefing,
                        'spawns' => [$redSpawn],
                    ],
                    TeamEnum::BLUE->value => [
                        'briefing' => $briefing,
                        'spawns' => [$blueSpawn],
                    ],
                ],
                RoomOptionsService::KEY_ACTIVE_ZONES => [self::ACTIVE_ZONE],
                RoomOptionsService::KEY_PARAMS => [
                    RoomOptionsService::KEY_ACTIVE_ZONES => [self::ACTIVE_ZONE],
                ],
            ],
        ];
    }

    /**
     * @param array<int, RoomMap> $roomMaps
     * @param array{
     *     limits: array<string, int>,
     *     spawns: array{red: array{from: array{x: float, y: float}, to: array{x: float, y: float}}, blue: array{from: array{x: float, y: float}, to: array{x: float, y: float}}}
     * } $layout
     */
    public function seedUnits(array $roomMaps, array $layout, ?int $blueUserId = null): void
    {
        $mapsByTeam = [];
        foreach ($roomMaps as $roomMap) {
            $team = $roomMap->team instanceof TeamEnum
                ? $roomMap->team->value
                : (string) $roomMap->team;
            $mapsByTeam[$team] = $roomMap;
        }

        $adminMap = $mapsByTeam[TeamEnum::ADMIN->value] ?? null;
        $blueMap = $mapsByTeam[TeamEnum::BLUE->value] ?? null;
        $blueSpawn = $layout['spawns'][TeamEnum::BLUE->value] ?? null;
        if (!$adminMap || !$blueMap || !is_array($blueSpawn)) {
            return;
        }

        $units = $this->layoutService->place(
            $blueSpawn,
            TeamEnum::BLUE->value,
            $layout['limits'],
            $blueUserId
        );

        foreach ($units as $unit) {
            $this->writeUnit($adminMap, $unit);
            $this->writeUnit($blueMap, $unit);
        }
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function writeUnit(RoomMap $roomMap, array $unit): void
    {
        RoomMapItem::query()->updateOrCreate(
            [
                'room_map_id' => $roomMap->id,
                'type' => RoomMapItemsService::TYPE_UNIT,
                'item_id' => (string) $unit['id'],
            ],
            [
                'data' => $unit,
            ]
        );
    }

    public function normalizeBriefing(?string $briefing): string
    {
        $text = trim((string) $briefing);
        return $text !== '' ? $text : self::DEFAULT_BRIEFING;
    }

    public function publicAssetOrigin(): string
    {
        return $this->normalizeOrigin($this->configuredPublicOrigin());
    }

    public function normalizeOrigin(?string $origin): string
    {
        $value = trim((string) $origin);
        $parts = parse_url($value);
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (!in_array($scheme, ['http', 'https'], true) || !$host) {
            return self::DEFAULT_PUBLIC_ASSET_ORIGIN;
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
        return $scheme . '://' . $host . $port . $path;
    }

    private function configuredPublicOrigin(): string
    {
        if (!function_exists('config')) {
            return self::DEFAULT_PUBLIC_ASSET_ORIGIN;
        }

        try {
            $value = config('assets.public_origin');
        } catch (\Throwable) {
            return self::DEFAULT_PUBLIC_ASSET_ORIGIN;
        }

        return is_string($value) && trim($value) !== ''
            ? $value
            : self::DEFAULT_PUBLIC_ASSET_ORIGIN;
    }

    /**
     * @param list<array{from: array{x: float, y: float}, to: array{x: float, y: float}}> $choices
     * @return array{from: array{x: float, y: float}, to: array{x: float, y: float}}
     */
    private function pick(array $choices): array
    {
        return $choices[$this->randomInt(0, count($choices) - 1)];
    }

    private function randomInt(int $min, int $max): int
    {
        $value = (float) ($this->unitRandom)();
        if ($value < 0.0) {
            $value = 0.0;
        }
        if ($value >= 1.0) {
            $value = 0.999999;
        }

        return $min + (int) floor($value * ($max - $min + 1));
    }
}
