<?php

namespace Tests\Feature\Chat;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create();
        Sanctum::actingAs($this->me);
    }

    private function createWebhook(array $payload = ['name' => 'CI']): Webhook
    {
        $id = $this->postJson('/api/v1/webhooks', $payload)->assertCreated()->json('data.id');

        return Webhook::findOrFail($id);
    }

    public function test_webhook_creation_creates_chat_with_members(): void
    {
        $teammate = User::factory()->create();

        $webhook = $this->createWebhook(['name' => 'Deploys', 'user_id' => [$teammate->id]]);

        $this->assertNotEmpty($webhook->token);
        $this->assertSame($this->me->id, (int) $webhook->created_by);
        $chat = $webhook->chat;
        $this->assertSame('Deploys', $chat->title);
        $this->assertEqualsCanonicalizing([$this->me->id, $teammate->id], $chat->users()->pluck('users.id')->all());
    }

    public function test_webhook_requires_name(): void
    {
        $this->postJson('/api/v1/webhooks', [])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_ingest_posts_message_into_webhook_chat(): void
    {
        $webhook = $this->createWebhook();

        $this->postJson("/api/v1/webhooks/ingest/{$webhook->token}", [
            'text' => '*Build* passed',
            'username' => 'GitHub',
        ])->assertOk();

        $message = ChatMessage::where('chat_id', $webhook->chat->id)->firstOrFail();
        $this->assertNull($message->user_id);
        $this->assertSame('GitHub', $message->webhook_meta['username']);
        $this->assertSame('doc', $message->message['type']);
        $this->assertDatabaseHas('message_reactions', ['chat_message_id' => $message->id, 'user_id' => $this->me->id, 'reaction' => null]);
    }

    public function test_ingest_works_without_authentication(): void
    {
        $webhook = $this->createWebhook();
        $this->app['auth']->forgetGuards();

        $this->withHeaders(['Authorization' => ''])
            ->postJson("/api/v1/webhooks/ingest/{$webhook->token}", ['text' => 'hi'])
            ->assertOk();
    }

    public function test_ingest_requires_text_or_attachments(): void
    {
        $webhook = $this->createWebhook();

        $this->postJson("/api/v1/webhooks/ingest/{$webhook->token}", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('text');

        $this->postJson("/api/v1/webhooks/ingest/{$webhook->token}", ['attachments' => [['text' => 'only attachment']]])
            ->assertOk();
    }

    public function test_ingest_with_unknown_token_returns_404(): void
    {
        $this->postJson('/api/v1/webhooks/ingest/not-a-token', ['text' => 'hi'])->assertNotFound();
    }

    public function test_deactivated_webhook_rejects_ingest(): void
    {
        $webhook = $this->createWebhook();

        $this->deleteJson("/api/v1/webhooks/{$webhook->id}")->assertNoContent();

        $this->assertFalse((bool) $webhook->fresh()->is_active);
        $this->postJson("/api/v1/webhooks/ingest/{$webhook->token}", ['text' => 'hi'])->assertNotFound();
    }

    public function test_regenerated_token_replaces_old_one(): void
    {
        $webhook = $this->createWebhook();
        $oldToken = $webhook->token;

        $newToken = $this->postJson("/api/v1/webhooks/{$webhook->id}/regenerate-token")->assertOk()->json('data.token');

        $this->assertNotSame($oldToken, $newToken);
        $this->postJson("/api/v1/webhooks/ingest/{$oldToken}", ['text' => 'hi'])->assertNotFound();
        $this->postJson("/api/v1/webhooks/ingest/{$newToken}", ['text' => 'hi'])->assertOk();
    }

    public function test_renaming_webhook_renames_its_chat(): void
    {
        $webhook = $this->createWebhook();

        $this->putJson("/api/v1/webhooks/{$webhook->id}", ['name' => 'Renamed'])->assertOk();

        $this->assertSame('Renamed', $webhook->fresh()->name);
        $this->assertSame('Renamed', $webhook->chat->fresh()->title);
    }

    public function test_deleting_webhook_chat_deletes_webhook(): void
    {
        $webhook = $this->createWebhook();
        $chatId = $webhook->chat->id;

        $this->deleteJson("/api/v1/chats/{$chatId}")->assertNoContent();

        $this->assertNull(Webhook::find($webhook->id));
        $this->assertNull(Chat::find($chatId));
    }
}
