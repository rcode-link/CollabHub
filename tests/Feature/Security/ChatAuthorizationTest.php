<?php

namespace Tests\Feature\Security;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class ChatAuthorizationTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private function privateChat(): Chat
    {
        $owner = User::factory()->create();
        $chat = Chat::factory()->create(['chatable_id' => $owner->id, 'title' => 'Private']);
        $chat->users()->attach([$owner->id, User::factory()->create()->id]);
        ChatMessage::create(['chat_id' => $chat->id, 'user_id' => $owner->id, 'message' => ['type' => 'doc', 'content' => []]]);

        return $chat;
    }

    public function test_outsider_cannot_read_chat_messages(): void
    {
        $chat = $this->privateChat();
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/chats/{$chat->id}/messages")->assertForbidden();
        $this->getJson("/api/v1/chats/{$chat->id}/messages/search?q=hello")->assertForbidden();
        $this->getJson("/api/v1/chats/{$chat->id}")->assertForbidden();
        $this->getJson("/api/v1/chats/{$chat->id}/users")->assertForbidden();
    }

    public function test_outsider_cannot_post_into_chat(): void
    {
        $chat = $this->privateChat();
        $this->actingAsUser($this->member());

        $this->postJson("/api/v1/chats/{$chat->id}/message", ['message' => '{"type":"doc","content":[]}'])->assertForbidden();
    }

    public function test_outsider_cannot_add_themselves_to_or_delete_chat(): void
    {
        $chat = $this->privateChat();
        $outsider = $this->actingAsUser($this->member());

        $this->putJson("/api/v1/chats/{$chat->id}", ['user_ids' => [$outsider->id]])->assertForbidden();
        $this->deleteJson("/api/v1/chats/{$chat->id}")->assertForbidden();
        $this->assertModelExists($chat);
    }

    public function test_outsider_cannot_start_video_call_in_chat(): void
    {
        $chat = $this->privateChat();
        $this->actingAsUser($this->member());

        $this->postJson("/api/v1/video-call/{$chat->id}/start")->assertForbidden();
    }
}
