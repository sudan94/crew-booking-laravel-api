<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\BookingStatus;
use App\Models\Booking;

final class CancelBooking
{
    /**
     * Cancel a booking. No lock needed: cancelling only frees time, so two
     * cancels at once can never create a double booking. Cancelling twice is
     * harmless and returns the booking unchanged (idempotent).
     */
    public function handle(Booking $booking): Booking
    {
        if ($booking->status !== BookingStatus::CANCELLED) {
            $booking->update(['status' => BookingStatus::CANCELLED]);
        }

        return $booking;
    }
}
