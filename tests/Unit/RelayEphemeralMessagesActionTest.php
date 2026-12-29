<?php

namespace Tests\Unit;

use App\Enums\TeamEnum;
use App\Models\Connection;
use App\Models\Room;
use App\Models\User;
use App\Socket\Actions\RelayEphemeralMessagesAction as Relay;
use Tests\TestCase;

class RelayEphemeralMessagesActionTest extends TestCase
{
    private function connection(TeamEnum $team, ?int $userId = null): Connection
    {
        $connection = new Connection();
        $connection->team = $team;
        $connection->room_map_user_id = $userId;
        $connection->setRelation('user', (new User())->forceFill(['name' => 'real']));
        return $connection;
    }

    private function room(string $stage = 'war', array $options = []): Room
    {
        return (new Room())->forceFill(['stage' => $stage, 'options' => $options]);
    }

    /** @return string[] types the recipient receives */
    private function received(Connection $from, Connection $to, Room $room, bool $shared = false): array
    {
        $messages = Relay::prepare([
            ['type' => 'cursor', 'data' => ['name' => 'fake', 'team' => 'admin']],
            ['type' => 'ruler', 'data' => ['points' => [], 'sharedForPlayers' => $shared]],
        ], $from, $room);

        return array_column(Relay::visibleTo($to, $messages, $from, $room), 'type');
    }

    public function test_split_keeps_board_messages_for_the_transaction(): void
    {
        [$ephemeral, $rest] = Relay::split([['type' => 'unit'], ['type' => 'cursor'], ['type' => 'ruler'], ['type' => 'paint_add']]);
        $this->assertSame(['cursor', 'ruler'], array_column($ephemeral, 'type'));
        $this->assertSame(['unit', 'paint_add'], array_column($rest, 'type'));
    }

    public function test_cursor_is_signed_with_the_real_author(): void
    {
        $messages = Relay::prepare(
            [['type' => 'cursor', 'data' => ['name' => 'fake', 'team' => 'admin']]],
            $this->connection(TeamEnum::RED),
            $this->room(),
        );
        $this->assertSame(['name' => 'real', 'team' => 'red'], $messages[0]['data']);
    }

    public function test_selection_follows_the_cursor(): void
    {
        $red = $this->connection(TeamEnum::RED);
        $messages = Relay::prepare(
            [['type' => 'selection', 'data' => ['name' => 'fake', 'units' => ['red' => ['1']], 'frame' => null]]],
            $red,
            $this->room(),
        );
        $this->assertSame('real', $messages[0]['data']['name']);
        foreach ([[TeamEnum::RED, 1], [TeamEnum::ADMIN, 1], [TeamEnum::BLUE, 0]] as [$team, $count]) {
            $this->assertCount($count, Relay::visibleTo($this->connection($team), $messages, $red, $this->room()));
        }
    }

    /** @return string[] ids of the dragged units the recipient receives */
    private function draggedIds(Connection $from, Connection $to, Room $room): array
    {
        $unit = fn (string $id, string $team, int $userId) => [
            'id' => $id, 'team' => $team, 'roomMapUserId' => $userId, 'frames' => [],
        ];
        $messages = Relay::prepare([['type' => 'unit_drag', 'data' => [
            'units' => [$unit('r1', 'red', 1), $unit('r2', 'red', 2), $unit('b3', 'blue', 3)],
        ]]], $from, $room);
        $visible = Relay::visibleTo($to, $messages, $from, $room);

        return array_column($visible[0]['data']['units'] ?? [], 'id');
    }

    public function test_unit_drag_has_the_audience_of_the_unit_itself(): void
    {
        $admin = $this->connection(TeamEnum::ADMIN);
        $red = $this->connection(TeamEnum::RED, 1);
        $blue = $this->connection(TeamEnum::BLUE, 3);
        $planning = $this->room('planning');
        $personal = $this->room('planning', ['isPlayerRoomMap' => true]);

        $this->assertSame(['r1', 'r2'], $this->draggedIds($red, $admin, $planning));
        $this->assertSame(['r1', 'r2'], $this->draggedIds($red, $this->connection(TeamEnum::RED, 2), $planning));
        $this->assertSame([], $this->draggedIds($red, $blue, $planning));
        $this->assertSame([], $this->draggedIds($red, $this->connection(TeamEnum::RED, 2), $personal));
        $this->assertSame(['b3'], $this->draggedIds($admin, $blue, $planning));
        $this->assertSame(['r1'], $this->draggedIds($admin, $red, $personal));

        $this->assertSame([], $this->draggedIds($red, $admin, $this->room('war')));
        $this->assertSame([], $this->draggedIds($admin, $red, $this->room('war')));
        $this->assertSame([], $this->draggedIds($this->connection(TeamEnum::SPECTATOR), $admin, $planning));
    }

    public function test_player_audience(): void
    {
        $red = $this->connection(TeamEnum::RED, 1);
        $this->assertSame(['cursor', 'ruler'], $this->received($red, $this->connection(TeamEnum::RED, 2), $this->room()));
        $this->assertSame([], $this->received($red, $this->connection(TeamEnum::BLUE, 3), $this->room()));
        $this->assertSame(['cursor', 'ruler'], $this->received($red, $this->connection(TeamEnum::ADMIN), $this->room()));
        $this->assertSame(['cursor', 'ruler'], $this->received($red, $this->connection(TeamEnum::SPECTATOR), $this->room()));
    }

    public function test_personal_maps_stay_private(): void
    {
        $red = $this->connection(TeamEnum::RED, 1);
        $room = $this->room('war', ['isPlayerRoomMap' => true]);
        $this->assertSame([], $this->received($red, $this->connection(TeamEnum::RED, 2), $room));
        $this->assertSame(['cursor', 'ruler'], $this->received($red, $this->connection(TeamEnum::RED, 1), $room));
    }

    public function test_umpire_shares_only_the_ruler_and_only_on_request(): void
    {
        $admin = $this->connection(TeamEnum::ADMIN);
        $blue = $this->connection(TeamEnum::BLUE, 1);
        $this->assertSame([], $this->received($admin, $blue, $this->room()));
        $this->assertSame(['ruler'], $this->received($admin, $blue, $this->room(), true));
        $this->assertSame([], $this->received($this->connection(TeamEnum::RED, 2), $blue, $this->room(), true));
    }

    public function test_spectators_and_finished_games_relay_only_cursors(): void
    {
        $admin = $this->connection(TeamEnum::ADMIN);
        $this->assertSame(['cursor'], $this->received($this->connection(TeamEnum::SPECTATOR), $admin, $this->room()));
        $this->assertSame(['cursor'], $this->received($admin, $this->connection(TeamEnum::SPECTATOR), $this->room('end')));
        $this->assertSame([], $this->received($this->connection(TeamEnum::RED, 1), $admin, $this->room('end')));
    }
}
