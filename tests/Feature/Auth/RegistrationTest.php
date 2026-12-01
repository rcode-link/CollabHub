<?php

namespace Tests\Feature\Auth;

use App\Models\Invitations;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(Invitations $invitation, array $overrides = []): array
    {
        return array_merge([
            'id' => $invitation->key,
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'Password_123',
            'password_confirmation' => 'Password_123',
        ], $overrides);
    }

    public function test_user_registers_through_invitation_and_joins_company_and_role(): void
    {
        $role = Role::factory()->create();
        $invitation = Invitations::factory()->create([
            'company_id' => $this->company()->id,
            'role_id' => $role->id,
        ]);

        $this->postJson('/api/v1/register', $this->payload($invitation))
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertTrue($user->company()->whereKey($this->company()->id)->exists());
        $this->assertTrue($role->users()->whereKey($user->id)->exists());
        $this->assertSame(['new@example.com'], $invitation->fresh()->registered);
    }

    public function test_invitation_cannot_be_used_more_times_than_allowed(): void
    {
        $invitation = Invitations::factory()->create([
            'company_id' => $this->company()->id,
            'number_of_invitations' => 1,
            'registered' => ['first@example.com'],
        ]);

        $this->postJson('/api/v1/register', $this->payload($invitation))->assertUnprocessable();

        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
    }

    public function test_registration_with_unknown_invitation_fails(): void
    {
        $this->postJson('/api/v1/register', [
            'id' => 'does-not-exist',
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'Password_123',
            'password_confirmation' => 'Password_123',
        ])->assertUnprocessable()->assertJsonValidationErrors('id');
    }

    public function test_registration_enforces_password_rules(): void
    {
        $invitation = Invitations::factory()->create(['company_id' => $this->company()->id]);

        foreach (['short1!A', 'nouppercase1!', 'NoDigits!!', 'NoSpecial123', 'Password_123x'] as $index => $password) {
            $response = $this->postJson('/api/v1/register', $this->payload($invitation, [
                'email' => "user{$index}@example.com",
                'password' => $password,
                'password_confirmation' => 'Password_123',
            ]));

            $response->assertUnprocessable()->assertJsonValidationErrors('password');
        }
    }

    public function test_registration_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'new@example.com']);
        $invitation = Invitations::factory()->create(['company_id' => $this->company()->id]);

        $this->postJson('/api/v1/register', $this->payload($invitation))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_invitation_key_is_generated_automatically(): void
    {
        $invitation = Invitations::factory()->create(['company_id' => $this->company()->id]);

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $invitation->key);
    }
}
