<?php

namespace Database\Factories;

use App\Models\Satker;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Satker>
 */
class SatkerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Satker '.fake()->unique()->bothify('??-###'),
            'is_active' => true,
        ];
    }
}
