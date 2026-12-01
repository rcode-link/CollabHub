<?php

namespace Tests\Concerns;

use App\Models\Board;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskSprint;
use App\Models\TaskStatuses;

trait BuildsProjects
{
    /**
     * A project with one scrum board, an active sprint and two ordered statuses (To do → Done).
     *
     * @return array{project: Project, board: Board, sprint: Sprint, todo: TaskStatuses, done: TaskStatuses}
     */
    protected function projectWithBoard(array $projectAttributes = []): array
    {
        $project = Project::factory()->create($projectAttributes);
        $board = Board::factory()->create(['project_id' => $project->id]);
        $sprint = Sprint::factory()->create(['board_id' => $board->id, 'is_active' => true]);
        $todo = TaskStatuses::factory()->create([
            'title' => 'To do', 'order' => 1, 'open' => true, 'project_id' => $project->id, 'board_id' => $board->id,
        ]);
        $done = TaskStatuses::factory()->create([
            'title' => 'Done', 'order' => 2, 'open' => false, 'project_id' => $project->id, 'board_id' => $board->id,
        ]);

        return compact('project', 'board', 'sprint', 'todo', 'done');
    }

    protected function placeInSprint(Task $task, Sprint $sprint, TaskStatuses $status): TaskSprint
    {
        return TaskSprint::query()->create([
            'task_id' => $task->id,
            'sprint_id' => $sprint->id,
            'task_status_id' => $status->id,
        ]);
    }
}
