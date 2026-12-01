<?php

namespace Tests\Feature\Integrations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class LinkPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }

    public function test_open_graph_metadata_is_returned(): void
    {
        $this->signIn();
        Http::fake(['example.com/*' => Http::response(<<<'HTML'
            <html><head>
                <title>Fallback title</title>
                <meta content="OG &amp; Title" property="og:title">
                <meta property="og:description" content="  Spaced
                    description ">
                <meta property="og:image" content="https://cdn.example.com/cover.png">
            </head><body></body></html>
            HTML)]);

        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com/post'])
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'url' => 'https://example.com/post',
                'title' => 'OG & Title',
                'description' => 'Spaced description',
                'image' => 'https://cdn.example.com/cover.png',
            ]);
    }

    public function test_twitter_card_tags_are_used_when_open_graph_is_missing(): void
    {
        $this->signIn();
        Http::fake(['example.com/*' => Http::response(
            '<meta name="twitter:title" content="Tweet title"><meta name="twitter:image:src" content="https://img.example.com/t.jpg">'
        )]);

        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com/t'])
            ->assertOk()
            ->assertJsonPath('title', 'Tweet title')
            ->assertJsonPath('image', 'https://img.example.com/t.jpg');
    }

    public function test_basic_html_is_used_as_fallback(): void
    {
        $this->signIn();
        $paragraph = str_repeat('Long enough paragraph text. ', 3);
        Http::fake(['example.com/*' => Http::response(<<<HTML
            <html><head><title>Plain page</title></head><body>
                <p>Too short</p>
                <p>{$paragraph}</p>
                <img src="/img/logo.png">
                <img src="/img/hero.jpg" width="800" height="400">
            </body></html>
            HTML)]);

        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com/blog/article.html'])
            ->assertOk()
            ->assertJsonPath('title', 'Plain page')
            ->assertJsonPath('description', trim($paragraph))
            ->assertJsonPath('image', 'https://example.com/img/hero.jpg');
    }

    public function test_relative_image_paths_are_made_absolute(): void
    {
        $this->signIn();
        Http::fake([
            'example.com/protocol' => Http::response('<meta property="og:image" content="//cdn.example.com/a.png">'),
            'example.com/docs/page' => Http::response('<meta property="og:image" content="images/b.png">'),
        ]);

        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com/protocol'])
            ->assertJsonPath('image', 'https://cdn.example.com/a.png');
        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com/docs/page'])
            ->assertJsonPath('image', 'https://example.com/docs/images/b.png');
    }

    public function test_failed_fetch_returns_graceful_fallback(): void
    {
        $this->signIn();
        Http::fake(['example.com/*' => Http::response('', 500)]);

        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com/down'])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('title', 'https://example.com/down')
            ->assertJsonPath('image', null);
    }

    public function test_url_is_validated(): void
    {
        $this->signIn();
        Http::fake();

        $this->postJson('/api/v1/link-preview', ['url' => 'not a url'])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('url');

        Http::assertNothingSent();
    }

    public function test_guests_cannot_fetch_previews(): void
    {
        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com'])->assertUnauthorized();
    }

    /**
     * DOMDocument::loadHTML('') throws a ValueError, which the controller's catch (Exception) does not handle.
     */
    #[Group('known-bug')]
    public function test_empty_page_returns_graceful_fallback(): void
    {
        $this->signIn();
        Http::fake(['example.com/*' => Http::response('')]);

        $this->postJson('/api/v1/link-preview', ['url' => 'https://example.com/empty'])
            ->assertOk()
            ->assertJsonPath('title', '');
    }

    /**
     * The endpoint fetches any URL server-side, so authenticated users can probe internal services (SSRF).
     */
    #[Group('security-gap')]
    public function test_internal_addresses_are_not_fetched(): void
    {
        $this->signIn();
        Http::fake(['*' => Http::response('<title>Internal</title>')]);

        foreach (['http://127.0.0.1/admin', 'http://169.254.169.254/latest/meta-data', 'http://10.0.0.5', 'http://localhost:6379'] as $url) {
            $this->postJson('/api/v1/link-preview', ['url' => $url])->assertUnprocessable();
        }

        Http::assertNothingSent();
    }
}
