<?php

namespace Tests\Feature\Projects;

use App\Models\Project;
use App\Models\TaskRelation;
use App\Models\TaskType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class TaskMetadataTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsUser($this->companyAdmin());
    }

    public function test_task_type_crud(): void
    {
        $this->postJson('/api/v1/task-types', ['title' => 'Bug', 'colour' => '#ff0000'])->assertNoContent();
        $type = TaskType::where('title', 'Bug')->firstOrFail();

        $this->getJson('/api/v1/task-types')->assertOk()->assertJsonFragment(['title' => 'Bug']);

        $this->putJson("/api/v1/task-types/{$type->id}", ['title' => 'Defect', 'colour' => '#00ff00'])->assertNoContent();
        $this->assertSame('Defect', $type->fresh()->title);

        $this->deleteJson("/api/v1/task-types/{$type->id}")->assertNoContent();
        $this->assertModelMissing($type);
    }

    public function test_task_type_validation(): void
    {
        $this->postJson('/api/v1/task-types', ['colour' => '#toolongcolour'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'colour']);
    }

    public function test_task_relation_can_be_created_and_listed(): void
    {
        $project = Project::factory()->create();

        $this->postJson('/api/v1/task/relations', [
            'name' => 'blocks',
            'direction' => 'parent',
            'project_id' => $project->id,
            'can_parent_be_closed' => false,
        ])->assertNoContent();

        $this->assertDatabaseHas('task_relations', ['name' => 'blocks', 'project_id' => $project->id]);
        $this->getJson('/api/v1/task/relations')->assertOk()->assertJsonFragment(['name' => 'blocks']);
    }

    /**
     * Route parameter is {relation} but the controller type-hints $taskRelation, so implicit
     * binding never resolves and update/destroy act on an empty model while returning 204.
     */
    #[Group('known-bug')]
    public function test_task_relation_can_be_updated_and_deleted(): void
    {
        $relation = TaskRelation::factory()->create(['name' => 'blocks', 'direction' => 'parent']);

        $this->putJson("/api/v1/task/relations/{$relation->id}", ['name' => 'is blocked by', 'direction' => 'child'])->assertNoContent();
        $this->assertSame('child', $relation->fresh()->direction);

        $this->deleteJson("/api/v1/task/relations/{$relation->id}")->assertNoContent();
        $this->assertModelMissing($relation);
    }

    public function test_task_relation_validation(): void
    {
        $this->postJson('/api/v1/task/relations', ['direction' => 'sideways', 'project_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'direction', 'project_id']);
    }
}
