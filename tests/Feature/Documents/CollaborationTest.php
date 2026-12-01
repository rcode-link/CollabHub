<?php

namespace Tests\Feature\Documents;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\File;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CollaborationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-collab-secret';

    public function test_collaboration_auth_returns_user_for_document_owner(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->create(['created_by' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/collaboration/auth', ['document_id' => $file->id])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_collaboration_auth_rejects_users_without_access(): void
    {
        $file = File::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/collaboration/auth', ['document_id' => $file->id])->assertForbidden();
    }

    public function test_collaboration_auth_requires_document_id(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/collaboration/auth', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('document_id');
    }

    public function test_server_can_fetch_and_store_yjs_state_with_secret(): void
    {
        $file = File::factory()->create(['content' => ['type' => 'doc', 'content' => []]]);

        $this->withHeader('X-Collab-Secret', self::SECRET)
            ->putJson("/api/v1/collaboration/documents/{$file->id}", ['yjs_state' => 'base64state'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->withHeader('X-Collab-Secret', self::SECRET)
            ->getJson("/api/v1/collaboration/documents/{$file->id}")
            ->assertOk()
            ->assertJsonPath('yjs_state', 'base64state');
    }

    public function test_document_endpoints_reject_missing_or_wrong_secret(): void
    {
        $file = File::factory()->create();

        $this->getJson("/api/v1/collaboration/documents/{$file->id}")->assertForbidden();
        $this->withHeader('X-Collab-Secret', 'wrong')->getJson("/api/v1/collaboration/documents/{$file->id}")->assertForbidden();
        $this->withHeader('X-Collab-Secret', 'wrong')
            ->putJson("/api/v1/collaboration/documents/{$file->id}", ['yjs_state' => 'evil'])
            ->assertForbidden();

        $this->assertNull($file->fresh()->yjs_state);
    }

    public function test_editor_file_upload_and_signed_lookup(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/v1/editor/files', [
            'file' => UploadedFile::fake()->create('notes.pdf', 50, 'application/pdf'),
        ])->assertOk()->assertJsonPath('image', false)->assertJsonPath('name', 'notes.pdf');

        $path = str_replace('/api/v1/editor/files/', '', $response->json('url'));
        Storage::disk('s3')->assertExists($path);
        $this->assertStringStartsWith('editor-files/', $path);

        $this->getJson($response->json('url'))->assertOk()->assertJsonStructure(['url']);
    }

    public function test_editor_image_upload_goes_to_images_folder(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $url = $this->postJson('/api/v1/editor/images', [
            'image' => UploadedFile::fake()->image('pic.png'),
        ])->assertOk()->assertJsonPath('image', true)->json('url');

        $this->assertStringContainsString('editor-images/', $url);
    }

    public function test_editor_upload_requires_a_file(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/editor/files', [])->assertUnprocessable();
    }

    public function test_missing_editor_file_returns_404(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/editor/files/editor-files/missing.pdf')->assertNotFound();
    }

    public function test_drawio_image_is_decoded_and_stored(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $png = base64_encode(UploadedFile::fake()->image('d.png')->getContent());

        $this->postJson('/api/v1/editor/drawio', ['data' => "data:image/png;base64,{$png}"])
            ->assertOk()
            ->assertJsonStructure(['url']);

        $this->assertCount(1, Storage::disk('s3')->files('drawio'));
    }

    public function test_chat_attachment_media_is_only_visible_to_chat_members(): void
    {
        $member = User::factory()->create();
        $chat = Chat::factory()->create(['chatable_id' => $member->id]);
        $chat->users()->attach($member->id);
        $message = ChatMessage::create(['chat_id' => $chat->id, 'user_id' => $member->id, 'message' => ['type' => 'doc', 'content' => []]]);
        $media = $message->addMedia(UploadedFile::fake()->create('secret.pdf', 5))->toMediaCollection('files');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/media/{$media->id}")->assertForbidden();

        Sanctum::actingAs($member);
        $this->getJson("/api/v1/media/{$media->id}")->assertOk()->assertJsonStructure(['url']);
    }
}
