<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ResourceType;
use App\Models\Resource;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Resource>
 */
class ResourceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => ResourceType::Equipment,
            'name' => ucfirst(fake()->words(2, true)),
            'user_id' => null,
        ];
    }

    public function person(?User $user = null): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ResourceType::Person,
            'user_id' => $user->id ?? User::factory(),
        ]);
    }

    public function room(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ResourceType::Room,
            'name' => 'Studio ' . fake()->unique()->bothify('?##'),
        ]);
    }
}
