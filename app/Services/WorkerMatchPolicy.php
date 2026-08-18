<?php

namespace App\Services;

use App\Models\Room;

class WorkerMatchPolicy
{
    public const DEFAULT_WAR_START_AFTER_S = 600;
    public const DEFAULT_WAR_END_AFTER_S = 3_600;
    public const DEFAULT_HUMAN_DISCONNECT_END_S = 300;

    /**
     * @return array{war_start_after_s: int, war_end_after_s: int, human_disconnect_end_s: int}
     */
    public function durations(): array
    {
        return [
            'war_start_after_s' => $this->seconds('worker.war_start_after_s', self::DEFAULT_WAR_START_AFTER_S),
            'war_end_after_s' => $this->seconds('worker.war_end_after_s', self::DEFAULT_WAR_END_AFTER_S),
            'human_disconnect_end_s' => $this->seconds('worker.human_disconnect_end_s', self::DEFAULT_HUMAN_DISCONNECT_END_S),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function applyToRoomPayload(array $payload, Room $room): array
    {
        if (!$room->is_bot) {
            return $payload;
        }

        return array_merge($payload, $this->durations(), [
            'war_started_at' => $room->war_started_at,
        ]);
    }

    private function seconds(string $key, int $default): int
    {
        $value = config($key, $default);
        if (!is_numeric($value)) {
            return $default;
        }

        return max(0, (int) $value);
    }
}
