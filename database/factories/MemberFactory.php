<?php

namespace Database\Factories;

use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Models\Member;
use App\Models\User;
use App\Models\WorkUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Member>
 */
class MemberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = (string) fake()->unique()->numberBetween(10000000, 999999999999999999);
        $name = fake()->firstName().' '.fake()->lastName();

        return [
            'member_number' => $number,
            'user_id' => User::factory()->state(['username' => $number, 'name' => $name])
                ->afterCreating(fn (User $user) => $user->assignRole(Role::Anggota->value)),
            'name' => $name,
            'work_unit_id' => WorkUnit::factory(),
            'phone' => '0812'.fake()->numerify('#######'),
            'status' => MemberStatus::Active,
            'membership_status' => MembershipStatus::Active,
            'joined_at' => now()->subYear()->toDateString(),
            'salary_deduction_amount' => 200000,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => MemberStatus::Inactive]);
    }
}
