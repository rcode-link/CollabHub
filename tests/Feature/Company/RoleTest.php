<?php

namespace Tests\Feature\Company;

use App\Models\PermissionDefinition;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class RoleTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_roles_index_hides_invisible_personal_roles(): void
    {
        $this->actingAsUser($this->companyAdmin());
        Role::factory()->create(['title' => 'Visible']);
        Role::factory()->create(['title' => 'Hidden', 'is_visible' => false]);

        $titles = collect($this->getJson('/api/v1/roles')->assertOk()->json())->pluck('title');

        $this->assertContains('Visible', $titles);
        $this->assertNotContains('Hidden', $titles);
    }

    public function test_role_can_be_created(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/roles', ['title' => 'Developers'])->assertNoContent();

        $this->assertDatabaseHas('roles', ['title' => 'Developers']);
    }

    public function test_role_requires_title(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/roles', [])->assertUnprocessable()->assertJsonValidationErrors('title');
    }

    public function test_role_show_includes_users_and_definitions(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $role = Role::factory()->create();

        $this->getJson("/api/v1/roles/{$role->id}")
            ->assertOk()
            ->assertJsonStructure(['id', 'title', 'users', 'definitions']);
    }

    public function test_updating_role_syncs_permissions_and_users_and_rebuilds_cache(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $project = Project::factory()->create();
        $role = Role::factory()->create();
        RoleResource::create(['role_id' => $role->id, 'resourcable_type' => Project::class, 'resourcable_id' => $project->id]);
        $member = $this->member();
        $viewProject = PermissionDefinition::where('slug', 'can-view-project')->firstOrFail();

        $this->putJson("/api/v1/roles/{$role->id}", [
            'title' => 'Renamed',
            'users' => [$member->id],
            'permissions' => [$viewProject->id],
        ])->assertOk();

        $this->assertSame('Renamed', $role->fresh()->title);
        $this->assertTrue($member->permissions()->pluck('permissions')->flatten()->contains("can-view-project.{$project->id}"));
    }

    public function test_locked_role_title_and_permissions_cannot_be_changed(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $role = Role::factory()->create(['title' => 'Admin', 'can_be_changed' => false]);
        $definition = PermissionDefinition::firstOrFail();

        $this->putJson("/api/v1/roles/{$role->id}", [
            'title' => 'Renamed',
            'permissions' => [$definition->id],
        ])->assertOk();

        $this->assertSame('Admin', $role->fresh()->title);
        $this->assertSame(0, $role->definitions()->count());
    }

    public function test_user_can_be_removed_from_role(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $role = Role::factory()->create();
        $member = $this->member();
        $role->users()->attach($member->id);

        $this->putJson("/api/v1/roles/detach/users/{$role->id}", ['user' => $member->id])->assertOk();

        $this->assertFalse($role->users()->whereKey($member->id)->exists());
    }

    public function test_resource_can_be_added_to_role(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $role = Role::factory()->create();
        $project = Project::factory()->create();

        $this->postJson("/api/v1/role/resources/{$role->id}", [
            'resource_type' => 'project',
            'resource' => $project->id,
        ])->assertNoContent();

        $this->assertDatabaseHas('role_resources', [
            'role_id' => $role->id,
            'resourcable_type' => Project::class,
            'resourcable_id' => $project->id,
        ]);

        $this->getJson("/api/v1/role/resources/{$role->id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.resourcable.id', $project->id);
    }

    public function test_add_resource_validates_resource_exists(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $role = Role::factory()->create();

        $this->postJson("/api/v1/role/resources/{$role->id}", [
            'resource_type' => 'project',
            'resource' => 999999,
        ])->assertUnprocessable()->assertJsonValidationErrors('resource');
    }

    public function test_get_resource_lists_accessible_projects_and_companies(): void
    {
        $project = Project::factory()->create(['name' => 'Apollo']);
        $user = $this->grant($this->companyAdmin(), $project, ['can-view-project']);
        $this->actingAsUser($user);

        $this->getJson('/api/v1/role/resources?resource_type=project')
            ->assertOk()
            ->assertJsonFragment(['value' => $project->id, 'name' => 'Apollo']);

        $this->getJson('/api/v1/role/resources?resource_type=company')
            ->assertOk()
            ->assertJsonFragment(['value' => $this->company()->id, 'name' => 'Test Company']);
    }

    public function test_changeable_role_can_be_deleted(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $role = Role::factory()->create();
        $role->users()->attach($this->member()->id);

        $this->deleteJson("/api/v1/roles/{$role->id}")->assertNoContent();

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
        $this->assertDatabaseMissing('user_role', ['role_id' => $role->id]);
    }

    public function test_locked_role_cannot_be_deleted(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $role = Role::factory()->create(['can_be_changed' => false]);

        $this->deleteJson("/api/v1/roles/{$role->id}")->assertForbidden();

        $this->assertDatabaseHas('roles', ['id' => $role->id]);
    }
}
