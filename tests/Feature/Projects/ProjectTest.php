<?php

namespace Tests\Feature\Projects;

use App\Models\File;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStatuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_index_lists_only_projects_user_can_access(): void
    {
        $visible = Project::factory()->create(['name' => 'Visible']);
        Project::factory()->create(['name' => 'Hidden']);
        $this->actingAsUser($this->grant($this->member(), $visible, ['can-view-project']));

        $this->getJson('/api/v1/projects')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Visible');
    }

    public function test_company_admin_can_create_project_with_normalised_key(): void
    {
        TaskStatuses::insert(['title' => 'Template', 'order' => 0, 'open' => true]);
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/projects', [
            'name' => 'Apollo',
            'key' => 'apollo x',
        ])->assertOk()->assertJsonPath('key', 'APOLLO-X');

        $project = Project::where('name', 'Apollo')->firstOrFail();
        $this->assertDatabaseHas('task_statuses', ['title' => 'Template', 'project_id' => $project->id]);
    }

    public function test_creator_gains_access_to_new_project(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $id = $this->postJson('/api/v1/projects', ['name' => 'Apollo', 'key' => 'APL'])->assertOk()->json('id');

        $this->getJson("/api/v1/projects/{$id}")->assertOk()->assertJsonPath('name', 'Apollo');
        $this->getJson('/api/v1/projects')->assertJsonPath('data.0.id', $id);
    }

    public function test_member_without_permission_cannot_create_project(): void
    {
        $this->actingAsUser($this->member());

        $this->postJson('/api/v1/projects', ['name' => 'Apollo', 'key' => 'APL']);

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_project_validation(): void
    {
        $this->actingAsUser($this->companyAdmin());
        Project::factory()->create(['key' => 'TAKEN']);

        $this->postJson('/api/v1/projects', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'key']);

        $this->postJson('/api/v1/projects', ['name' => 'Dup', 'key' => 'TAKEN'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('key');
    }

    public function test_project_can_be_viewed_with_permission(): void
    {
        $project = Project::factory()->create();
        $this->actingAsUser($this->grant($this->member(), $project, ['can-view-project']));

        $this->getJson("/api/v1/projects/{$project->id}")->assertOk()->assertJsonPath('id', $project->id);
    }

    public function test_project_cannot_be_viewed_without_permission(): void
    {
        $project = Project::factory()->create();
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/projects/{$project->id}")->assertForbidden();
    }

    public function test_project_delete_removes_tasks_documents_and_access(): void
    {
        $project = Project::factory()->create();
        $user = $this->projectAdmin($project);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);
        $file = File::factory()->create(['entity_type' => Project::class, 'entity_id' => $project->id, 'created_by' => $user->id]);
        $this->actingAsUser($user);

        $this->deleteJson("/api/v1/projects/{$project->id}")->assertNoContent();

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
        $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
        $this->assertDatabaseMissing('files', ['id' => $file->id]);
        $this->assertDatabaseMissing('role_resources', ['resourcable_type' => Project::class, 'resourcable_id' => $project->id]);
    }

    public function test_project_cannot_be_deleted_without_permission(): void
    {
        $project = Project::factory()->create();
        $this->actingAsUser($this->grant($this->member(), $project, ['can-view-project']));

        $this->deleteJson("/api/v1/projects/{$project->id}")->assertForbidden();

        $this->assertModelExists($project);
    }

    public function test_project_users_lists_members_with_access(): void
    {
        $project = Project::factory()->create();
        $alice = $this->grant($this->member(), $project, ['can-view-project']);
        $alice->update(['name' => 'Alice']);
        $this->member();
        $this->actingAsUser($alice);

        $this->getJson("/api/v1/users/project?project_id={$project->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alice->id);
    }

    public function test_project_users_requires_existing_project(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/users/project?project_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('project_id');
    }
}
