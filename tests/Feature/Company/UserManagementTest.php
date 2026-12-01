<?php

namespace Tests\Feature\Company;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_user_profile_can_be_viewed(): void
    {
        $this->actingAsUser($this->member());
        $manager = User::factory()->create();
        $user = User::factory()->create(['manager_id' => $manager->id]);

        $this->getJson("/api/v1/users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.manager.id', $manager->id);
    }

    public function test_deactivated_user_profile_is_still_viewable(): void
    {
        $this->actingAsUser($this->member());
        $user = User::factory()->create();
        $user->delete();

        $this->getJson("/api/v1/users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_viewing_missing_user_returns_404(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/users/999999')->assertNotFound();
    }

    public function test_admin_can_assign_manager(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $user = $this->member();
        $manager = $this->member();

        $this->putJson("/api/v1/users/{$user->id}", ['manager_id' => $manager->id])
            ->assertOk()
            ->assertJsonPath('data.manager.id', $manager->id);
    }

    public function test_member_cannot_assign_manager(): void
    {
        $this->actingAsUser($this->member());
        $user = $this->member();

        $this->putJson("/api/v1/users/{$user->id}", ['manager_id' => $user->id])->assertForbidden();
    }

    public function test_admin_can_deactivate_and_restore_user(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $user = $this->member();

        $this->deleteJson("/api/v1/users/{$user->id}", ['type' => 'deactivate'])->assertOk();
        $this->assertSoftDeleted($user);

        $this->deleteJson("/api/v1/users/{$user->id}", ['type' => 'restore'])->assertOk();
        $this->assertNotSoftDeleted($user);
    }

    public function test_admin_can_permanently_anonymise_user(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $user = $this->member();

        $this->deleteJson("/api/v1/users/{$user->id}", ['type' => 'delete'])->assertOk();

        $user = User::withTrashed()->findOrFail($user->id);
        $this->assertSame('deleted_user', $user->name);
        $this->assertStringStartsWith('deleted', $user->email);
        $this->assertNotNull($user->deleted_at);
    }

    public function test_anonymised_user_cannot_be_restored(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $user = $this->member();
        $this->deleteJson("/api/v1/users/{$user->id}", ['type' => 'delete'])->assertOk();

        $this->deleteJson("/api/v1/users/{$user->id}", ['type' => 'restore'])->assertForbidden();
    }

    public function test_member_cannot_deactivate_or_delete_users(): void
    {
        $this->actingAsUser($this->member());
        $user = $this->member();

        $this->deleteJson("/api/v1/users/{$user->id}", ['type' => 'deactivate'])->assertForbidden();
        $this->deleteJson("/api/v1/users/{$user->id}", ['type' => 'delete'])->assertForbidden();
        $this->assertNotSoftDeleted($user);
    }

    public function test_new_user_gets_personal_role_and_sandbox_chat(): void
    {
        $this->company();

        $user = User::factory()->create(['name' => 'Fresh Hire']);

        $this->assertDatabaseHas('roles', ['title' => 'Fresh Hire', 'is_visible' => false, 'can_be_changed' => false]);
        $this->assertDatabaseHas('chats', ['title' => 'Sandbox', 'chatable_id' => $this->company()->id]);
        $this->assertTrue($user->fresh()->load('roles')->roles()->withoutGlobalScopes()->exists());
    }
}
