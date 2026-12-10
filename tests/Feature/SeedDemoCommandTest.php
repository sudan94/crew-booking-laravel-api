<?php

declare(strict_types=1);

use App\Models\Booking;
use App\Models\User;

it('does not seed again when the database already has users', function () {
    User::factory()->create();

    $this->artisan('app:seed-demo')
        ->expectsOutputToContain('skipping the demo seed')
        ->assertSuccessful();

    expect(User::query()->count())->toBe(1)
        ->and(Booking::query()->count())->toBe(0);
});
