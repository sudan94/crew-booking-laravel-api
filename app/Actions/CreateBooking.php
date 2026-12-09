<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\BookingStatus;
use App\Exceptions\BookingConflict;
use App\Models\Booking;
use App\Models\User;
use Carbon\CarbonInterface;

final class CreateBooking
{
    /**
     * Book a resource for [startsAt, endsAt), refusing double bookings.
     *
     * @throws BookingConflict when a live booking of the resource overlaps
     */
    public function handle(
        User $creator,
        int $projectId,
        int $resourceId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        BookingStatus $status,
    ): Booking {
        // TODO(Sudan): transaction → lock the resource row → overlap check → insert.
        throw new \LogicException('Not implemented yet.');
    }
}
