<?php

namespace Tests\Unit;

use App\Socket\Actions\PlanningBoardSyncAction;
use PHPUnit\Framework\TestCase;

class PlanningBoardSyncActionTest extends TestCase
{
    public function test_the_first_author_is_kept_when_a_teammate_edits_the_unit(): void
    {
        $authorId = PlanningBoardSyncAction::pickUnitAuthorId(
            ['id' => 'red-line', 'roomMapUserId' => 8],
            ['id' => 'red-line', 'roomMapUserId' => 3],
            8,
        );

        $this->assertSame(3, $authorId);
    }

    public function test_a_new_unit_keeps_the_id_stamped_by_its_creator(): void
    {
        $authorId = PlanningBoardSyncAction::pickUnitAuthorId(
            ['id' => 'red-line', 'roomMapUserId' => 3],
            null,
            8,
        );

        $this->assertSame(3, $authorId);
    }

    public function test_a_unit_without_an_author_falls_back_to_the_board_that_created_it(): void
    {
        $authorId = PlanningBoardSyncAction::pickUnitAuthorId(
            ['id' => 'red-line'],
            null,
            3,
        );

        $this->assertSame(3, $authorId);
    }

    public function test_shared_planning_freeze_keeps_the_creator_on_the_newer_copy(): void
    {
        $merged = PlanningBoardSyncAction::mergeSharedPlanningUnitData(
            ['id' => 'red-line', 'pos' => ['x' => 1, 'y' => 1], 'roomMapUserId' => 3],
            ['id' => 'red-line', 'pos' => ['x' => 9, 'y' => 9], 'roomMapUserId' => 8],
        );

        $this->assertSame(3, $merged['roomMapUserId']);
        $this->assertSame(['x' => 9, 'y' => 9], $merged['pos']);
    }

    public function test_shared_planning_freeze_recovers_an_author_the_newer_copy_lost(): void
    {
        $merged = PlanningBoardSyncAction::mergeSharedPlanningUnitData(
            ['id' => 'red-line', 'roomMapUserId' => 3],
            ['id' => 'red-line', 'pos' => ['x' => 9, 'y' => 9]],
        );

        $this->assertSame(3, $merged['roomMapUserId']);
    }

    public function test_the_umpire_copy_keeps_the_angle(): void
    {
        $copy = (new \App\Services\RoomMapItemsService())->buildUnitCopy(
            ['id' => 'red-line', 'type' => 'infantry', 'team' => 'red', 'angle' => 1.5],
            \App\Enums\TeamEnum::RED,
            3,
        );

        $this->assertSame(1.5, $copy['angle']);
    }
}
