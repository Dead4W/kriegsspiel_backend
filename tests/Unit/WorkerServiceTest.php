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
}
