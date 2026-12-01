<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Invoice>
 */
class InvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory()->state(['is_costumer_company' => true]),
            'date' => now(),
            'due_date' => now()->addDays(30),
            'number' => fake()->unique()->bothify('INV-TST-#####'),
            'sent' => false,
            'note' => '',
            'total' => 0,
            'discont' => 0,
        ];
    }
}
