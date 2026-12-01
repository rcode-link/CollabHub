<?php

namespace Tests\Feature\Projects;

use App\Models\Board;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskStatuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsProjects;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class BoardAndSprintTest extends TestCase
{
    use BuildsProjects;
    use InteractsWithPermissions;
    use RefreshDatabase;

    private function projectWithTemplateStatuses(): Project
    {
        $project = Project::factory()->create();
        TaskStatuses::insert([
            ['title' => 'Open', 'order' => 0, 'open' => true, 'project_id' => $project->id],
            ['title' => 'Closed', 'order' => 1, 'open' => false, 'project_id' => $project->id],
        ]);

        return $project;
    }

    public function test_scrum_board_is_created_with_project_statuses_copied(): void
    {
        $project = $this->projectWithTemplateStatuses();
        $this->actingAsUser($this->projectAdmin($project));

        $this->postJson('/api/v1/boards', [
            'title' => 'Sprint board',
            'type' => 'scrum',
            'project_id' => $project->id,
        ])->assertNoContent();

        $board = Board::where('title', 'Sprint board')->firstOrFail();
        $this->assertSame(['Open', 'Closed'], TaskStatuses::whereBoardId($board->id)->orderBy('order')->pluck('title')->all());
        $this->assertSame(0, Sprint::whereBoardId($board->id)->count());
    }

    public function test_kanban_board_gets_an_active_sprint_automatically(): void
    {
        $project = $this->projectWithTemplateStatuses();
        $this->actingAsUser($this->projectAdmin($project));

        $this->postJson('/api/v1/boards', [
            'title' => 'Flow',
            'type' => 'kanban',
            'project_id' => $project->id,
        ])->assertNoContent();

        $board = Board::where('title', 'Flow')->firstOrFail();
        $sprint = Sprint::whereBoardId($board->id)->firstOrFail();
        $this->assertTrue($sprint->is_active);
    }

    /**
     * BoardCreatedEvent reads $board->name, but boards only have a "title" column.
     */
    #[Group('known-bug')]
    public function test_kanban_auto_sprint_is_named_after_board(): void
    {
        $project = $this->projectWithTemplateStatuses();
        $this->actingAsUser($this->projectAdmin($project));

        $this->postJson('/api/v1/boards', ['title' => 'Flow', 'type' => 'kanban', 'project_id' => $project->id])->assertNoContent();

        $this->assertSame('Flow', Sprint::firstOrFail()->title);
    }

    public function test_board_validation(): void
    {
        $project = Project::factory()->create();
        $this->actingAsUser($this->projectAdmin($project));

        $this->postJson('/api/v1/boards', ['project_id' => $project->id, 'type' => 'waterfall'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'type']);
    }

    public function test_board_creation_requires_permission(): void
    {
        $project = Project::factory()->create();
        $this->actingAsUser($this->grant($this->member(), $project, ['can-view-project']));

        $this->postJson('/api/v1/boards', ['title' => 'X', 'type' => 'scrum', 'project_id' => $project->id])->assertForbidden();
        $this->assertDatabaseCount('boards', 0);
    }

    public function test_boards_are_listed_per_project(): void
    {
        ['project' => $project, 'board' => $board] = $this->projectWithBoard();
        Board::factory()->create();
        $this->actingAsUser($this->projectAdmin($project));

        $this->getJson("/api/v1/boards?project_id={$project->id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $board->id);
    }

    public function test_board_can_be_shared_and_unshared(): void
    {
        ['project' => $project, 'board' => $board] = $this->projectWithBoard();
        $this->actingAsUser($this->projectAdmin($project));

        $token = $this->postJson("/api/v1/boards/{$board->id}/share")->assertOk()->json('share_token');
        $this->assertNotEmpty($token);
        $this->assertSame($token, $this->postJson("/api/v1/boards/{$board->id}/share")->json('share_token'));

        $this->deleteJson("/api/v1/boards/{$board->id}/share")->assertOk()->assertJsonPath('share_token', null);
        $this->assertNull($board->fresh()->share_token);
    }

    public function test_shared_board_is_publicly_readable_with_active_sprint_tasks(): void
    {
        ['project' => $project, 'board' => $board, 'sprint' => $sprint, 'todo' => $todo] = $this->projectWithBoard();
        $board->update(['share_token' => 'public-token']);
        $task = Task::factory()->create(['project_id' => $project->id, 'name' => 'Visible task']);
        $this->placeInSprint($task, $sprint, $todo);

        $this->getJson('/api/v1/shared/b/public-token')
            ->assertOk()
            ->assertJsonPath('title', $board->title)
            ->assertJsonPath('sprint.id', $sprint->id)
            ->assertJsonPath('statuses.0.title', 'To do')
            ->assertJsonPath('statuses.0.tasks.0.name', 'Visible task')
            ->assertJsonCount(0, 'statuses.1.tasks');
    }

    public function test_shared_board_without_sprint_returns_empty_statuses(): void
    {
        $board = Board::factory()->create(['share_token' => 'empty-token']);

        $this->getJson('/api/v1/shared/b/empty-token')
            ->assertOk()
            ->assertJsonPath('statuses', []);
    }

    public function test_unknown_share_token_returns_404(): void
    {
        $this->getJson('/api/v1/shared/b/nope')->assertNotFound();
    }

    public function test_sprint_can_be_created_and_activated(): void
    {
        ['project' => $project, 'board' => $board, 'sprint' => $current] = $this->projectWithBoard();
        $this->actingAsUser($this->projectAdmin($project));

        $response = $this->postJson('/api/v1/sprints', [
            'title' => 'Sprint 2',
            'duration' => 14,
            'board_id' => $board->id,
            'is_active' => true,
        ])->assertOk();

        $sprint = Sprint::findOrFail($response->json('id'));
        $this->assertTrue($sprint->is_active);
        $this->assertNotNull($sprint->start_time);
        $this->assertFalse($current->fresh()->is_active);
    }

    public function test_sprint_activation_deactivates_siblings(): void
    {
        ['project' => $project, 'board' => $board, 'sprint' => $current] = $this->projectWithBoard();
        $next = Sprint::factory()->create(['board_id' => $board->id, 'duration' => 7]);
        $this->actingAsUser($this->projectAdmin($project));

        $this->putJson("/api/v1/sprints/{$next->id}/activate")->assertOk();

        $this->assertTrue($next->fresh()->is_active);
        $this->assertFalse($current->fresh()->is_active);
        $this->assertStringStartsWith(now()->addDays(7)->toDateString(), $next->fresh()->end_time);
    }

    public function test_sprint_management_requires_board_permission(): void
    {
        ['project' => $project, 'board' => $board, 'sprint' => $sprint] = $this->projectWithBoard();
        $this->actingAsUser($this->grant($this->member(), $project, ['can-view-project']));

        $this->postJson('/api/v1/sprints', ['title' => 'S', 'duration' => 7, 'board_id' => $board->id])->assertForbidden();
        $this->putJson("/api/v1/sprints/{$sprint->id}/activate")->assertForbidden();
    }

    public function test_sprint_validation(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/sprints', ['board_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'duration', 'board_id']);
    }
}
