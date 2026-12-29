<?php

namespace Tests\Unit;

use App\Services\DirectViewOrdersService;
use PHPUnit\Framework\TestCase;

class DirectViewOrdersServiceTest extends TestCase
{
    private static function move(int $x, int $y): array
    {
        return [
            'type' => 'move',
            'status' => 'pending',
            'state' => ['target' => ['x' => $x, 'y' => $y]],
        ];
    }

    private static function attack(array $state = []): array
    {
        return ['type' => 'attack', 'status' => 'pending', 'state' => $state + ['targets' => ['enemy']]];
    }

    public function test_the_queue_is_exactly_the_moves_that_were_ordered(): void
    {
        $moves = [self::move(1, 2), self::move(3, 4)];

        $this->assertSame($moves, DirectViewOrdersService::buildQueue($moves));
    }

    public function test_an_order_without_commands_is_a_stop(): void
    {
        $this->assertSame([], DirectViewOrdersService::buildQueue([]));
        $this->assertSame([], DirectViewOrdersService::buildQueue(null));
        $this->assertSame([], DirectViewOrdersService::buildQueue('move'));
    }

    public function test_only_move_and_attack_may_be_given_directly(): void
    {
        $queue = DirectViewOrdersService::buildQueue([
            ['type' => 'wait', 'state' => ['wait' => 0, 'elapsed' => 0]],
            self::move(1, 2),
            ['type' => 'changeFormation', 'state' => ['newFormation' => 'column']],
            self::attack(),
        ]);

        $this->assertSame(['move', 'attack'], array_column($queue, 'type'));
    }

    public function test_a_malformed_command_is_dropped(): void
    {
        $queue = DirectViewOrdersService::buildQueue([
            'move',
            ['type' => 'move'],
            ['type' => 'move', 'state' => 'nope'],
            ['state' => []],
            self::move(1, 2),
        ]);

        $this->assertSame([self::move(1, 2)], $queue);
    }

    public function test_an_unknown_status_becomes_pending(): void
    {
        $queue = DirectViewOrdersService::buildQueue([
            ['status' => 'running'] + self::move(1, 2),
            ['status' => 'done'] + self::move(1, 2),
            ['type' => 'move', 'state' => []],
        ]);

        $this->assertSame(['running', 'pending', 'pending'], array_column($queue, 'status'));
    }

    public function test_a_player_cannot_set_attack_modifiers(): void
    {
        $queue = DirectViewOrdersService::buildQueue([self::attack([
            'targets' => ['enemy', '', 7],
            'damageModifier' => 50,
            'radiusModifier' => 50,
            'abilities' => ['volley', ''],
            'inaccuracyPoint' => ['x' => '10', 'y' => 20],
            'extra' => true,
        ])]);

        $this->assertSame([
            'targets' => ['enemy', '7'],
            'damageModifier' => 1.0,
            'radiusModifier' => 1.0,
            'abilities' => ['volley'],
            'inaccuracyPoint' => ['x' => 10.0, 'y' => 20.0],
        ], $queue[0]['state']);
    }

    public function test_an_incomplete_inaccuracy_point_is_ignored(): void
    {
        $queue = DirectViewOrdersService::buildQueue([
            self::attack(['inaccuracyPoint' => ['x' => 10]]),
            self::attack(['inaccuracyPoint' => ['x' => 'a', 'y' => 'b']]),
        ]);

        $this->assertNull($queue[0]['state']['inaccuracyPoint']);
        $this->assertNull($queue[1]['state']['inaccuracyPoint']);
    }

    public function test_a_contact_script_is_taken_only_by_a_scripted_unit(): void
    {
        $script = ['type' => 'contactScript', 'state' => ['script' => 'hold']];

        $this->assertSame([], DirectViewOrdersService::buildQueue([$script]));
        $this->assertSame(
            [['type' => 'contactScript', 'status' => 'pending', 'state' => ['script' => 'hold']]],
            DirectViewOrdersService::buildQueue([$script], true),
        );
    }
}
