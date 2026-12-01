<?php

namespace Tests\Feature\Projects;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\MessageReaction;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsProjects;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use BuildsProjects;
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_open_tasks_lists_my_tasks_in_open_statuses(): void
    {
        $user = $this->actingAsUser($this->member());
        ['project' => $project, 'sprint' => $sprint, 'todo' => $todo, 'done' => $done] = $this->projectWithBoard();
        $open = Task::factory()->create(['project_id' => $project->id, 'user_id' => $user->id]);
        $closed = Task::factory()->create(['project_id' => $project->id, 'user_id' => $user->id]);
        $someoneElses = Task::factory()->create(['project_id' => $project->id]);
        $this->placeInSprint($open, $sprint, $todo);
        $this->placeInSprint($closed, $sprint, $done);
        $this->placeInSprint($someoneElses, $sprint, $todo);

        $this->getJson('/api/v1/dashboard/tasks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $open->id);
    }

    public function test_unread_messages_lists_chats_with_unread_messages(): void
    {
        $user = $this->actingAsUser($this->member());
        $other = User::factory()->create();
        $unreadChat = Chat::factory()->create(['chatable_id' => $other->id]);
        $readChat = Chat::factory()->create(['chatable_id' => $other->id]);
        foreach ([$unreadChat, $readChat] as $chat) {
            $chat->users()->attach([$user->id, $other->id]);
        }
        $unread = ChatMessage::create(['chat_id' => $unreadChat->id, 'user_id' => $other->id, 'message' => ['type' => 'doc', 'content' => []]]);
        $read = ChatMessage::create(['chat_id' => $readChat->id, 'user_id' => $other->id, 'message' => ['type' => 'doc', 'content' => []]]);
        MessageReaction::create(['chat_message_id' => $unread->id, 'user_id' => $user->id, 'reaction' => null]);
        MessageReaction::create(['chat_message_id' => $read->id, 'user_id' => $user->id, 'reaction' => 'seen']);

        $this->getJson('/api/v1/dashboard/messages')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $unreadChat->id)
            ->assertJsonPath('data.0.unreadMessages', 1);
    }
}
