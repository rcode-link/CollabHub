<?php

namespace Tests\Feature\Integrations;

use App\Models\User;
use App\Service\NtfyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class RealtimeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array{name: string, channel: string, user_id?: int|string}>  $events
     */
    private function webhook(array $events): void
    {
        $this->postJson('/api/v1/webhook', ['time_ms' => now()->getTimestampMs(), 'events' => $events])
            ->assertOk()
            ->assertJsonPath('data', 'ok');
    }

    public function test_presence_members_are_tracked_in_cache(): void
    {
        $this->webhook([
            ['name' => 'member_added', 'channel' => 'presence-chat.5', 'user_id' => '1'],
            ['name' => 'member_added', 'channel' => 'presence-chat.5', 'user_id' => '2'],
        ]);

        $this->assertSame(['1', '2'], Cache::get('chat.5')->values()->all());

        $this->webhook([['name' => 'member_removed', 'channel' => 'presence-chat.5', 'user_id' => '1']]);

        $this->assertSame(['2'], Cache::get('chat.5')->values()->all());
    }

    public function test_presence_channels_are_tracked_independently(): void
    {
        $this->webhook([
            ['name' => 'member_added', 'channel' => 'presence-chat.1', 'user_id' => '7'],
            ['name' => 'member_added', 'channel' => 'presence-chat.2', 'user_id' => '8'],
        ]);

        $this->assertSame(['7'], Cache::get('chat.1')->all());
        $this->assertSame(['8'], Cache::get('chat.2')->all());
    }

    public function test_non_presence_events_are_ignored(): void
    {
        $this->webhook([
            ['name' => 'channel_occupied', 'channel' => 'private-user.1'],
            ['name' => 'member_added', 'channel' => 'private-chat.9', 'user_id' => '3'],
        ]);

        $this->assertNull(Cache::get('private-user.1'));
        $this->assertNull(Cache::get('chat.9'));
    }

    public function test_removing_unknown_member_leaves_empty_list(): void
    {
        $this->webhook([['name' => 'member_removed', 'channel' => 'presence-chat.3', 'user_id' => '1']]);

        $this->assertCount(0, Cache::get('chat.3'));
    }

    /**
     * The webhook is public and never verifies the Pusher/Soketi X-Pusher-Signature header,
     * so anyone can forge presence state.
     */
    #[Group('security-gap')]
    public function test_unsigned_webhook_is_rejected(): void
    {
        $this->postJson('/api/v1/webhook', [
            'events' => [['name' => 'member_added', 'channel' => 'presence-chat.5', 'user_id' => '99']],
        ])->assertUnauthorized();

        $this->assertNull(Cache::get('chat.5'));
    }

    public function test_ntfy_config_returns_per_user_topic(): void
    {
        config(['services.ntfy.enabled' => true, 'services.ntfy.public_url' => 'https://ntfy.example.com']);
        $user = Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/ntfy/config')
            ->assertOk()
            ->assertExactJson([
                'enabled' => true,
                'server' => 'https://ntfy.example.com',
                'topic' => NtfyService::topicForUser($user->id),
            ]);
    }

    public function test_ntfy_config_reports_disabled(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/ntfy/config')->assertOk()->assertJsonPath('enabled', false);
    }

    public function test_ntfy_config_requires_authentication(): void
    {
        $this->getJson('/api/v1/ntfy/config')->assertUnauthorized();
    }
}
