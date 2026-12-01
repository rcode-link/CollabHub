<?php

namespace Tests\Unit\Service;

use App\Service\NtfyService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NtfyServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ntfy.enabled' => true, 'services.ntfy.url' => 'http://ntfy.test/']);
    }

    public function test_topic_is_stable_per_user_and_not_guessable(): void
    {
        $topic = NtfyService::topicForUser(42);

        $this->assertSame($topic, NtfyService::topicForUser(42));
        $this->assertNotSame($topic, NtfyService::topicForUser(43));
        $this->assertMatchesRegularExpression('/^collabhub-42-[0-9a-f]{12}$/', $topic);

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertNotSame($topic, NtfyService::topicForUser(42));
    }

    public function test_message_notification_is_posted_to_user_topic(): void
    {
        Http::fake();

        (new NtfyService)->notifyMessage(7, 'Alice', 'Hi!');

        Http::assertSent(fn (Request $request) => $request->url() === 'http://ntfy.test/'.NtfyService::topicForUser(7)
            && $request->header('Title')[0] === 'Alice messaged you'
            && $request->header('Tags')[0] === 'speech_balloon'
            && $request->body() === 'Hi!');
    }

    public function test_empty_message_gets_default_body(): void
    {
        Http::fake();

        (new NtfyService)->notifyMessage(7, 'Alice', '');

        Http::assertSent(fn (Request $request) => $request->body() === 'New message');
    }

    public function test_video_call_notification_is_high_priority(): void
    {
        Http::fake();

        (new NtfyService)->notifyVideoCall(7, 'Bob');

        Http::assertSent(fn (Request $request) => $request->header('Priority')[0] === 'high'
            && $request->header('Title')[0] === 'Bob is calling you');
    }

    public function test_nothing_is_sent_when_disabled(): void
    {
        config(['services.ntfy.enabled' => false]);
        Http::fake();

        (new NtfyService)->notifyMessage(7, 'Alice', 'Hi!');

        Http::assertNothingSent();
    }

    public function test_server_failures_are_swallowed(): void
    {
        Http::fake(fn () => throw new \RuntimeException('connection refused'));

        (new NtfyService)->notifyMessage(7, 'Alice', 'Hi!');

        $this->addToAssertionCount(1);
    }
}
