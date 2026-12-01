<?php

namespace Tests\Feature\Security;

use App\Models\Board;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Event;
use App\Models\Invitations;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskType;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsProjects;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

/**
 * Each test asserts the secure behaviour the endpoint should have. They currently FAIL because
 * the endpoint performs no (or insufficient) authorization. Excluded from the default run via
 * the "security-gap" group; run with: php artisan test --group=security-gap
 */
#[Group('security-gap')]
class AuthorizationGapsTest extends TestCase
{
    use BuildsProjects;
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_member_cannot_grant_themselves_admin_role(): void
    {
        $admin = Role::factory()->create(['title' => 'Admin']);
        $member = $this->actingAsUser($this->member());

        $this->postJson('/api/v1/roles', ['title' => 'Mine'])->assertForbidden();
        $this->putJson("/api/v1/roles/{$admin->id}", ['users' => [$member->id]])->assertForbidden();
        $this->postJson("/api/v1/role/resources/{$admin->id}", ['resource_type' => 'company', 'resource' => $this->company()->id])->assertForbidden();
        $this->deleteJson("/api/v1/roles/{$admin->id}")->assertForbidden();
    }

    public function test_outsider_cannot_view_or_edit_tasks_of_foreign_project(): void
    {
        $task = Task::factory()->create(['task_id' => 'SEC-1', 'name' => 'Secret']);
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/tasks/SEC-1')->assertForbidden();
        $this->putJson('/api/v1/tasks/SEC-1', ['name' => 'Hacked'])->assertForbidden();
        $this->postJson('/api/v1/tasks/SEC-1/subscription')->assertForbidden();
        $this->assertSame('Secret', $task->fresh()->name);
    }

    public function test_outsider_cannot_move_tasks_on_foreign_boards(): void
    {
        ['project' => $project, 'sprint' => $sprint, 'done' => $done] = $this->projectWithBoard();
        $task = Task::factory()->create(['project_id' => $project->id]);
        $this->actingAsUser($this->member());

        $this->putJson('/api/v1/sprint/tasks', ['task_id' => $task->id, 'sprint_id' => $sprint->id])->assertForbidden();
        $this->putJson('/api/v1/tasks/change-status', ['task_id' => $task->id, 'sprint_id' => $sprint->id, 'status_id' => $done->id])->assertForbidden();
    }

    public function test_outsider_cannot_list_or_publicly_share_foreign_board(): void
    {
        ['project' => $project, 'board' => $board] = $this->projectWithBoard();
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/boards?project_id={$project->id}")->assertForbidden();
        $this->getJson("/api/v1/tasks-statuses?project_id={$project->id}&board_id={$board->id}")->assertForbidden();
        $this->postJson("/api/v1/boards/{$board->id}/share")->assertForbidden();
        $this->assertNull($board->fresh()->share_token);
    }

    public function test_only_webhook_creator_can_read_token_or_manage_it(): void
    {
        $creator = User::factory()->create();
        $webhook = Webhook::create(['name' => 'CI', 'token' => Webhook::generateToken(), 'created_by' => $creator->id]);
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/webhooks/{$webhook->id}")->assertForbidden();
        $this->postJson("/api/v1/webhooks/{$webhook->id}/regenerate-token")->assertForbidden();
        $this->putJson("/api/v1/webhooks/{$webhook->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->deleteJson("/api/v1/webhooks/{$webhook->id}")->assertForbidden();
    }

    public function test_outsider_cannot_view_private_calendar_event(): void
    {
        $event = Event::factory()->create(['summary' => 'Private 1:1']);
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/event/{$event->id}")->assertForbidden();
    }

    public function test_billing_master_data_requires_billing_permission(): void
    {
        $customer = Company::factory()->create(['is_costumer_company' => true]);
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/customers/{$customer->id}")->assertForbidden();
        $this->putJson("/api/v1/customers/{$customer->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->postJson('/api/v1/currency', ['currency' => 'EUR', 'iso' => '€', 'format' => 'de_DE'])->assertForbidden();
        $this->deleteJson('/api/v1/currency/'.Currency::factory()->create()->id)->assertForbidden();
        $this->postJson('/api/v1/billing-items', ['title' => 'Free money', 'price' => 1])->assertForbidden();
        $this->postJson('/api/v1/invoice/data', ['type' => 'note', 'data' => []])->assertForbidden();
    }

    public function test_task_types_require_admin_permission(): void
    {
        $type = TaskType::factory()->create();
        $this->actingAsUser($this->member());

        $this->postJson('/api/v1/task-types', ['title' => 'X'])->assertForbidden();
        $this->deleteJson("/api/v1/task-types/{$type->id}")->assertForbidden();
        $this->assertModelExists($type);
    }

    public function test_admin_cannot_delete_another_companys_invitation(): void
    {
        $foreign = Invitations::factory()->create(['company_id' => Company::factory()->create()->id]);
        $this->actingAsUser($this->companyAdmin());

        $this->deleteJson("/api/v1/company/invite/{$foreign->id}")->assertForbidden();
        $this->assertModelExists($foreign);
    }

    public function test_task_attachments_are_not_readable_by_outsiders(): void
    {
        $task = Task::factory()->create(['project_id' => Project::factory()->create()->id]);
        $media = $task->addMedia(UploadedFile::fake()->create('contract.pdf', 5))->toMediaCollection('default');
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/media/{$media->id}")->assertForbidden();
    }

    public function test_collaboration_endpoints_reject_requests_when_secret_is_not_configured(): void
    {
        config(['services.collaboration.secret' => null]);
        $file = \App\Models\File::factory()->create();
        Sanctum::actingAs(User::factory()->create());
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/v1/collaboration/documents/{$file->id}")->assertForbidden();
    }

    public function test_outsider_cannot_toggle_sharing_of_foreign_board(): void
    {
        $board = Board::factory()->create();
        $this->actingAsUser($this->member());

        $this->postJson("/api/v1/boards/{$board->id}/share")->assertForbidden();
        $this->deleteJson("/api/v1/boards/{$board->id}/share")->assertForbidden();
    }
}
