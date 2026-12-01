<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_view_their_profile(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonMissingPath('data.password');
    }

    public function test_user_can_update_profile_and_cache_is_cleared(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user')->assertOk();

        $this->putJson('/api/v1/user', [
            'name' => 'Renamed',
            'subscribe_to_all_tasks' => true,
        ])->assertNoContent();

        $this->assertSame('Renamed', $user->fresh()->name);
        $this->assertTrue($user->fresh()->subscribe_to_all_tasks);
        $this->getJson('/api/v1/user')->assertJsonPath('data.name', 'Renamed');
    }

    public function test_profile_email_must_be_unique(): void
    {
        $other = User::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/user', ['email' => $other->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_user_can_keep_their_own_email(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/user', ['email' => $user->email])->assertNoContent();
    }

    public function test_user_can_change_password(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/user/change-password', [
            'current_password' => 'Password_123',
            'password' => 'NewPassword_456',
            'password_confirmation' => 'NewPassword_456',
        ])->assertNoContent();

        $this->assertTrue(Hash::check('NewPassword_456', $user->fresh()->password));
    }

    public function test_change_password_requires_correct_current_password(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/user/change-password', [
            'current_password' => 'Wrong_pass123',
            'password' => 'NewPassword_456',
            'password_confirmation' => 'NewPassword_456',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    }

    public function test_new_password_cannot_equal_current_password(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/user/change-password', [
            'current_password' => 'Password_123',
            'password' => 'Password_123',
            'password_confirmation' => 'Password_123',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_user_can_upload_profile_picture(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/user/update-profile-picture', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 300, 300),
        ])->assertOk();

        $this->assertNotNull($user->fresh()->getFirstMedia('avatar'));
    }

    public function test_push_subscription_is_stored(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/push-notification', [
            'endpoint' => 'https://push.example.com/abc',
            'keys' => ['p256dh' => 'public-key', 'auth' => 'auth-token'],
        ])->assertNoContent();

        $this->assertDatabaseHas('push_subscriptions', [
            'subscribable_id' => $user->id,
            'endpoint' => 'https://push.example.com/abc',
        ]);
    }
}
