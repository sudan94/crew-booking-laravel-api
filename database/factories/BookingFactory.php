<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Project;
use App\Models\Resource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Booking>
 */
class BookingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startsAt = CarbonImmutable::instance(fake()->dateTimeBetween('-1 month', '+1 month'))
            ->setTime(fake()->numberBetween(6, 18), 0);

        return [
            'project_id' => Project::factory(),
            'resource_id' => Resource::factory(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(fake()->numberBetween(1, 8)),
            'status' => BookingStatus::CONFIRMED,
            'created_by' => User::factory()->planner(),
        ];
    }

    /**
     * Book an exact slot. Strings are read as UTC.
     */
    public function between(string $startsAt, string $endsAt): static
    {
        return $this->state(fn (array $attributes) => [
            'starts_at' => CarbonImmutable::parse($startsAt, 'UTC'),
            'ends_at' => CarbonImmutable::parse($endsAt, 'UTC'),
        ]);
    }

    public function tentative(): static
    {
        return $this->state(fn (array $attributes) => ['status' => BookingStatus::TENTATIVE]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => ['status' => BookingStatus::CANCELLED]);
    }
}
