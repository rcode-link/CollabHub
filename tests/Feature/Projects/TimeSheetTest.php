<?php

namespace Tests\Feature\Projects;

use App\Models\Project;
use App\Models\Task;
use App\Models\TimeSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class TimeSheetTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private Project $project;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = Project::factory()->create();
        $this->task = Task::factory()->create(['project_id' => $this->project->id]);
    }

    public function test_user_can_log_time_on_task(): void
    {
        $user = $this->actingAsUser($this->grant($this->member(), $this->project, ['can-view-project']));

        $this->postJson('/api/v1/time-sheet', [
            'start' => '2026-11-18 09:00:00',
            'end' => '2026-11-18 11:30:00',
            'project_id' => $this->project->id,
            'task_id' => $this->task->id,
        ])->assertOk();

        $this->assertDatabaseHas('time_sheets', ['user_id' => $user->id, 'task_id' => $this->task->id]);
    }

    public function test_logging_time_requires_task_in_project(): void
    {
        $this->actingAsUser($this->grant($this->member(), $this->project, ['can-view-project']));
        $foreignTask = Task::factory()->create();

        $this->postJson('/api/v1/time-sheet', [
            'start' => '2026-11-18 09:00:00',
            'end' => '2026-11-18 10:00:00',
            'project_id' => $this->project->id,
            'task_id' => $foreignTask->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('task_id');
    }

    public function test_logging_time_requires_project_access(): void
    {
        $this->actingAsUser($this->member());

        $this->postJson('/api/v1/time-sheet', [
            'start' => '2026-11-18 09:00:00',
            'end' => '2026-11-18 10:00:00',
            'project_id' => $this->project->id,
            'task_id' => $this->task->id,
        ])->assertForbidden();
    }

    public function test_user_sees_only_their_own_entries(): void
    {
        $user = $this->actingAsUser($this->grant($this->member(), $this->project, ['can-view-project']));
        TimeSheet::factory()->create(['user_id' => $user->id, 'task_id' => $this->task->id]);
        TimeSheet::factory()->create(['task_id' => $this->task->id]);

        $this->getJson("/api/v1/time-sheet?project_id={$this->project->id}&task_id={$this->task->id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.user_id', $user->id);
    }

    public function test_user_with_see_all_permission_sees_everyones_entries(): void
    {
        $this->actingAsUser($this->grant($this->member(), $this->project, ['can-view-project', 'can-see-all-time-sheet']));
        TimeSheet::factory()->count(3)->create(['task_id' => $this->task->id]);

        $this->getJson("/api/v1/time-sheet?project_id={$this->project->id}&task_id={$this->task->id}")
            ->assertOk()
            ->assertJsonCount(3);
    }

    public function test_user_can_delete_own_entry_only(): void
    {
        $user = $this->actingAsUser($this->grant($this->member(), $this->project, ['can-view-project']));
        $mine = TimeSheet::factory()->create(['user_id' => $user->id, 'task_id' => $this->task->id]);
        $theirs = TimeSheet::factory()->create(['task_id' => $this->task->id]);

        $this->deleteJson("/api/v1/time-sheet/{$mine->id}")->assertNoContent();
        $this->deleteJson("/api/v1/time-sheet/{$theirs->id}")->assertForbidden();

        $this->assertModelMissing($mine);
        $this->assertModelExists($theirs);
    }
}
