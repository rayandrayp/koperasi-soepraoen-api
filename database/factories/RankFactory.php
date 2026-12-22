<?php

namespace Database\Factories;

use App\Models\Rank;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Rank>
 */
class RankFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Pangkat '.fake()->unique()->bothify('??-###'),
            'sort_order' => fake()->numberBetween(1, 99),
            'deduction_amount' => null,
            'is_active' => true,
        ];
    }
}
