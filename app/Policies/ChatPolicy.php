<?php

namespace App\Policies;

use App\Models\Chat;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ChatPolicy
{
    /**
     * Members can read a chat. Task comment chats are also readable by anyone who can view the task's project.
     */
    public function view(User $user, Chat $chat): bool
    {
        return $this->isMember($user, $chat) || $this->canViewTaskProject($user, $chat);
    }

    /**
     * Posting follows read access; commenting on a task subscribes the author to its chat.
     */
    public function sendMessage(User $user, Chat $chat): bool
    {
        return $this->view($user, $chat);
    }

    public function update(User $user, Chat $chat): bool
    {
        return $this->isMember($user, $chat);
    }

    public function delete(User $user, Chat $chat): bool
    {
        return $this->isMember($user, $chat);
    }

    private function isMember(User $user, Chat $chat): bool
    {
        return $chat->users()->whereKey($user->id)->exists();
    }

    private function canViewTaskProject(User $user, Chat $chat): bool
    {
        if ($chat->chatable_type !== Task::class) {
            return false;
        }

        $projectId = Task::query()->whereKey($chat->chatable_id)->value('project_id');

        return $projectId !== null
            && Gate::forUser($user)->allows('check-permission', [(int) $projectId, 'can-view-project']);
    }
}
