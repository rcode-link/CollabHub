<?php

namespace Tests\Feature\Projects;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskRelation;
use App\Models\TaskSprint;
use App\Models\TaskType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsProjects;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class TaskTest extends TestCase
{
    use BuildsProjects;
    use InteractsWithPermissions;
    use RefreshDatabase;

    private Project $project;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = Project::factory()->create(['key' => 'APL']);
        $this->user = $this->actingAsUser($this->projectAdmin($this->project));
    }

    /**
     * @return array<string, mixed>
     */
    private function taskPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Build the thing',
            'description' => json_encode(['type' => 'doc', 'content' => []]),
            'type_id' => TaskType::factory()->create()->id,
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
        ], $overrides);
    }

    private function task(array $attributes = []): Task
    {
        return Task::factory()->create(array_merge([
            'project_id' => $this->project->id,
            'created_by' => $this->user->id,
        ], $attributes));
    }

    public function test_task_is_created_with_sequential_key_and_chat(): void
    {
        $this->postJson('/api/v1/tasks', $this->taskPayload())->assertCreated();
        $this->postJson('/api/v1/tasks', $this->taskPayload(['name' => 'Second']))->assertCreated();

        $first = Task::where('name', 'Build the thing')->firstOrFail();
        $this->assertSame('APL-1', $first->task_id);
        $this->assertSame('APL-2', Task::where('name', 'Second')->value('task_id'));
        $this->assertSame(['type' => 'doc', 'content' => []], $first->description);
        $this->assertDatabaseHas('chats', ['chatable_type' => Task::class, 'chatable_id' => $first->id, 'title' => 'Build the thing']);
    }

    public function test_task_can_be_created_with_due_date_tags_assignee_and_files(): void
    {
        $this->postJson('/api/v1/tasks', $this->taskPayload([
            'user_id' => $this->user->id,
            'tags' => ['backend', 'urgent'],
            'due_date' => '2026-12-31',
            'file' => [UploadedFile::fake()->create('spec.pdf', 10, 'application/pdf')],
        ]))->assertCreated();

        $task = Task::firstOrFail();
        $this->assertSame($this->user->id, (int) $task->user_id);
        $this->assertSame(['backend', 'urgent'], $task->tags);
        $this->assertStringStartsWith('2026-12-31', $task->due_date);
        $this->assertCount(1, $task->getMedia('default'));
    }

    public function test_task_can_be_created_with_related_tasks(): void
    {
        $parent = $this->task();
        $child = $this->task();
        $parentRelation = TaskRelation::factory()->create(['project_id' => $this->project->id, 'direction' => 'parent']);
        $childRelation = TaskRelation::factory()->create(['project_id' => $this->project->id, 'direction' => 'child']);

        $this->postJson('/api/v1/tasks', $this->taskPayload([
            'related_tasks' => [
                ['task_id' => $child->id, 'task_relation_id' => $parentRelation->id],
                ['task_id' => $parent->id, 'task_relation_id' => $childRelation->id],
            ],
        ]))->assertCreated();

        $task = Task::where('name', 'Build the thing')->firstOrFail();
        $this->assertSame([$child->id], $task->children()->pluck('tasks.id')->all());
        $this->assertSame([$parent->id], $task->parents()->pluck('tasks.id')->all());
    }

    public function test_task_validation(): void
    {
        $this->postJson('/api/v1/tasks', ['project_id' => $this->project->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'type_id']);

        $this->postJson('/api/v1/tasks', $this->taskPayload(['user_id' => 999999, 'due_date' => 'not-a-date']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id', 'due_date']);
    }

    public function test_task_creation_requires_create_task_permission(): void
    {
        $this->actingAsUser($this->grant($this->member(), $this->project, ['can-view-project']));

        $this->postJson('/api/v1/tasks', $this->taskPayload())->assertForbidden();
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_index_returns_project_tasks_with_filters(): void
    {
        $bug = TaskType::factory()->create(['title' => 'Bug']);
        $this->task(['type_id' => $bug->id, 'user_id' => $this->user->id]);
        $this->task();
        $this->task(['project_id' => Project::factory()->create()->id]);

        $this->getJson("/api/v1/tasks?project_id={$this->project->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson("/api/v1/tasks?project_id={$this->project->id}&type_id={$bug->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/tasks?project_id={$this->project->id}&user_id={$this->user->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_index_is_paginated_by_ten(): void
    {
        foreach (range(1, 12) as $i) {
            $this->task();
        }

        $this->getJson("/api/v1/tasks?project_id={$this->project->id}")
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.total', 12);
    }

    public function test_index_requires_view_permission(): void
    {
        $other = Project::factory()->create();

        $this->getJson("/api/v1/tasks?project_id={$other->id}")->assertForbidden();
    }

    public function test_search_matches_name_and_key(): void
    {
        $this->task(['name' => 'Fix login redirect', 'task_id' => 'APL-7']);
        $this->task(['name' => 'Other']);

        $this->getJson("/api/v1/tasks/search?project_id={$this->project->id}&search=login")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/tasks/search?project_id={$this->project->id}&search=APL-7")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_task_can_be_shown_by_key(): void
    {
        $task = $this->task(['task_id' => 'APL-42', 'name' => 'Answer']);

        $this->getJson('/api/v1/tasks/APL-42')
            ->assertOk()
            ->assertJsonPath('data.id', $task->id)
            ->assertJsonPath('data.name', 'Answer');

        $this->getJson('/api/v1/tasks/APL-404')->assertNotFound();
    }

    public function test_task_update_changes_fields_and_chat_title(): void
    {
        $task = $this->task(['task_id' => 'APL-1']);
        $task->chat()->create(['title' => $task->name]);

        $this->putJson('/api/v1/tasks/APL-1', [
            'name' => 'Renamed',
            'tags' => ['ui'],
            'due_date' => '2027-01-15',
        ])->assertOk()->assertJsonPath('name', 'Renamed');

        $task->refresh();
        $this->assertSame(['ui'], $task->tags);
        $this->assertStringStartsWith('2027-01-15', $task->due_date);
        $this->assertSame('Renamed', $task->chat->title);
    }

    public function test_task_update_syncs_related_tasks(): void
    {
        $task = $this->task(['task_id' => 'APL-1']);
        $old = $this->task();
        $new = $this->task();
        $relation = TaskRelation::factory()->create(['project_id' => $this->project->id, 'direction' => 'parent']);
        $task->children()->attach($old->id, ['task_relation_id' => $relation->id]);

        $this->putJson('/api/v1/tasks/APL-1', [
            'related_tasks' => [['task_id' => $new->id, 'task_relation_id' => $relation->id]],
        ])->assertOk();

        $this->assertSame([$new->id], $task->children()->pluck('tasks.id')->all());
    }

    public function test_relations_endpoint_returns_children_and_parents(): void
    {
        $task = $this->task(['task_id' => 'APL-1']);
        $child = $this->task();
        $relation = TaskRelation::factory()->create(['project_id' => $this->project->id, 'name' => 'blocks']);
        $task->children()->attach($child->id, ['task_relation_id' => $relation->id]);

        $this->getJson("/api/v1/task/load/APL-1/relations?project_id={$this->project->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $child->id);
    }

    public function test_user_can_subscribe_and_unsubscribe_to_task(): void
    {
        $task = $this->task(['task_id' => 'APL-1']);

        $this->postJson('/api/v1/tasks/APL-1/subscription')->assertOk()->assertJsonPath('subscribed', true);
        $chat = Chat::where('chatable_type', Task::class)->where('chatable_id', $task->id)->firstOrFail();
        $this->assertTrue($chat->users()->whereKey($this->user->id)->exists());

        $this->deleteJson('/api/v1/tasks/APL-1/subscription')->assertOk()->assertJsonPath('subscribed', false);
        $this->assertFalse($chat->users()->whereKey($this->user->id)->exists());
    }

    public function test_task_can_be_added_to_sprint_in_first_status(): void
    {
        ['sprint' => $sprint, 'todo' => $todo] = $this->projectWithBoard();
        $task = $this->task();
        $task->chat()->create(['title' => $task->name]);

        $this->putJson('/api/v1/sprint/tasks', ['task_id' => $task->id, 'sprint_id' => $sprint->id])->assertNoContent();

        $this->assertDatabaseHas('task_sprint', ['task_id' => $task->id, 'sprint_id' => $sprint->id, 'task_status_id' => $todo->id]);
        $this->assertTrue(ChatMessage::where('chat_id', $task->chat->id)->exists());
    }

    public function test_moving_task_to_another_sprint_replaces_previous_placement(): void
    {
        ['sprint' => $first, 'todo' => $todo] = $this->projectWithBoard();
        ['sprint' => $second] = $this->projectWithBoard();
        $task = $this->task();
        $this->placeInSprint($task, $first, $todo);

        $this->putJson('/api/v1/sprint/tasks', ['task_id' => $task->id, 'sprint_id' => $second->id])->assertNoContent();

        $this->assertSame([$second->id], TaskSprint::whereTaskId($task->id)->pluck('sprint_id')->all());
    }

    public function test_task_can_be_removed_from_sprint(): void
    {
        ['sprint' => $sprint, 'todo' => $todo] = $this->projectWithBoard();
        $task = $this->task();
        $this->placeInSprint($task, $sprint, $todo);

        $this->deleteJson('/api/v1/sprint/tasks', ['task_id' => $task->id, 'sprint_id' => $sprint->id])->assertNoContent();

        $this->assertDatabaseMissing('task_sprint', ['task_id' => $task->id]);
    }

    public function test_sprint_endpoints_validate_ids(): void
    {
        $this->putJson('/api/v1/sprint/tasks', ['task_id' => 999, 'sprint_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task_id', 'sprint_id']);
    }

    public function test_tasks_for_sprint_lists_tasks_in_sprint(): void
    {
        ['project' => $project, 'sprint' => $sprint, 'todo' => $todo] = $this->projectWithBoard();
        $inSprint = Task::factory()->create(['project_id' => $project->id]);
        Task::factory()->create(['project_id' => $project->id]);
        $this->placeInSprint($inSprint, $sprint, $todo);

        $this->getJson("/api/v1/sprint/tasks?sprint_id={$sprint->id}&project_id={$project->id}&in_sprint=true")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inSprint->id);
    }

    /**
     * FilterTasks adds whereHas(sprint_id) whenever sprint_id is present, which contradicts
     * the controller's whereDoesntHave and makes the backlog always empty.
     */
    #[Group('known-bug')]
    public function test_tasks_for_sprint_lists_backlog_tasks_not_in_sprint(): void
    {
        ['project' => $project, 'sprint' => $sprint, 'todo' => $todo] = $this->projectWithBoard();
        $inSprint = Task::factory()->create(['project_id' => $project->id]);
        $backlog = Task::factory()->create(['project_id' => $project->id]);
        $this->placeInSprint($inSprint, $sprint, $todo);

        $this->getJson("/api/v1/sprint/tasks?sprint_id={$sprint->id}&project_id={$project->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $backlog->id);
    }

    public function test_changing_status_moves_task_and_posts_chat_message(): void
    {
        ['sprint' => $sprint, 'todo' => $todo, 'done' => $done] = $this->projectWithBoard();
        $task = $this->task();
        $chat = $task->chat()->create(['title' => $task->name]);
        $this->placeInSprint($task, $sprint, $todo);

        $this->putJson('/api/v1/tasks/change-status', [
            'task_id' => $task->id,
            'sprint_id' => $sprint->id,
            'status_id' => $done->id,
        ])->assertNoContent();

        $this->assertDatabaseHas('task_sprint', ['task_id' => $task->id, 'task_status_id' => $done->id]);
        $message = ChatMessage::where('chat_id', $chat->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString('Status changed from \"To do\" to \"Done\"', json_encode($message->message));
    }

    public function test_change_status_requires_task_and_status(): void
    {
        $this->putJson('/api/v1/tasks/change-status', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task_id', 'status_id']);
    }
}
