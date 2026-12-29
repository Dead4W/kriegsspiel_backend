<?php

namespace App\Services;

/**
 * Builds the command queue a `direct_view_send_order` leaves a unit with.
 *
 * The order replaces the whole queue, including wait: whatever the unit was
 * doing before is not carried over, and an order with no commands means stop.
 * The client applies the same rule in `directViewSendOrder.ts`.
 */
class DirectViewOrdersService
{
    /** Command types a player may give directly. The rest travels by courier. */
    public const ALLOWED_COMMAND_TYPES = ['move', 'attack'];

    /** Taken only by a unit raised with the scripted flag. */
    public const SCRIPT_COMMAND_TYPE = 'contactScript';

    private const ALLOWED_STATUSES = ['pending', 'running'];

    /**
     * @return array<int, array{type: string, status: string, state: array}>
     */
    public static function buildQueue(mixed $rawCommands, bool $isScripted = false): array
    {
        if (!is_array($rawCommands)) {
            return [];
        }

        $allowedTypes = $isScripted
            ? [...self::ALLOWED_COMMAND_TYPES, self::SCRIPT_COMMAND_TYPE]
            : self::ALLOWED_COMMAND_TYPES;

        $queue = [];
        foreach ($rawCommands as $command) {
            if (
                !is_array($command)
                || !in_array($command['type'] ?? null, $allowedTypes, true)
                || !is_array($command['state'] ?? null)
            ) {
                continue;
            }

            $status = $command['status'] ?? null;
            $queue[] = [
                'type' => $command['type'],
                'status' => in_array($status, self::ALLOWED_STATUSES, true) ? $status : 'pending',
                'state' => $command['type'] === 'attack'
                    ? self::normalizeAttackState($command['state'])
                    : $command['state'],
            ];
        }

        return $queue;
    }

    /** Damage and radius modifiers belong to the umpire, so a player's are reset. */
    private static function normalizeAttackState(array $state): array
    {
        $inaccuracyPoint = null;
        if (
            is_array($state['inaccuracyPoint'] ?? null)
            && isset($state['inaccuracyPoint']['x'], $state['inaccuracyPoint']['y'])
            && is_numeric($state['inaccuracyPoint']['x'])
            && is_numeric($state['inaccuracyPoint']['y'])
        ) {
            $inaccuracyPoint = [
                'x' => (float) $state['inaccuracyPoint']['x'],
                'y' => (float) $state['inaccuracyPoint']['y'],
            ];
        }

        return [
            'targets' => self::nonEmptyStrings($state['targets'] ?? null),
            'damageModifier' => 1.0,
            'radiusModifier' => 1.0,
            'abilities' => self::nonEmptyStrings($state['abilities'] ?? null),
            'inaccuracyPoint' => $inaccuracyPoint,
        ];
    }

    /** @return array<int, string> */
    private static function nonEmptyStrings(mixed $values): array
    {
        return array_values(array_filter(
            array_map('strval', is_array($values) ? $values : []),
            fn ($value) => $value !== '',
        ));
    }
}
