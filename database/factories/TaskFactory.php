<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\TaskType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Task>
 */
class TaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->sentence(),
            'description' => null,
            'task_id' => fake()->unique()->bothify('TASK-####'),
            'created_by' => User::factory(),
            'project_id' => Project::factory(),
            'type_id' => TaskType::factory(),
        ];
    }
}
