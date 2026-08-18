<?php

namespace App\Http\Controllers;

use App\Enums\TeamEnum;
use App\Models\ResourcePack;
use App\Models\Room;
use App\Models\RoomMap;
use App\Models\User;
use App\Services\BotRoomSetupService;
use App\Services\RoomOptionsService;
use App\Services\WorkerMatchPolicy;
use App\Services\WorkerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoomController extends Controller
{
    public function create(Request $request): JsonResponse {
        $data = $request->validate([
            'name'      => 'required|string|max:255',
            'password'  => 'nullable|string|max:255',
            'options'   => 'required|array',
            'time'      => 'required|string|date_format:Y-m-d H:i:s',
            'resource_pack_public_id' => 'nullable|string|max:64',
        ]);

        /** @var User $user */
        $user = auth()->user();
        $selectedResourcePack = null;
        if (!empty($data['resource_pack_public_id'])) {
            $selectedResourcePack = ResourcePack::query()
                ->where('public_id', $data['resource_pack_public_id'])
                ->first();
            if (!$selectedResourcePack) {
                return response()->json([
                    'message' => 'resource_pack_not_found',
                ], 404);
            }
        }

        if (!$selectedResourcePack){
            $selectedResourcePack = (new ResourcePackController())->getDefaultPack();
        }

        $room = new Room();
        $room->uuid = Str::uuid()->toString();
        $room->ingame_time = $data['time'];
        $room->stage = 'planning';
        $room->name = $data['name'];
        $room->password = $data['password'] ?? '';
        $room->admin_key = Str::random(32);
        $room->red_key = Str::random(32);
        $room->blue_key = Str::random(32);
        $room->admin_id = $user->id;
        $room->resource_pack_id = $selectedResourcePack->id;
        $room->options = $data['options'];

        $room->save();

        $room->users()->attach($user->id, [
            'team' => TeamEnum::ADMIN,
            'is_ready' => false,
        ]);

        $roomMap = new \App\Models\RoomMap();
        $roomMap->room_id = $room->id;
        $roomMap->team = TeamEnum::ADMIN;
        $roomMap->save();

        if (!$room->options['isPlayerRoomMap']) {
            $roomMap = new \App\Models\RoomMap();
            $roomMap->room_id = $room->id;
            $roomMap->team = TeamEnum::RED;
            $roomMap->save();

            $roomMap = new \App\Models\RoomMap();
            $roomMap->room_id = $room->id;
            $roomMap->team = TeamEnum::BLUE;
            $roomMap->save();
        }

        return response()->json([
            'uuid' => $room->uuid,
            'admin_key' => $room->admin_key,
            'resource_pack_id' => $room->resource_pack_id,
        ], 201);
    }

    public function createBot(
        Request $request,
        BotRoomSetupService $botRoomSetupService,
        WorkerService $workerService,
    ): JsonResponse {
        $data = $request->validate([
            'name' => 'nullable|string|max:255',
            'briefing' => 'nullable|string|max:4000',
        ]);

        /** @var User $user */
        $user = auth()->user();
        $selectedResourcePack = (new ResourcePackController())->getDefaultPack();
        $briefing = $botRoomSetupService->normalizeBriefing($data['briefing'] ?? null);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $name = BotRoomSetupService::DEFAULT_NAME;
        }

        $layout = $botRoomSetupService->buildLayout($briefing);

        $room = DB::transaction(function () use (
            $user,
            $selectedResourcePack,
            $name,
            $layout,
            $botRoomSetupService,
            $workerService,
        ) {
            $worker = $workerService->reserveFree();
            if (!$worker) {
                return null;
            }

            $room = new Room();
            $room->uuid = Str::uuid()->toString();
            $room->ingame_time = BotRoomSetupService::DEFAULT_TIME;
            $room->stage = 'planning';
            $room->name = $name;
            $room->password = '';
            $room->admin_key = Str::random(32);
            $room->red_key = Str::random(32);
            $room->blue_key = Str::random(32);
            $room->admin_id = $user->id;
            $room->resource_pack_id = $selectedResourcePack->id;
            $room->is_bot = true;
            $room->options = $layout['options'];
            $room->save();

            $room->users()->attach($user->id, [
                'team' => TeamEnum::BLUE,
                'is_ready' => false,
            ]);

            $roomMaps = [];
            foreach ([TeamEnum::ADMIN, TeamEnum::RED, TeamEnum::BLUE] as $team) {
                $roomMap = new RoomMap();
                $roomMap->room_id = $room->id;
                $roomMap->team = $team;
                $roomMap->save();
                $roomMaps[] = $roomMap;
            }

            $botRoomSetupService->seedUnits($roomMaps, $layout, $user->id);
            $workerService->assign($worker, $room);

            return $room;
        });

        if (!$room) {
            return response()->json([
                'message' => 'no_workers',
            ], 503);
        }

        return response()->json(app(WorkerMatchPolicy::class)->applyToRoomPayload([
            'uuid' => $room->uuid,
            'blue_key' => $room->blue_key,
            'is_bot' => true,
            'resource_pack_id' => $room->resource_pack_id,
            'created_at' => $room->created_at,
        ], $room), 201);
    }

    public function listBotRooms(): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();
        if (!$user->is_bot) {
            return response()->json([
                'message' => 'forbidden',
            ], 403);
        }

        $rooms = Room::query()
            ->where('is_bot', true)
            ->where('stage', '!=', 'end')
            ->orderByDesc('id')
            ->get();

        $matchPolicy = app(WorkerMatchPolicy::class);
        $payload = $rooms->map(function (Room $room) use ($matchPolicy) {
            $room->makeVisible(['admin_key', 'red_key', 'blue_key']);

            return $matchPolicy->applyToRoomPayload([
                'uuid' => $room->uuid,
                'name' => $room->name,
                'stage' => $room->stage,
                'admin_key' => $room->admin_key,
                'red_key' => $room->red_key,
                'blue_key' => $room->blue_key,
                'created_at' => $room->created_at,
            ], $room);
        })->values();

        return response()->json($payload);
    }

    public function get(Request $request, string $roomUuid): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:255'],
        ]);

        $room = Room::query()
            ->where('uuid', $roomUuid)
            ->first();

        if (!$room) {
            return response()->json([
                'message' => 'room_not_found',
            ], 404);
        }

        $team = null;
        if ($data['key'] === $room->admin_key) {
            $team = \App\Enums\TeamEnum::ADMIN;
        } elseif ($data['key'] === $room->red_key) {
            $team = \App\Enums\TeamEnum::RED;
        } elseif ($data['key'] === $room->blue_key) {
            $team = \App\Enums\TeamEnum::BLUE;
        }

        if ($team === null) {
            return response()->json([
                'message' => 'wrong_key',
            ], 403);
        }

        if ($room->stage !== 'end') {
            /** @var User $user */
            $user = auth()->user();
            $existing = $room->users()->where('user_id', $user->id)->first();
            if ($existing) {
                $room->users()->updateExistingPivot($user->id, ['team' => $team]);
            } else {
                $room->users()->attach($user->id, ['team' => $team]);
            }
        }

        $resourcePackUrl = $room->options['resourcePackUrl'] ?? null;
        if ($room->resourcePack) {
            $resourcePackUrl = url('/api/resource-pack/' . $room->resourcePack->public_id);
        }

        /** @var RoomOptionsService $roomOptionsService */
        $roomOptionsService = app(RoomOptionsService::class);

        $result = app(WorkerMatchPolicy::class)->applyToRoomPayload([
            'uuid'       => $room->uuid,
            'team'       => $team,
            'stage'      => $room->stage,
            'name'       => $room->name,
            'weather'    => $room->weather,
            'ingame_time'=> $room->ingame_time?->format('Y-m-d H:i:s'),
            'admin_id'   => $room->admin_id,
            'is_bot'     => (bool) $room->is_bot,
            'options'    => $roomOptionsService->sanitizeOptionsForTeam((array) $room->options, $team),
            'params'     => $roomOptionsService->getRoomParams($room),
            'resource_pack_id' => $room->resource_pack_id,
            'resource_pack_public_id' => $room->resourcePack?->public_id,
            'resource_pack_url' => $resourcePackUrl,
            'created_at' => $room->created_at,
            'updated_at' => $room->updated_at,
        ], $room);
        $result = array_merge($result, $roomOptionsService->getEndResults($room));

        if ($team === \App\Enums\TeamEnum::ADMIN) {
            $result['admin_key'] = $room->admin_key;
            $result['red_key'] = $room->red_key;
            $result['blue_key'] = $room->blue_key;
            $roomMaps = RoomMap::query()
                ->where('room_id', $room->id)
                ->orderBy('team')
                ->orderBy('user_id')
                ->get(['id', 'team', 'user_id']);

            $userNamesById = User::query()
                ->whereIn('id', $roomMaps->pluck('user_id')->filter()->unique()->values()->all())
                ->pluck('name', 'id');

            $result['room_maps'] = $roomMaps
                ->map(function (RoomMap $roomMap) use ($room, $userNamesById) {
                    $teamValue = $roomMap->team instanceof TeamEnum
                        ? $roomMap->team->value
                        : (string) $roomMap->team;

                    $userInfo = null;
                    if ($roomMap->user_id) {
                        $userInfo = [
                            'id' => $roomMap->user_id,
                            'name' => $userNamesById[$roomMap->user_id] ?? 'Jone Doe'
                        ];
                    }

                    return [
                        'room_map_id' => $roomMap->id,
                        'team' => $teamValue,
                        'user' => $userInfo,
                    ];
                })
                ->values()
                ->all();
        }

        return response()->json($result);
    }

    public function snapshots(Request $request, string $roomUuid): JsonResponse {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:255'],
        ]);

        $room = Room::query()
            ->where('uuid', $roomUuid)
            ->first();

        if (!$room) {
            return response()->json([
                'message' => 'room_not_found',
            ], 404);
        }

        if ($data['key'] !== $room->admin_key) {
            return response()->json([
                'message' => 'wrong_key',
            ], 403);
        }

        $roomMap = \App\Models\RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', \App\Enums\TeamEnum::ADMIN)
            ->firstOrFail();

        $snapshots = \App\Models\Snapshot::query()
            ->where('room_map_id', $roomMap->id)
            ->orderBy('ingame_time', 'asc')
            ->pluck('ingame_time');

        return response()->json($snapshots);
    }

    public function snapshot(Request $request, string $roomUuid, string $ingameTime): JsonResponse {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:255'],
        ]);

        $room = Room::query()
            ->where('uuid', $roomUuid)
            ->first();

        if (!$room) {
            return response()->json([
                'message' => 'room_not_found',
            ], 404);
        }

        if ($data['key'] !== $room->admin_key) {
            return response()->json([
                'message' => 'wrong_key',
            ], 403);
        }

        $roomMap = \App\Models\RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', \App\Enums\TeamEnum::ADMIN)
            ->firstOrFail();

        $snapshot = \App\Models\Snapshot::query()
            ->where('room_map_id', $roomMap->id)
            ->where('ingame_time', $ingameTime)
            ->first();

        if (!$snapshot) {
            return response()->json([
                'message' => 'snapshot_not_found',
            ], 404);
        }

        return response()->json([
            'units' => $snapshot->units,
            'paint' => $snapshot->paint,
        ]);
    }

    public function snapshotsChart(Request $request, string $roomUuid): JsonResponse {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:255'],
        ]);

        $room = Room::query()
            ->where('uuid', $roomUuid)
            ->first();

        if (!$room) {
            return response()->json([
                'message' => 'room_not_found',
            ], 404);
        }

        if ($data['key'] !== $room->admin_key) {
            return response()->json([
                'message' => 'wrong_key',
            ], 403);
        }

        $roomMap = \App\Models\RoomMap::query()
            ->where('room_id', $room->id)
            ->where('team', \App\Enums\TeamEnum::ADMIN)
            ->firstOrFail();

        $snapshots = \App\Models\Snapshot::query()
            ->where('room_map_id', $roomMap->id)
            ->orderBy('ingame_time', 'asc')
            ->lazy(10);

        $result = [];
        foreach ($snapshots as $snapshot) {
            $hpRed = 0;
            $hpBlue = 0;
            $unitsRed = 0;
            $unitsBlue = 0;
            foreach ($snapshot->units as $unit) {
                if (!isset($unit['hp'])) continue;
                if ($unit['type'] === 'messenger') continue;
                $unit['isRetreatState'] = $unit['isRetreatState'] ?? false;
                if ($unit['team'] === 'red') {
                    $hpRed += $unit['hp'];
                    if ($unit['hp'] > 0 && !$unit['isRetreatState']) $unitsRed++;
                } else if ($unit['team'] === 'blue') {
                    $hpBlue += $unit['hp'];
                    if ($unit['hp'] > 0 && !$unit['isRetreatState']) $unitsBlue++;
                }
            }
            $result[] = [
                'ingame_time' => $snapshot->ingame_time,
                'blue_hp' => $hpBlue,
                'red_hp' => $hpRed,
                'red_cnt' => $unitsRed,
                'blue_cnt' => $unitsBlue,
            ];
        }

        return response()->json($result);
    }
}
