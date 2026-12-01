<?php

namespace Tests\Feature\Chat;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\MessageReaction;
use App\Models\Task;
use App\Models\User;
use App\Notifications\PushNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class ChatMessageTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private User $me;

    private User $other;

    private Chat $chat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create();
        $this->other = User::factory()->create();
        $this->chat = Chat::factory()->create(['chatable_id' => $this->me->id]);
        $this->chat->users()->attach([$this->me->id, $this->other->id]);
        Sanctum::actingAs($this->me);
    }

    private function doc(string $text): string
    {
        return json_encode(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]]);
    }

    private function message(User $author, string $text = 'hello'): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $this->chat->id, 'user_id' => $author->id, 'message' => json_decode($this->doc($text), true)]);
    }

    public function test_message_is_stored_with_read_receipts(): void
    {
        Notification::fake();

        $this->postJson("/api/v1/chats/{$this->chat->id}/message", ['message' => $this->doc('Hi there')])->assertNoContent();

        $message = ChatMessage::where('chat_id', $this->chat->id)->firstOrFail();
        $this->assertSame($this->me->id, (int) $message->user_id);
        $this->assertSame('Hi there', $message->message['content'][0]['content'][0]['text']);
        $this->assertDatabaseHas('message_reactions', ['chat_message_id' => $message->id, 'user_id' => $this->me->id, 'reaction' => 'seen']);
        $this->assertDatabaseHas('message_reactions', ['chat_message_id' => $message->id, 'user_id' => $this->other->id, 'reaction' => null]);
    }

    public function test_push_notification_goes_to_other_unmuted_members_only(): void
    {
        Notification::fake();
        $muted = User::factory()->create();
        $this->chat->users()->attach($muted->id, ['muted_until' => now()->addHour()]);

        $this->postJson("/api/v1/chats/{$this->chat->id}/message", ['message' => $this->doc('Ping')])->assertNoContent();

        Notification::assertSentTo($this->other, PushNotification::class);
        Notification::assertNotSentTo($this->me, PushNotification::class);
        Notification::assertNotSentTo($muted, PushNotification::class);
    }

    public function test_message_with_files_is_stored(): void
    {
        Notification::fake();

        $this->post("/api/v1/chats/{$this->chat->id}/message", [
            'files' => [UploadedFile::fake()->create('report.pdf', 20, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertNoContent();

        $message = ChatMessage::where('chat_id', $this->chat->id)->firstOrFail();
        $this->assertCount(1, $message->getMedia('files'));
    }

    public function test_message_body_is_required_without_files(): void
    {
        $this->postJson("/api/v1/chats/{$this->chat->id}/message", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message');
    }

    public function test_reply_must_reference_existing_message(): void
    {
        $this->postJson("/api/v1/chats/{$this->chat->id}/message", ['message' => $this->doc('x'), 'parent_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');
    }

    public function test_reply_is_linked_to_parent(): void
    {
        Notification::fake();
        $parent = $this->message($this->other);

        $this->postJson("/api/v1/chats/{$this->chat->id}/message", [
            'message' => $this->doc('reply'),
            'parent_id' => $parent->id,
            'quoted_text' => 'hello',
        ])->assertNoContent();

        $this->assertDatabaseHas('chat_messages', ['parent_id' => $parent->id, 'quoted_text' => 'hello']);
    }

    public function test_posting_in_task_chat_subscribes_the_author(): void
    {
        Notification::fake();
        $task = Task::factory()->create();
        $taskChat = $task->chat()->create(['title' => $task->name]);
        $this->grant($this->me, $task->project, ['can-view-project']);

        $this->getJson("/api/v1/chats/{$taskChat->id}/messages")->assertOk();
        $this->postJson("/api/v1/chats/{$taskChat->id}/message", ['message' => $this->doc('comment')])->assertNoContent();

        $this->assertTrue($taskChat->users()->whereKey($this->me->id)->exists());
    }

    public function test_task_chat_is_closed_to_users_who_cannot_view_the_project(): void
    {
        $task = Task::factory()->create();
        $taskChat = $task->chat()->create(['title' => $task->name]);

        $this->getJson("/api/v1/chats/{$taskChat->id}/messages")->assertForbidden();
        $this->postJson("/api/v1/chats/{$taskChat->id}/message", ['message' => $this->doc('comment')])->assertForbidden();

        $this->assertFalse($taskChat->users()->whereKey($this->me->id)->exists());
    }

    public function test_project_viewer_cannot_rename_or_delete_task_chat_they_are_not_in(): void
    {
        $task = Task::factory()->create();
        $taskChat = $task->chat()->create(['title' => $task->name]);
        $this->grant($this->me, $task->project, ['can-view-project']);

        $this->putJson("/api/v1/chats/{$taskChat->id}", ['title' => 'Renamed'])->assertForbidden();
        $this->deleteJson("/api/v1/chats/{$taskChat->id}")->assertForbidden();

        $this->assertSame($task->name, $taskChat->fresh()->title);
    }

    public function test_listing_messages_marks_them_seen_and_paginates(): void
    {
        foreach (range(1, 35) as $i) {
            MessageReaction::create(['chat_message_id' => $this->message($this->other, "m{$i}")->id, 'user_id' => $this->me->id, 'reaction' => null]);
        }

        $this->getJson("/api/v1/chats/{$this->chat->id}/messages")
            ->assertOk()
            ->assertJsonCount(30, 'data')
            ->assertJsonPath('meta.total', 35);

        $this->assertSame(0, MessageReaction::where('user_id', $this->me->id)->whereNull('reaction')->count());
    }

    public function test_search_finds_messages_case_insensitively(): void
    {
        $this->message($this->other, 'Deploy finished');
        $this->message($this->other, 'Lunch?');

        $this->getJson("/api/v1/chats/{$this->chat->id}/messages/search?q=deploy")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_search_ignores_queries_shorter_than_two_characters(): void
    {
        $this->message($this->other, 'a');

        $this->getJson("/api/v1/chats/{$this->chat->id}/messages/search?q=a")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_user_can_delete_own_message(): void
    {
        $message = $this->message($this->me);

        $this->deleteJson("/api/v1/messages/{$message->id}")->assertNoContent();

        $this->assertNull(ChatMessage::find($message->id));
    }

    public function test_user_cannot_delete_someone_elses_message(): void
    {
        $message = $this->message($this->other);

        $this->deleteJson("/api/v1/messages/{$message->id}")->assertForbidden();

        $this->assertNotNull(ChatMessage::find($message->id));
    }

    public function test_reaction_can_be_added_and_replaced(): void
    {
        $message = $this->message($this->other);

        $this->postJson('/api/v1/messages/reactions', [
            'reaction' => '👍',
            'chat_message_id' => $message->id,
            'user_id' => $this->me->id,
        ])->assertNoContent();

        $this->postJson('/api/v1/messages/reactions', [
            'reaction' => '🎉',
            'chat_message_id' => $message->id,
            'user_id' => $this->me->id,
        ])->assertNoContent();

        $this->assertSame(['🎉'], MessageReaction::where('chat_message_id', $message->id)->where('user_id', $this->me->id)->pluck('reaction')->all());
    }

    public function test_reaction_validation(): void
    {
        $this->postJson('/api/v1/messages/reactions', ['chat_message_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reaction', 'chat_message_id']);
    }

    public function test_reaction_cannot_be_spoofed_as_another_user(): void
    {
        $message = $this->message($this->other);

        $this->postJson('/api/v1/messages/reactions', [
            'reaction' => '👎',
            'chat_message_id' => $message->id,
            'user_id' => $this->other->id,
        ])->assertNoContent();

        $this->assertDatabaseHas('message_reactions', ['chat_message_id' => $message->id, 'user_id' => $this->me->id, 'reaction' => '👎']);
        $this->assertDatabaseMissing('message_reactions', ['chat_message_id' => $message->id, 'user_id' => $this->other->id]);
    }
}
