<?php

namespace Tests\Unit;

use App\Enums\TeamEnum;
use App\Models\Connection;
use App\Models\Room;
use App\Socket\Actions\RelayEphemeralMessagesAction as Relay;
use App\Socket\Actions\SpawnZoneSharingAction as Sharing;
use App\Socket\Actions\UmpirePaintCopyAction;
use Tests\TestCase;

class SpawnZoneSharingActionTest extends TestCase
{
    private const IN = ['x' => 5, 'y' => 5];
    private const OUT = ['x' => 50, 'y' => 5];

    private function room(string $stage = 'planning', array $options = []): Room
    {
        return (new Room())->forceFill(['stage' => $stage, 'options' => $options + ['perTeamSettings' => [
            'red' => ['spawns' => [['from' => ['x' => 0, 'y' => 0], 'to' => ['x' => 10, 'y' => 10]]]],
        ]]]);
    }

    private function connection(TeamEnum $team, ?int $userId = null): Connection
    {
        $connection = new Connection();
        $connection->team = $team;
        $connection->room_map_user_id = $userId;
        return $connection;
    }

    private function received(string $type, array $data, Room $room, TeamEnum $to = TeamEnum::RED): ?array
    {
        $messages = [['type' => $type, 'data' => $data]];
        $visible = Relay::visibleTo($this->connection($to), $messages, $this->connection(TeamEnum::ADMIN), $room);
        return $visible[0]['data'] ?? null;
    }

    public function test_cursor_is_cut_to_the_spawn_zone(): void
    {
        $in = ['t' => 0, 'pos' => self::IN];
        $out = ['t' => 50, 'pos' => self::OUT];

        $inside = ['frames' => [$in], 'pos' => self::IN];
        $this->assertSame($inside, $this->received('cursor', $inside, $this->room()));

        $leaving = $this->received('cursor', ['frames' => [$in, $out], 'pos' => self::IN], $this->room());
        $this->assertSame([[$in], 50], [$leaving['frames'], $leaving['hiddenAt']]);

        $outside = $this->received('cursor', ['frames' => [$out], 'pos' => self::OUT], $this->room());
        $this->assertSame(['frames' => [], 'hiddenAt' => 0], $outside);

        $entering = $this->received('cursor', ['frames' => [['t' => 0] + $out, ['t' => 50] + $in], 'pos' => self::OUT], $this->room());
        $this->assertSame(self::IN, $entering['pos']);
        $this->assertArrayNotHasKey('hiddenAt', $entering);
    }

    public function test_only_the_owner_of_the_zone_sees_it_and_only_while_planning(): void
    {
        $cursor = ['frames' => [['t' => 0, 'pos' => self::IN]], 'pos' => self::IN];
        $this->assertNull($this->received('cursor', $cursor, $this->room(), TeamEnum::BLUE));
        $this->assertNull($this->received('cursor', $cursor, $this->room('war')));
    }

    public function test_ruler_never_carries_points_outside(): void
    {
        $ruler = ['id' => '1', 'points' => [self::IN], 'preview' => self::IN, 'path' => [], 'addedAt' => [0]];
        $this->assertSame($ruler, $this->received('ruler', $ruler, $this->room()));

        $looseEnd = ['preview' => self::OUT, 'path' => [['t' => 0, 'pos' => self::OUT]]] + $ruler;
        $cut = $this->received('ruler', $looseEnd, $this->room());
        $this->assertSame([[self::IN], null, []], [$cut['points'], $cut['preview'], $cut['path']]);

        $recalled = $this->received('ruler', ['points' => [self::IN, self::OUT]] + $ruler, $this->room());
        $this->assertSame([[], null, 0], [$recalled['points'], $recalled['preview'], $recalled['removedAt']]);

        $removed = ['points' => [], 'preview' => null, 'addedAt' => [], 'removedAt' => 20] + $ruler;
        $this->assertSame(20, $this->received('ruler', $removed, $this->room())['removedAt']);
    }

    public function test_selection_is_cut_to_own_units_and_a_frame_inside(): void
    {
        $frame = ['from' => self::IN, 'to' => self::IN, 'path' => [['t' => 0, 'pos' => self::IN]]];
        $selection = ['units' => ['red' => ['r'], 'blue' => ['b']], 'frame' => $frame];

        $inside = $this->received('selection', $selection, $this->room());
        $this->assertSame([['red' => ['r']], $frame], [$inside['units'], $inside['frame']]);

        foreach ([['to' => self::OUT], ['path' => [['t' => 0, 'pos' => self::OUT]]]] as $outside) {
            $cut = $this->received('selection', ['frame' => $outside + $frame] + $selection, $this->room());
            $this->assertNull($cut['frame']);
        }
        $this->assertNull($this->received('selection', $selection, $this->room('war')));
    }

    public function test_paint_is_shared_when_the_whole_stroke_is_inside(): void
    {
        $this->assertSame(['red'], Sharing::paintTeams($this->room(), ['points' => [1, 1, 10, 10]]));
        $this->assertSame([], Sharing::paintTeams($this->room(), ['points' => [1, 1, 11, 10]]));
        $this->assertSame([], Sharing::paintTeams($this->room('war'), ['points' => [1, 1, 10, 10]]));
        $this->assertSame([], Sharing::paintTeams($this->room(), ['points' => []]));
    }

    public function test_paint_board_follows_personal_maps(): void
    {
        $red = $this->connection(TeamEnum::RED, 7);
        $personal = ['isPlayerRoomMap' => true];
        $shared = $personal + ['sharedPlanningRoom' => true];
        $this->assertSame('red', UmpirePaintCopyAction::board($this->room(), $red));
        $this->assertSame('red:7', UmpirePaintCopyAction::board($this->room('planning', $personal), $red));
        $this->assertSame('red', UmpirePaintCopyAction::board($this->room('planning', $shared), $red));
        $this->assertSame('admin', UmpirePaintCopyAction::board($this->room(), $this->connection(TeamEnum::ADMIN)));
    }
}
