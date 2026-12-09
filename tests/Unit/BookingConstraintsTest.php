<?php

declare(strict_types=1);

use App\Models\Booking;
use Illuminate\Database\QueryException;

it('rejects a booking that ends before it starts', function () {
    Booking::factory()->between('2026-03-02 12:00', '2026-03-02 10:00')->create();
})->throws(QueryException::class, 'bookings_ends_after_starts');

it('rejects a zero-length booking', function () {
    Booking::factory()->between('2026-03-02 10:00', '2026-03-02 10:00')->create();
})->throws(QueryException::class, 'bookings_ends_after_starts');

it('accepts a booking that ends after it starts', function () {
    $booking = Booking::factory()->between('2026-03-02 10:00', '2026-03-02 12:00')->create();

    expect($booking->exists)->toBeTrue();
});
