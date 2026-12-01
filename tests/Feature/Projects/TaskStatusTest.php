<?php

namespace Tests\Feature\Projects;

use App\Models\TaskStatuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsProjects;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class TaskStatusTest extends TestCase
{
    use BuildsProjects;
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_statuses_are_listed_for_board_in_order(): void
    {
        ['project' => $project, 'board' => $board] = $this->projectWithBoard();
        $this->actingAsUser($this->projectAdmin($project));

        $this->getJson("/api/v1/tasks-statuses?project_id={$project->id}&board_id={$board->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'To do')
            ->assertJsonPath('data.1.title', 'Done');
    }

    public function test_status_can_be_created(): void
    {
        ['project' => $project, 'board' => $board] = $this->projectWithBoard();
        $this->actingAsUser($this->projectAdmin($project));

        $this->postJson('/api/v1/tasks-statuses', [
            'title' => 'Review',
            'color' => '#123456',
            'project_id' => $project->id,
            'board_id' => $board->id,
        ])->assertNoContent();

        $this->assertDatabaseHas('task_statuses', ['title' => 'Review', 'board_id' => $board->id]);
    }

    public function test_status_color_is_limited_to_hex_length(): void
    {
        ['project' => $project, 'board' => $board] = $this->projectWithBoard();
        $this->actingAsUser($this->projectAdmin($project));

        $this->postJson('/api/v1/tasks-statuses', [
            'title' => 'Review',
            'color' => '#12345678',
            'project_id' => $project->id,
            'board_id' => $board->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('color');
    }

    public function test_status_can_be_renamed_and_closed(): void
    {
        ['project' => $project, 'todo' => $todo] = $this->projectWithBoard();
        $this->actingAsUser($this->projectAdmin($project));

        $this->putJson("/api/v1/tasks-statuses/{$todo->id}", ['title' => 'Backlog', 'open' => false])->assertNoContent();

        $this->assertSame('Backlog', $todo->fresh()->title);
        $this->assertFalse((bool) $todo->fresh()->open);
    }

    public function test_reordering_swaps_positions(): void
    {
        ['project' => $project, 'todo' => $todo, 'done' => $done] = $this->projectWithBoard();
        $this->actingAsUser($this->projectAdmin($project));

        $this->putJson("/api/v1/tasks-statuses/{$done->id}", ['order' => 1])->assertNoContent();

        $this->assertSame(1, (int) $done->fresh()->order);
        $this->assertSame(2, (int) $todo->fresh()->order);
    }

    public function test_status_changes_require_update_board_permission(): void
    {
        ['project' => $project, 'board' => $board, 'todo' => $todo] = $this->projectWithBoard();
        $this->actingAsUser($this->grant($this->member(), $project, ['can-view-project']));

        $this->postJson('/api/v1/tasks-statuses', ['title' => 'X', 'project_id' => $project->id, 'board_id' => $board->id])->assertForbidden();
        $this->putJson("/api/v1/tasks-statuses/{$todo->id}", ['title' => 'Hacked'])->assertForbidden();

        $this->assertSame(2, TaskStatuses::count());
        $this->assertSame('To do', $todo->fresh()->title);
    }
}
