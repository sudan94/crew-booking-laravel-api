<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Found automatically by Laravel: App\Models\User → App\Policies\UserPolicy.
 */
final class UserPolicy
{
    /**
     * An email address is personal data. Planners need it to contact crew;
     * crew only ever need their own.
     */
    public function viewEmail(User $viewer, User $target): bool
    {
        return $viewer->isPlanner() || $viewer->id === $target->id;
    }
}
