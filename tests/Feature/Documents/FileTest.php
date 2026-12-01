<?php

namespace Tests\Feature\Documents;

use App\Models\Chat;
use App\Models\File;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class FileTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = Project::factory()->create(['key' => 'DOC']);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function projectUser(array $slugs): User
    {
        return $this->actingAsUser($this->grant($this->member(), $this->project, array_merge(['can-view-project'], $slugs)));
    }

    private function projectDocument(array $attributes = []): File
    {
        $file = File::factory()->create(array_merge([
            'entity_type' => Project::class,
            'entity_id' => $this->project->id,
        ], $attributes));
        $file->saveAsRoot();

        return $file;
    }

    public function test_personal_document_is_created_for_author(): void
    {
        $user = $this->actingAsUser($this->member());

        $this->postJson('/api/v1/files', [
            'title' => 'Notes',
            'type' => 'file',
            'content' => ['type' => 'doc', 'content' => []],
        ])->assertNoContent();

        $file = File::where('title', 'Notes')->firstOrFail();
        $this->assertSame($user->id, (int) $file->created_by);
        $this->assertNull($file->entity_id);
        $this->getJson("/api/v1/files/{$file->id}")->assertOk()->assertJsonPath('title', 'Notes');
    }

    public function test_personal_document_is_private_to_its_author(): void
    {
        $file = File::factory()->create();
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/files/{$file->id}")->assertForbidden();
        $this->putJson("/api/v1/files/{$file->id}", ['title' => 'Hacked'])->assertForbidden();
        $this->deleteJson("/api/v1/files/{$file->id}")->assertForbidden();
    }

    public function test_project_document_gets_sequential_key(): void
    {
        $this->projectUser(['can-create-document']);

        foreach (['First', 'Second'] as $title) {
            $this->postJson('/api/v1/files', [
                'title' => $title,
                'type' => 'file',
                'entity_type' => 'project',
                'entity_id' => $this->project->id,
            ])->assertNoContent();
        }

        $this->assertSame('DOC-D-1', File::where('title', 'First')->value('file_id'));
        $this->assertSame('DOC-D-2', File::where('title', 'Second')->value('file_id'));
        $this->assertSame(Project::class, File::where('title', 'First')->value('entity_type'));
    }

    public function test_project_document_creation_requires_permission(): void
    {
        $this->projectUser([]);

        $this->postJson('/api/v1/files', [
            'title' => 'Nope',
            'type' => 'file',
            'entity_type' => 'project',
            'entity_id' => $this->project->id,
        ])->assertForbidden();
    }

    public function test_link_document_requires_valid_url(): void
    {
        $this->actingAsUser($this->member());

        $this->postJson('/api/v1/files', ['title' => 'Link', 'type' => 'link'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('url');

        $this->postJson('/api/v1/files', ['title' => 'Link', 'type' => 'link', 'url' => 'https://example.com'])
            ->assertNoContent();
    }

    public function test_document_type_is_validated(): void
    {
        $this->actingAsUser($this->member());

        $this->postJson('/api/v1/files', ['title' => 'X', 'type' => 'spreadsheet'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');
    }

    public function test_project_members_can_read_project_documents_by_id_or_key(): void
    {
        $file = $this->projectDocument(['file_id' => 'DOC-D-9', 'title' => 'Spec']);
        $this->projectUser([]);

        $this->getJson("/api/v1/files/{$file->id}")->assertOk()->assertJsonPath('title', 'Spec');
        $this->getJson('/api/v1/files/DOC-D-9')->assertOk()->assertJsonPath('id', $file->id);
    }

    public function test_outsiders_cannot_read_project_documents(): void
    {
        $file = $this->projectDocument();
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/files/{$file->id}")->assertForbidden();
    }

    public function test_update_requires_update_document_permission(): void
    {
        $file = $this->projectDocument(['title' => 'Original']);

        $this->projectUser([]);
        $this->putJson("/api/v1/files/{$file->id}", ['title' => 'Changed'])->assertForbidden();

        $this->projectUser(['can-update-document']);
        $this->putJson("/api/v1/files/{$file->id}", [
            'title' => 'Changed',
            'content' => ['type' => 'doc', 'content' => []],
        ])->assertNoContent();

        $this->assertSame('Changed', $file->fresh()->title);
    }

    public function test_delete_requires_delete_document_permission(): void
    {
        $file = $this->projectDocument();

        $this->projectUser(['can-update-document']);
        $this->deleteJson("/api/v1/files/{$file->id}")->assertForbidden();

        $this->projectUser(['can-delete-document']);
        $this->deleteJson("/api/v1/files/{$file->id}")->assertNoContent();

        $this->assertModelMissing($file);
    }

    public function test_index_lists_project_tree(): void
    {
        $this->projectUser(['can-create-document']);
        $base = ['entity_type' => 'project', 'entity_id' => $this->project->id];
        $this->postJson('/api/v1/files', $base + ['title' => 'Folder', 'type' => 'folder'])->assertNoContent();
        $folderId = File::where('title', 'Folder')->value('id');
        $this->postJson('/api/v1/files', $base + ['title' => 'Child', 'type' => 'file', 'parent_id' => $folderId])->assertNoContent();
        $this->postJson('/api/v1/files', $base + ['title' => 'Sibling', 'type' => 'file'])->assertNoContent();

        $titles = collect($this->getJson("/api/v1/files?entity_id={$this->project->id}")->assertOk()->json())->pluck('title');

        $this->assertEqualsCanonicalizing(['Folder', 'Child', 'Sibling'], $titles->all());
        $this->assertSame(File::where('title', 'Folder')->value('id'), File::where('title', 'Child')->value('parent_id'));
    }

    public function test_index_requires_project_access(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/files?entity_id={$this->project->id}")->assertForbidden();
    }

    public function test_global_index_lists_personal_and_accessible_project_documents(): void
    {
        $user = $this->projectUser([]);
        $personal = File::factory()->create(['created_by' => $user->id, 'title' => 'Mine']);
        $projectDoc = $this->projectDocument(['title' => 'Project doc']);
        File::factory()->create(['title' => 'Someone else']);
        File::factory()->create(['entity_type' => Project::class, 'entity_id' => Project::factory()->create()->id, 'title' => 'Other project']);

        $titles = collect($this->getJson('/api/v1/files?global=1')->assertOk()->json())->pluck('title');

        $this->assertEqualsCanonicalizing(['Mine', 'Project doc'], $titles->all());
    }

    public function test_document_can_be_shared_publicly_and_unshared(): void
    {
        $file = $this->projectDocument(['title' => 'Public', 'content' => ['type' => 'doc', 'content' => []]]);
        $this->projectUser(['can-update-document']);

        $token = $this->postJson("/api/v1/files/{$file->id}/share")->assertOk()->json('share_token');

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/shared/d/{$token}")
            ->assertOk()
            ->assertJsonPath('title', 'Public')
            ->assertJsonMissingPath('yjs_state');

        $this->projectUser(['can-update-document']);
        $this->deleteJson("/api/v1/files/{$file->id}/share")->assertOk();
        $this->getJson("/api/v1/shared/d/{$token}")->assertNotFound();
    }

    public function test_sharing_requires_update_permission(): void
    {
        $file = $this->projectDocument();
        $this->projectUser([]);

        $this->postJson("/api/v1/files/{$file->id}/share")->assertForbidden();
        $this->assertNull($file->fresh()->share_token);
    }

    public function test_document_chat_is_created_once_and_joined(): void
    {
        $file = $this->projectDocument();
        $first = $this->projectUser([]);
        $chatId = $this->postJson("/api/v1/files/{$file->id}/chat")->assertOk()->json('chat_id');

        $second = $this->projectUser([]);
        $this->postJson("/api/v1/files/{$file->id}/chat")->assertOk()->assertJsonPath('chat_id', $chatId);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], Chat::findOrFail($chatId)->users()->pluck('users.id')->all());
        $this->getJson("/api/v1/files/{$file->id}")->assertJsonPath('chat_id', $chatId);
    }

    public function test_html_content_can_be_exported_to_pdf(): void
    {
        $this->actingAsUser($this->member());

        $response = $this->post('/api/v1/file-to-pdf', ['content' => '<h1>Hello</h1>']);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_export_as_pdf_requires_read_permission(): void
    {
        $file = $this->projectDocument();
        $this->actingAsUser($this->member());

        $this->postJson("/api/v1/files/{$file->id}/export-pdf")->assertForbidden();
        $this->assertNull($file->fresh()->share_token);
    }
}
