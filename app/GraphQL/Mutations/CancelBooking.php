<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Actions\CancelBooking as CancelBookingAction;
use App\Models\Booking;

/**
 * Thin resolver: find the booking, hand it to the action.
 */
final class CancelBooking
{
    public function __construct(private readonly CancelBookingAction $cancelBooking) {}

    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): Booking
    {
        return $this->cancelBooking->handle(Booking::findOrFail($args['id']));
    }
}
