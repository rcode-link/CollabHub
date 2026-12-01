<?php

namespace Tests\Feature\Chat;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\MessageReaction;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create();
        Sanctum::actingAs($this->me);
    }

    /**
     * @param  list<User>  $members
     */
    private function chatWith(array $members, array $attributes = []): Chat
    {
        $chat = Chat::factory()->create(array_merge(['chatable_id' => $this->me->id], $attributes));
        $chat->users()->attach(collect($members)->push($this->me)->pluck('id')->unique()->all());

        return $chat;
    }

    private function message(Chat $chat, User $author, string $text = 'hello'): ChatMessage
    {
        return ChatMessage::create([
            'chat_id' => $chat->id,
            'user_id' => $author->id,
            'message' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]],
        ]);
    }

    public function test_direct_chat_is_created_between_two_users(): void
    {
        $other = User::factory()->create();

        $id = $this->postJson('/api/v1/chats', ['user_id' => [$other->id]])
            ->assertCreated()
            ->json('data.id');

        $chat = Chat::findOrFail($id);
        $this->assertEqualsCanonicalizing([$this->me->id, $other->id], $chat->users()->pluck('users.id')->all());
        $this->assertSame(User::class, $chat->chatable_type);
    }

    public function test_existing_direct_chat_is_reused(): void
    {
        $other = User::factory()->create();
        $first = $this->postJson('/api/v1/chats', ['user_id' => [$other->id]])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/chats', ['user_id' => [$other->id]])
            ->assertOk()
            ->assertJsonPath('data.id', $first);

        $this->assertSame(1, Chat::count() - Chat::where('title', 'Sandbox')->count());
    }

    public function test_group_chat_requires_title(): void
    {
        $users = User::factory()->count(2)->create();

        $this->postJson('/api/v1/chats', ['user_id' => $users->pluck('id')->all()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title');

        $this->postJson('/api/v1/chats', ['user_id' => $users->pluck('id')->all(), 'title' => 'Team'])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Team');
    }

    public function test_chat_users_must_exist(): void
    {
        $this->postJson('/api/v1/chats', ['user_id' => [999999]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id.0');
    }

    public function test_index_lists_only_my_chats(): void
    {
        $other = User::factory()->create();
        $mine = $this->chatWith([$other]);
        $notMine = Chat::factory()->create();
        $notMine->users()->attach($other->id);

        $ids = collect($this->getJson('/api/v1/chats')->assertOk()->json('data'))->pluck('id');

        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($notMine->id, $ids);
    }

    public function test_index_filters_by_chat_type(): void
    {
        $direct = $this->chatWith([User::factory()->create()]);
        $group = $this->chatWith(User::factory()->count(2)->create()->all(), ['title' => 'Group']);
        $webhook = Webhook::create(['name' => 'CI', 'token' => Webhook::generateToken(), 'created_by' => $this->me->id]);
        $webhookChat = $this->chatWith([], ['chatable_type' => Webhook::class, 'chatable_id' => $webhook->id]);

        $this->assertSame([$direct->id], collect($this->getJson('/api/v1/chats?type=user')->json('data'))->pluck('id')->all());
        $this->assertSame([$group->id], collect($this->getJson('/api/v1/chats?type=group')->json('data'))->pluck('id')->all());
        $this->assertSame([$webhookChat->id], collect($this->getJson('/api/v1/chats?type=webhook')->json('data'))->pluck('id')->all());
    }

    public function test_chat_can_be_shown(): void
    {
        $chat = $this->chatWith([User::factory()->create()], ['title' => 'Hello']);

        $this->getJson("/api/v1/chats/{$chat->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $chat->id);
    }

    public function test_chat_title_and_members_can_be_updated(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $chat = $this->chatWith([$alice], ['title' => 'Old']);

        $this->putJson("/api/v1/chats/{$chat->id}", ['title' => 'New', 'user_ids' => [$bob->id]])->assertOk();

        $this->assertSame('New', $chat->fresh()->title);

        $this->assertEqualsCanonicalizing([$this->me->id, $bob->id], $chat->users()->pluck('users.id')->all());
    }

    public function test_chat_can_be_muted_and_unmuted(): void
    {
        $chat = $this->chatWith([User::factory()->create()]);

        $this->postJson("/api/v1/chats/{$chat->id}/mute", ['minutes' => 30])
            ->assertOk()
            ->assertJsonPath('muted', true);
        $this->getJson('/api/v1/chats/muted')->assertOk()->assertJsonPath('data', [$chat->id]);

        $this->deleteJson("/api/v1/chats/{$chat->id}/mute")->assertOk()->assertJsonPath('muted', false);
        $this->getJson('/api/v1/chats/muted')->assertOk()->assertJsonPath('data', []);
    }

    public function test_mute_without_minutes_mutes_indefinitely(): void
    {
        $chat = $this->chatWith([User::factory()->create()]);

        $this->postJson("/api/v1/chats/{$chat->id}/mute")->assertOk();

        $this->assertStringStartsWith('9999', $chat->users()->whereKey($this->me->id)->first()->pivot->muted_until);
    }

    public function test_non_member_cannot_mute_chat(): void
    {
        $chat = Chat::factory()->create();

        $this->postJson("/api/v1/chats/{$chat->id}/mute")->assertForbidden();
    }

    public function test_chat_members_can_be_listed(): void
    {
        $other = User::factory()->create(['name' => 'Other Person']);
        $chat = $this->chatWith([$other]);

        $this->getJson("/api/v1/chats/{$chat->id}/users")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['name' => 'Other Person']);
    }

    public function test_unread_message_count(): void
    {
        $other = User::factory()->create();
        $chat = $this->chatWith([$other]);
        foreach (['a', 'b'] as $text) {
            MessageReaction::create(['chat_message_id' => $this->message($chat, $other, $text)->id, 'user_id' => $this->me->id, 'reaction' => null]);
        }

        $this->getJson('/api/v1/chats/number-of-unread-messages')
            ->assertOk()
            ->assertJsonPath('total', 2);
    }

    public function test_chat_deletion_removes_messages_and_members(): void
    {
        $other = User::factory()->create();
        $chat = $this->chatWith([$other]);
        $message = $this->message($chat, $other);

        $this->deleteJson("/api/v1/chats/{$chat->id}")->assertNoContent();

        $this->assertModelMissing($chat);
        $this->assertDatabaseMissing('chat_messages', ['id' => $message->id]);
        $this->assertDatabaseMissing('chat_user', ['chat_id' => $chat->id]);
    }

    public function test_presence_is_tracked_in_cache(): void
    {
        $this->postJson('/api/v1/chat/55/present')->assertNoContent();
        $this->assertTrue(Cache::get('chat.55')->contains($this->me->id));

        $this->postJson('/api/v1/chat/55/left')->assertNoContent();
        $this->assertFalse(Cache::get('chat.55')->contains($this->me->id));
    }
}
