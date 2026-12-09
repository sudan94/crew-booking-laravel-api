<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startsOn = fake()->dateTimeBetween('-1 year', '+6 months');
        $words = fake()->words(3, true); // typed array|string; a string when asText is true
        assert(is_string($words));

        return [
            'name' => ucfirst($words),
            'starts_on' => $startsOn,
            'ends_on' => (clone $startsOn)->modify('+' . fake()->numberBetween(7, 120) . ' days'),
            'created_by' => User::factory()->planner(),
        ];
    }
}
