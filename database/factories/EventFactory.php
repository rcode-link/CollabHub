<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Event>
 */
class EventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'summary' => fake()->sentence(3),
            'start_time' => now()->addHour(),
            'end_time' => now()->addHours(2),
            'user_id' => User::factory(),
            'type' => 'event',
            'approved' => true,
        ];
    }
}
