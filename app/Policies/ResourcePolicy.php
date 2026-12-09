<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Resource;
use App\Models\User;

/**
 * Found automatically by Laravel: App\Models\Resource → App\Policies\ResourcePolicy.
 */
final class ResourcePolicy
{
    /**
     * Planners see every resource's bookings. Crew see only the bookings on
     * their own person resource (resources.user_id = their user id).
     */
    public function viewBookings(User $user, Resource $resource): bool
    {
        return $user->isPlanner() || $resource->user_id === $user->id;
    }
}
