<?php

namespace Tests\Unit;

use App\Services\WorkerService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class WorkerServiceTest extends TestCase
{
    public function test_freshness_cutoff_is_ttl_seconds_behind_now(): void
    {
        $service = new WorkerService();
        $now = Carbon::parse('2026-08-17 12:00:00');

        $this->assertSame(
            '2026-08-17 11:59:40',
            $service->freshnessCutoff($now)->format('Y-m-d H:i:s')
        );
        $this->assertSame(20, WorkerService::HEARTBEAT_TTL_SECONDS);
    }

    public function test_ready_flags_need_every_occupant_of_a_side(): void
    {
        $this->assertSame(
            ['red_ready' => false, 'blue_ready' => false],
            WorkerService::readyFlagsFromRows([])
        );
        $this->assertSame(
            ['red_ready' => true, 'blue_ready' => false],
            WorkerService::readyFlagsFromRows([
                ['team' => 'red', 'is_ready' => true],
            ])
        );
        $this->assertSame(
            ['red_ready' => true, 'blue_ready' => true],
            WorkerService::readyFlagsFromRows([
                ['team' => 'red', 'is_ready' => true],
                ['team' => 'blue', 'is_ready' => 1],
            ])
        );
        $this->assertSame(
            ['red_ready' => false, 'blue_ready' => true],
            WorkerService::readyFlagsFromRows([
                ['team' => 'red', 'is_ready' => true],
                ['team' => 'red', 'is_ready' => false],
                ['team' => 'blue', 'is_ready' => true],
            ])
        );
    }
}
