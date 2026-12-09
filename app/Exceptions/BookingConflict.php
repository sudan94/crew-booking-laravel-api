<?php

declare(strict_types=1);

namespace App\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;
use RuntimeException;

/**
 * The requested slot clashes with live bookings of the same resource.
 * Lighthouse turns it into a GraphQL error with:
 *   extensions: { code: "BOOKING_CONFLICT", conflictingBookingIds: [...] }
 */
final class BookingConflict extends RuntimeException implements ClientAware, ProvidesExtensions
{
    /**
     * @param  list<int>  $conflictingBookingIds
     */
    public function __construct(public readonly array $conflictingBookingIds)
    {
        parent::__construct('The resource is already booked for part of this time.');
    }

    /** Safe to show the message to the client (otherwise it becomes "Internal server error"). */
    public function isClientSafe(): bool
    {
        return true;
    }

    /** @return array{code: string, conflictingBookingIds: list<int>} */
    public function getExtensions(): array
    {
        return [
            'code' => 'BOOKING_CONFLICT',
            'conflictingBookingIds' => $this->conflictingBookingIds,
        ];
    }
}
