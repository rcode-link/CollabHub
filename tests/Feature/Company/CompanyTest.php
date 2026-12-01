<?php

namespace Tests\Feature\Company;

use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class CompanyTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_index_returns_the_company_the_user_has_access_to(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->getJson('/api/v1/companies')
            ->assertOk()
            ->assertJsonPath('id', $this->company()->id)
            ->assertJsonPath('name', 'Test Company')
            ->assertJsonStructure(['avatar']);
    }

    public function test_index_returns_404_without_company_access(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/companies')->assertNotFound();
    }

    public function test_global_admin_can_view_company(): void
    {
        $admin = $this->member();
        $admin->forceFill(['role' => 'admin'])->save();
        $this->actingAsUser($admin);

        $this->getJson("/api/v1/companies/{$this->company()->id}")
            ->assertOk()
            ->assertJsonPath('id', $this->company()->id);
    }

    public function test_member_without_permission_cannot_view_company(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/companies/{$this->company()->id}")->assertForbidden();
    }

    public function test_company_admin_can_update_name_and_avatar(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson("/api/v1/companies/{$this->company()->id}", [
            'name' => 'Renamed Co',
            'avatar' => UploadedFile::fake()->image('logo.png'),
        ])->assertOk()->assertJsonPath('name', 'Renamed Co');

        $company = $this->company()->fresh();
        $this->assertSame('Renamed Co', $company->name);
        $this->assertNotNull($company->getFirstMedia('avatar'));
    }

    public function test_member_cannot_update_company(): void
    {
        $this->actingAsUser($this->member());

        $this->putJson("/api/v1/companies/{$this->company()->id}", ['name' => 'Hacked'])->assertForbidden();

        $this->assertSame('Test Company', $this->company()->fresh()->name);
    }

    public function test_user_cannot_update_a_company_they_have_no_role_in(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $otherCompany = Company::factory()->create(['name' => 'Other']);

        $this->putJson("/api/v1/companies/{$otherCompany->id}", ['name' => 'Hacked'])->assertForbidden();
    }

    public function test_organization_keys_lists_project_keys_user_can_access(): void
    {
        $visible = Project::factory()->create(['key' => 'VIS']);
        Project::factory()->create(['key' => 'HID']);
        $user = $this->grant($this->member(), $visible, ['can-view-project']);
        $this->actingAsUser($user);

        $this->getJson('/api/v1/get-organization-keys')
            ->assertOk()
            ->assertExactJson(['VIS']);
    }

    public function test_my_permissions_lists_granted_slugs(): void
    {
        $project = Project::factory()->create();
        $user = $this->grant($this->member(), $project, ['can-view-project', 'can-create-task']);
        $this->actingAsUser($user);

        $permissions = $this->getJson('/api/v1/permissions/my')->assertOk()->json();

        $this->assertEqualsCanonicalizing([
            "can-view-project.{$project->id}",
            "can-create-task.{$project->id}",
        ], $permissions);
    }

    public function test_permission_definitions_are_grouped_by_scope(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/permissions')
            ->assertOk()
            ->assertJsonStructure(['company', 'project']);

        $projectOnly = $this->getJson('/api/v1/permissions?scope[]=project')->assertOk()->json();
        $this->assertNotEmpty($projectOnly);
        $this->assertSame(['project'], array_values(array_unique(array_column($projectOnly, 'scope'))));
    }

    public function test_company_users_listing_requires_view_users_permission(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/company/users/{$this->company()->id}")->assertForbidden();
    }

    public function test_company_users_can_be_listed_and_searched(): void
    {
        $admin = $this->companyAdmin();
        $alice = User::factory()->create(['name' => 'Alice Wonder']);
        $alice->company()->attach($this->company()->id);
        $this->actingAsUser($admin);

        $this->getJson("/api/v1/company/users/{$this->company()->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson("/api/v1/company/users/{$this->company()->id}?user=Alice")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Alice Wonder');
    }
}
