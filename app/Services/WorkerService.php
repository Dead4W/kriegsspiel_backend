<?php

namespace App\Services;

use App\Enums\TeamEnum;
use App\Models\Connection;
use App\Models\Room;
use App\Models\RoomUser;
use App\Models\User;
use App\Models\Worker;
use Carbon\Carbon;

class WorkerService
{
    public const HEARTBEAT_TTL_SECONDS = 20;

    public function freshnessCutoff(?Carbon $now = null): Carbon
    {
        return ($now ?? now())->copy()->subSeconds(self::HEARTBEAT_TTL_SECONDS);
    }

    public function expireStale(?Carbon $now = null): int
    {
        return Worker::query()
            ->where('status', '!=', Worker::STATUS_OFFLINE)
            ->where(function ($query) use ($now) {
                $query->whereNull('last_seen_at')
                    ->orWhere('last_seen_at', '<', $this->freshnessCutoff($now));
            })
            ->update(['status' => Worker::STATUS_OFFLINE]);
    }

    /**
     * @return array{available: bool, free: int, total: int}
     */
    public function capacity(?Carbon $now = null): array
    {
        $this->expireStale($now);
        $cutoff = $this->freshnessCutoff($now);

        $total = Worker::query()
            ->where('last_seen_at', '>=', $cutoff)
            ->where('status', '!=', Worker::STATUS_OFFLINE)
            ->count();

        $free = Worker::query()
            ->where('status', Worker::STATUS_FREE)
            ->where('last_seen_at', '>=', $cutoff)
            ->whereNull('room_id')
            ->count();

        return [
            'available' => $free > 0,
            'free' => $free,
            'total' => $total,
        ];
    }

    public function reserveFree(?Carbon $now = null): ?Worker
    {
        $this->expireStale($now);

        return Worker::query()
            ->where('status', Worker::STATUS_FREE)
            ->where('last_seen_at', '>=', $this->freshnessCutoff($now))
            ->whereNull('room_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    public function assign(Worker $worker, Room $room): Worker
    {
        $worker->status = Worker::STATUS_BUSY;
        $worker->room_id = $room->id;
        $worker->save();

        return $worker;
    }

    public function release(Worker $worker): Worker
    {
        $worker->status = Worker::STATUS_FREE;
        $worker->room_id = null;
        $worker->save();

        return $worker;
    }

    public function heartbeat(string $instanceId, User $user, ?Carbon $now = null): Worker
    {
        $now = $now ?? now();
        $this->expireStale($now);

        $worker = Worker::query()
            ->where('instance_id', $instanceId)
            ->lockForUpdate()
            ->first();

        if (!$worker) {
            $worker = new Worker();
            $worker->instance_id = $instanceId;
            $worker->status = Worker::STATUS_FREE;
            $worker->room_id = null;
        }

        $worker->user_id = $user->id;
        $worker->last_seen_at = $now;

        if ($worker->status === Worker::STATUS_OFFLINE && $worker->room_id === null) {
            $worker->status = Worker::STATUS_FREE;
        }

        $worker->save();
        $worker->refresh();

        if ($worker->status === Worker::STATUS_BUSY) {
            $room = $worker->room;
            if (!$room || $room->stage === 'end') {
                $this->release($worker);
            }

            return $worker->fresh();
        }

        if ($worker->status === Worker::STATUS_FREE && $worker->room_id === null) {
            $orphan = $this->claimOrphanedRoom($now);
            if ($orphan) {
                $this->assign($worker, $orphan);
            }
        }

        return $worker->fresh();
    }

    public function releaseByInstance(string $instanceId): ?Worker
    {
        $worker = Worker::query()
            ->where('instance_id', $instanceId)
            ->lockForUpdate()
            ->first();

        if (!$worker) {
            return null;
        }

        return $this->release($worker);
    }

    public function isHumanConnected(Room $room): bool
    {
        return Connection::query()
            ->where('room_id', $room->id)
            ->where('team', TeamEnum::BLUE)
            ->where(function ($query) {
                $query->whereDoesntHave('user')
                    ->orWhereHas('user', function ($userQuery) {
                        $userQuery->where('is_bot', false);
                    });
            })
            ->exists();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function roomPayload(?Room $room): ?array
    {
        if (!$room) {
            return null;
        }

        $room->makeVisible(['admin_key', 'red_key', 'blue_key']);

        $readyRows = RoomUser::query()
            ->where('room_id', $room->id)
            ->whereIn('team', [TeamEnum::RED, TeamEnum::BLUE])
            ->get(['team', 'is_ready'])
            ->map(fn (RoomUser $row) => [
                'team' => $row->team instanceof TeamEnum ? $row->team->value : (string) $row->team,
                'is_ready' => (bool) $row->is_ready,
            ])
            ->all();

        return app(WorkerMatchPolicy::class)->applyToRoomPayload([
            'uuid' => $room->uuid,
            'name' => $room->name,
            'stage' => $room->stage,
            'admin_key' => $room->admin_key,
            'red_key' => $room->red_key,
            'blue_key' => $room->blue_key,
            'created_at' => $room->created_at,
            'human_connected' => $this->isHumanConnected($room),
            ...self::readyFlagsFromRows($readyRows),
        ], $room);
    }

    /**
     * A side is ready only when every occupant of that side has said so.
     * A side with nobody seated is not ready.
     *
     * @param list<array{team?: string, is_ready?: mixed}> $rows
     * @return array{red_ready: bool, blue_ready: bool}
     */
    public static function readyFlagsFromRows(array $rows): array
    {
        $ready = [
            'red_ready' => true,
            'blue_ready' => true,
        ];
        $seen = [
            TeamEnum::RED->value => false,
            TeamEnum::BLUE->value => false,
        ];

        foreach ($rows as $row) {
            $team = strtolower((string) ($row['team'] ?? ''));
            if ($team !== TeamEnum::RED->value && $team !== TeamEnum::BLUE->value) {
                continue;
            }
            $seen[$team] = true;
            $ready[$team . '_ready'] = $ready[$team . '_ready'] && (bool) ($row['is_ready'] ?? false);
        }

        if (!$seen[TeamEnum::RED->value]) {
            $ready['red_ready'] = false;
        }
        if (!$seen[TeamEnum::BLUE->value]) {
            $ready['blue_ready'] = false;
        }

        return $ready;
    }

    private function claimOrphanedRoom(?Carbon $now = null): ?Room
    {
        $cutoff = $this->freshnessCutoff($now);

        $orphanedWorker = Worker::query()
            ->where('status', Worker::STATUS_OFFLINE)
            ->whereNotNull('room_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if ($orphanedWorker) {
            $room = $orphanedWorker->room;
            $orphanedWorker->room_id = null;
            $orphanedWorker->save();

            if ($room && $room->is_bot && $room->stage !== 'end') {
                return $room;
            }
        }

        return Room::query()
            ->where('is_bot', true)
            ->where('stage', '!=', 'end')
            ->whereDoesntHave('worker', function ($query) use ($cutoff) {
                $query->where('status', '!=', Worker::STATUS_OFFLINE)
                    ->where('last_seen_at', '>=', $cutoff);
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }
}
