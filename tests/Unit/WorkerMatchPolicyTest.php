<?php

namespace Tests\Unit;

use App\Models\Room;
use App\Services\WorkerMatchPolicy;
use Tests\TestCase;

class WorkerMatchPolicyTest extends TestCase
{
    public function test_durations_use_defaults(): void
    {
        config([
            'worker.war_start_after_s' => 600,
            'worker.war_end_after_s' => 3_600,
            'worker.human_disconnect_end_s' => 300,
        ]);

        $policy = new WorkerMatchPolicy();

        $this->assertSame([
            'war_start_after_s' => 600,
            'war_end_after_s' => 3_600,
            'human_disconnect_end_s' => 300,
        ], $policy->durations());
    }

    public function test_durations_read_config_and_clamp_below_zero(): void
    {
        config([
            'worker.war_start_after_s' => 1_000,
            'worker.war_end_after_s' => -50,
            'worker.human_disconnect_end_s' => '45',
        ]);

        $policy = new WorkerMatchPolicy();

        $this->assertSame([
            'war_start_after_s' => 1_000,
            'war_end_after_s' => 0,
            'human_disconnect_end_s' => 45,
        ], $policy->durations());
    }

    public function test_apply_to_room_payload_only_for_worker_rooms(): void
    {
        config([
            'worker.war_start_after_s' => 2,
            'worker.war_end_after_s' => 3,
            'worker.human_disconnect_end_s' => 4,
        ]);

        $policy = new WorkerMatchPolicy();
        $regular = new Room();
        $regular->is_bot = false;
        $workerRoom = new Room();
        $workerRoom->is_bot = true;
        $workerRoom->war_started_at = '2026-08-18 12:00:00';

        $this->assertSame(['uuid' => 'a'], $policy->applyToRoomPayload(['uuid' => 'a'], $regular));
        $payload = $policy->applyToRoomPayload(['uuid' => 'b'], $workerRoom);
        $this->assertSame('b', $payload['uuid']);
        $this->assertSame(2, $payload['war_start_after_s']);
        $this->assertSame(3, $payload['war_end_after_s']);
        $this->assertSame(4, $payload['human_disconnect_end_s']);
        $this->assertNotNull($payload['war_started_at']);
    }
}
