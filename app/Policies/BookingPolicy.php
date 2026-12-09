<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Booking;
use App\Models\User;

/**
 * Found automatically by Laravel: App\Models\Booking → App\Policies\BookingPolicy.
 * Called from the schema by @canModel / @canFind.
 */
final class BookingPolicy
{
    /** Listing bookings without naming a resource (e.g. Project.bookings): planners only. */
    public function viewAny(User $user): bool
    {
        return $user->isPlanner();
    }

    public function create(User $user): bool
    {
        return $user->isPlanner();
    }

    public function cancel(User $user, Booking $booking): bool
    {
        return $user->isPlanner();
    }
}
