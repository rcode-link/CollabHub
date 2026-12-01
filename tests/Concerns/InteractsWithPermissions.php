<?php

namespace Tests\Concerns;

use App\Events\ManagePermissionsEvent;
use App\Helpers\Enums\PermissionsScopes;
use App\Models\Company;
use App\Models\PermissionDefinition;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleResource;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\Model;
use Laravel\Sanctum\Sanctum;

/**
 * Builds users whose access is granted through the real role → definition → resource
 * permission pipeline, so tests exercise the same Gate checks as production.
 */
trait InteractsWithPermissions
{
    protected ?Company $company = null;

    protected function company(): Company
    {
        if ($this->company === null) {
            $this->seed(PermissionSeeder::class);

            $this->company = Company::factory()->create(['name' => 'Test Company']);
        }

        return $this->company;
    }

    /**
     * @return list<string>
     */
    protected function allSlugs(PermissionsScopes $scope): array
    {
        $this->company();

        return PermissionDefinition::query()->where('scope', $scope->value)->pluck('slug')->unique()->values()->all();
    }

    /**
     * Create a company member with no role permissions at all.
     */
    protected function member(): User
    {
        $user = User::factory()->create();
        $user->company()->attach($this->company()->id);

        return $user;
    }

    /**
     * Grant the given permission slugs on a resource (Company or Project) to the user.
     *
     * @param  list<string>  $slugs
     */
    protected function grant(User $user, Model $resource, array $slugs): User
    {
        $this->company();

        $role = Role::create([
            'title' => 'Role '.uniqid(),
            'is_visible' => true,
            'can_be_changed' => true,
        ]);
        $role->definitions()->attach(PermissionDefinition::query()->whereIn('slug', $slugs)->pluck('id'));
        $role->users()->attach($user->id);

        RoleResource::create([
            'role_id' => $role->id,
            'resourcable_type' => $resource::class,
            'resourcable_id' => $resource->id,
        ]);

        ManagePermissionsEvent::dispatch();

        return $user;
    }

    /**
     * A member holding every permission definition on the company, mirroring the seeded "Admin" role.
     */
    protected function companyAdmin(): User
    {
        return $this->grant($this->member(), $this->company(), array_merge(
            $this->allSlugs(PermissionsScopes::Company),
            $this->allSlugs(PermissionsScopes::Project),
        ));
    }

    /**
     * A member holding every project-scoped permission on the given project.
     */
    protected function projectAdmin(Project $project): User
    {
        return $this->grant($this->member(), $project, $this->allSlugs(PermissionsScopes::Project));
    }

    protected function actingAsUser(User $user): User
    {
        Sanctum::actingAs($user);

        return $user;
    }
}
