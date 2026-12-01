<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = User::factory()->create(['email' => 'jane@example.com']);

        $response = $this->postJson('/api/v1/login', [
            'email' => 'jane@example.com',
            'password' => 'Password_123',
        ]);

        $response->assertOk()->assertJsonStructure(['data' => ['plainTextToken']]);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::factory()->create(['email' => 'jane@example.com']);

        $this->postJson('/api/v1/login', [
            'email' => 'jane@example.com',
            'password' => 'Wrong_password1',
        ])->assertUnauthorized();
    }

    public function test_login_fails_for_unknown_email(): void
    {
        $this->postJson('/api/v1/login', [
            'email' => 'nobody@example.com',
            'password' => 'Password_123',
        ])->assertUnauthorized();
    }

    public function test_login_validates_input(): void
    {
        $this->postJson('/api/v1/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);

        $this->postJson('/api/v1/login', ['email' => 'not-an-email', 'password' => 'short'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_issued_token_authenticates_api_requests(): void
    {
        User::factory()->create(['email' => 'jane@example.com']);

        $token = $this->postJson('/api/v1/login', [
            'email' => 'jane@example.com',
            'password' => 'Password_123',
        ])->json('data.plainTextToken');

        $this->withToken($token)->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('data.email', 'jane@example.com');
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/logout')->assertNoContent();

        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_guest_is_rejected_from_protected_routes(): void
    {
        foreach (['/api/v1/user', '/api/v1/projects', '/api/v1/chats', '/api/v1/calendar', '/api/v1/invoices'] as $uri) {
            $this->getJson($uri)->assertUnauthorized();
        }
    }
}
