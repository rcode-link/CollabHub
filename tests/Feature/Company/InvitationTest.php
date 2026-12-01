<?php

namespace Tests\Feature\Company;

use App\Models\Invitations;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_admin_can_create_invitation_link(): void
    {
        $role = Role::factory()->create();
        $this->actingAsUser($this->companyAdmin());

        $url = $this->postJson('/api/v1/company/users/invite', [
            'number_of_invitations' => 5,
            'role' => $role->id,
        ])->assertOk()->json();

        $invitation = Invitations::firstOrFail();
        $this->assertSame(5, (int) $invitation->number_of_invitations);
        $this->assertSame($role->id, (int) $invitation->role_id);
        $this->assertSame($this->company()->id, (int) $invitation->company_id);
        $this->assertStringContainsString($invitation->key, $url);
        $this->assertStringContainsString('token=', $url);
    }

    public function test_invitation_link_can_have_expiry(): void
    {
        $this->freezeSecond();
        $this->actingAsUser($this->companyAdmin());

        $url = $this->postJson('/api/v1/company/users/invite', [
            'until' => now()->addDay()->toDateTimeString(),
        ])->assertOk()->json();

        $this->assertStringContainsString('expires='.now()->addDay()->timestamp, $url);
    }

    public function test_member_without_invite_permission_cannot_invite(): void
    {
        $this->actingAsUser($this->member());

        $this->postJson('/api/v1/company/users/invite')->assertForbidden();
        $this->assertDatabaseCount('invitations', 0);
    }

    public function test_admin_can_list_company_invitations(): void
    {
        $this->actingAsUser($this->companyAdmin());
        Invitations::factory()->count(2)->create([
            'company_id' => $this->company()->id,
            'registered' => ['a@example.com'],
        ]);

        $this->getJson('/api/v1/company/invite')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.registered_count', 1);
    }

    public function test_member_cannot_list_invitations(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/company/invite')->assertForbidden();
    }

    public function test_admin_can_delete_invitation(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invitation = Invitations::factory()->create(['company_id' => $this->company()->id]);

        $this->deleteJson("/api/v1/company/invite/{$invitation->id}")
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertModelMissing($invitation);
    }

    public function test_member_cannot_delete_invitation(): void
    {
        $this->actingAsUser($this->member());
        $invitation = Invitations::factory()->create(['company_id' => $this->company()->id]);

        $this->deleteJson("/api/v1/company/invite/{$invitation->id}")->assertForbidden();
        $this->assertModelExists($invitation);
    }
}
