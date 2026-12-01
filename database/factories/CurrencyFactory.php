<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Currency>
 */
class CurrencyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'currency' => fake()->unique()->randomElement(['EUR', 'USD', 'BAM', 'GBP', 'CHF', 'JPY', 'SEK', 'NOK']),
            'iso' => 'EUR',
            'format' => 'en_US',
        ];
    }
}
