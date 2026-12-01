<?php

namespace Tests\Feature\Video;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\User;
use App\Models\VideoCallRequest;
use App\Models\VideoCalls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VideoCallTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Chat $chat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->host = User::factory()->create();
        $this->chat = Chat::factory()->create(['chatable_id' => $this->host->id, 'title' => 'Team']);
        $this->chat->users()->attach([$this->host->id, User::factory()->create()->id]);
    }

    private function videoCall(array $attributes = []): VideoCalls
    {
        $message = ChatMessage::create(['chat_id' => $this->chat->id, 'user_id' => $this->host->id]);

        return $message->videocalls()->create(array_merge([
            'title' => 'Call',
            'users' => [$this->host->id],
            'slug' => (string) Str::uuid(),
        ], $attributes));
    }

    public function test_starting_call_creates_message_with_room_for_chat_members(): void
    {
        Sanctum::actingAs($this->host);

        $this->postJson("/api/v1/video-call/{$this->chat->id}/start")->assertOk()->assertJsonStructure(['slug']);

        $call = VideoCalls::firstOrFail();
        $this->assertSame(ChatMessage::class, $call->callable_type);
        $this->assertEqualsCanonicalizing($this->chat->users()->pluck('users.id')->all(), $call->users);
        $this->assertSame($this->chat->id, (int) ChatMessage::findOrFail($call->callable_id)->chat_id);
    }

    public function test_starting_call_in_unknown_chat_returns_404(): void
    {
        Sanctum::actingAs($this->host);

        $this->postJson('/api/v1/video-call/999999/start')->assertNotFound();
    }

    public function test_guest_can_request_to_join_by_name(): void
    {
        $call = $this->videoCall();

        $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'Visitor'])
            ->assertStatus(202)
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseHas('video_call_requests', ['video_call_id' => $call->id, 'name' => 'Visitor', 'user_id' => null, 'status' => 'pending']);
    }

    public function test_guest_join_request_requires_name(): void
    {
        $call = $this->videoCall();

        $this->postJson("/api/v1/video-call/{$call->slug}/request", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_authenticated_join_request_uses_token_identity(): void
    {
        $call = $this->videoCall();
        $user = User::factory()->create(['name' => 'Known User']);
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson("/api/v1/video-call/{$call->slug}/request")->assertStatus(202);

        $this->assertDatabaseHas('video_call_requests', ['user_id' => $user->id, 'name' => 'Known User']);
    }

    public function test_signed_in_users_duplicate_join_request_returns_existing_one(): void
    {
        $call = $this->videoCall();
        $token = User::factory()->create()->createToken('t')->plainTextToken;
        $first = $this->withToken($token)->postJson("/api/v1/video-call/{$call->slug}/request")->json('request_id');

        $this->withToken($token)->postJson("/api/v1/video-call/{$call->slug}/request")
            ->assertStatus(202)
            ->assertJsonPath('request_id', $first);

        $this->assertSame(1, VideoCallRequest::count());
    }

    public function test_guest_cannot_take_over_an_approved_request_by_reusing_its_name(): void
    {
        $call = $this->videoCall();
        $call->joinRequests()->create(['name' => 'Visitor', 'status' => 'approved']);

        $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'Visitor'])
            ->assertStatus(202)
            ->assertJsonPath('status', 'pending')
            ->assertJsonMissingPath('token');

        $this->assertSame(2, VideoCallRequest::count());
    }

    public function test_guest_name_is_limited_in_length(): void
    {
        $call = $this->videoCall();

        $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_inactive_call_cannot_be_joined(): void
    {
        $call = $this->videoCall(['is_active' => false]);

        $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'Visitor'])->assertNotFound();
    }

    public function test_host_can_list_and_approve_requests_and_guest_receives_token(): void
    {
        $call = $this->videoCall();
        ['request_id' => $requestId, 'secret' => $secret] = $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'Visitor'])->json();

        $this->getJson("/api/v1/video-call/{$call->slug}/request/{$requestId}?secret={$secret}")
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonMissingPath('token');

        Sanctum::actingAs($this->host);
        $this->getJson("/api/v1/video-call/{$call->slug}/requests")->assertOk()->assertJsonCount(1);
        $this->putJson("/api/v1/video-call/{$call->slug}/request/{$requestId}/approve")->assertOk()->assertJsonPath('status', 'approved');

        $token = $this->getJson("/api/v1/video-call/{$call->slug}/request/{$requestId}?secret={$secret}")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->json('token');
        $this->assertCount(3, explode('.', $token));
    }

    public function test_request_status_requires_the_secret_issued_to_the_requester(): void
    {
        $call = $this->videoCall();
        $requestId = $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'Visitor'])->json('request_id');
        $call->joinRequests()->whereKey($requestId)->update(['status' => 'approved']);

        $this->getJson("/api/v1/video-call/{$call->slug}/request/{$requestId}")->assertNotFound();
        $this->getJson("/api/v1/video-call/{$call->slug}/request/{$requestId}?secret=wrong")->assertNotFound();
    }

    public function test_secret_is_not_stored_in_plain_text(): void
    {
        $call = $this->videoCall();
        ['request_id' => $requestId, 'secret' => $secret] = $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'Visitor'])->json();

        $this->assertNotSame($secret, VideoCallRequest::findOrFail($requestId)->secret_hash);
        $this->assertDatabaseMissing('video_call_requests', ['secret_hash' => $secret]);
    }

    public function test_only_call_participants_can_list_approve_or_deny_requests(): void
    {
        $call = $this->videoCall();
        $request = $call->joinRequests()->create(['name' => 'Intruder', 'status' => 'pending']);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/video-call/{$call->slug}/requests")->assertForbidden();
        $this->putJson("/api/v1/video-call/{$call->slug}/request/{$request->id}/approve")->assertForbidden();
        $this->putJson("/api/v1/video-call/{$call->slug}/request/{$request->id}/deny")->assertForbidden();
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_event_organiser_and_invitees_can_approve_requests_for_event_calls(): void
    {
        $organiser = User::factory()->create();
        $invitee = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $organiser->id]);
        $event->user()->attach($invitee->id, ['attending' => true]);
        $call = $event->videocalls()->create(['title' => 'Standup', 'users' => [], 'slug' => (string) Str::uuid()]);
        $first = $call->joinRequests()->create(['name' => 'Guest 1', 'status' => 'pending']);
        $second = $call->joinRequests()->create(['name' => 'Guest 2', 'status' => 'pending']);

        Sanctum::actingAs($organiser);
        $this->putJson("/api/v1/video-call/{$call->slug}/request/{$first->id}/approve")->assertOk();

        Sanctum::actingAs($invitee);
        $this->putJson("/api/v1/video-call/{$call->slug}/request/{$second->id}/approve")->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/video-call/{$call->slug}/requests")->assertForbidden();
    }

    public function test_join_requests_are_rate_limited(): void
    {
        $call = $this->videoCall();

        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => "Visitor {$attempt}"])->assertStatus(202);
        }

        $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'One too many'])->assertTooManyRequests();
    }

    public function test_host_can_deny_request(): void
    {
        $call = $this->videoCall();
        ['request_id' => $requestId, 'secret' => $secret] = $this->postJson("/api/v1/video-call/{$call->slug}/request", ['name' => 'Visitor'])->json();
        Sanctum::actingAs($this->host);

        $this->putJson("/api/v1/video-call/{$call->slug}/request/{$requestId}/deny")->assertOk()->assertJsonPath('status', 'denied');

        $this->getJson("/api/v1/video-call/{$call->slug}/request/{$requestId}?secret={$secret}")->assertJsonPath('status', 'denied');
        $this->getJson("/api/v1/video-call/{$call->slug}/requests")->assertJsonCount(0);
    }

    public function test_already_handled_request_cannot_be_approved_again(): void
    {
        $call = $this->videoCall();
        $request = $call->joinRequests()->create(['name' => 'Visitor', 'status' => 'denied']);
        Sanctum::actingAs($this->host);

        $this->putJson("/api/v1/video-call/{$call->slug}/request/{$request->id}/approve")->assertNotFound();
    }

    public function test_guest_join_requires_name(): void
    {
        $call = $this->videoCall();

        $this->getJson("/api/v1/video-call/{$call->slug}/join")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_joining_unknown_or_inactive_call_returns_404(): void
    {
        $inactive = $this->videoCall(['is_active' => false]);

        $this->getJson('/api/v1/video-call/'.Str::uuid().'/join?name=Visitor')->assertNotFound();
        $this->putJson("/api/v1/video-call/{$inactive->slug}/join", ['name' => 'Visitor'])->assertNotFound();
    }
}
