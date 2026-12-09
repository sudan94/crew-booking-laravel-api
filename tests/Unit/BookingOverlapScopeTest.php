<?php

declare(strict_types=1);

use App\Models\Booking;
use App\Models\Resource;
use Carbon\CarbonImmutable;

/*
 * The existing booking in every case is 10:00–12:00 on 2026-03-02 (UTC).
 * Slots are half-open, [start, end): 12:00 is free for the next booking.
 *
 * The scope under test:
 *     Booking::query()->overlapping(CarbonInterface $start, CarbonInterface $end)
 * It filters on time and status only. Callers add the resource filter.
 */

function slot(string $time): CarbonImmutable
{
    return CarbonImmutable::parse("2026-03-02 {$time}:00", 'UTC');
}

beforeEach(function () {
    $this->resource = Resource::factory()->create();
});

function existingBooking(Resource $resource, string $status = 'confirmed'): Booking
{
    return Booking::factory()
        ->for($resource)
        ->between('2026-03-02 10:00', '2026-03-02 12:00')
        ->state(['status' => $status])
        ->create();
}

/** @return list<int> */
function clashingIds(Resource $resource, string $from, string $to): array
{
    return Booking::query()
        ->where('resource_id', $resource->id)
        ->overlapping(slot($from), slot($to))
        ->pluck('id')
        ->all();
}

it('finds a clash for an overlapping slot', function (string $from, string $to) {
    $existing = existingBooking($this->resource);

    expect(clashingIds($this->resource, $from, $to))->toBe([$existing->id]);
})->with([
    'identical slot' => ['10:00', '12:00'],
    'new contains existing' => ['09:00', '13:00'],
    'new contained in existing' => ['10:30', '11:30'],
    'partial overlap from the left' => ['09:00', '11:00'],
    'partial overlap from the right' => ['11:00', '13:00'],
    'same start, ends earlier' => ['10:00', '11:00'],
    'same end, starts later' => ['11:00', '12:00'],
    'overlaps by one minute at the end' => ['11:59', '13:00'],
    'overlaps by one minute at the start' => ['09:00', '10:01'],
]);

it('finds no clash for a slot that does not overlap', function (string $from, string $to) {
    existingBooking($this->resource);

    expect(clashingIds($this->resource, $from, $to))->toBe([]);
})->with([
    'touching: new ends when existing starts' => ['08:00', '10:00'],
    'touching: new starts when existing ends' => ['12:00', '14:00'],
    'entirely before' => ['07:00', '09:00'],
    'entirely after' => ['13:00', '15:00'],
]);

it('ignores cancelled bookings', function () {
    existingBooking($this->resource, 'cancelled');

    expect(clashingIds($this->resource, '10:00', '12:00'))->toBe([]);
});

it('treats a tentative booking as blocking', function () {
    $existing = existingBooking($this->resource, 'tentative');

    expect(clashingIds($this->resource, '11:00', '13:00'))->toBe([$existing->id]);
});

it('returns only the live booking when a cancelled one sits on the same slot', function () {
    existingBooking($this->resource, 'cancelled');
    $live = existingBooking($this->resource, 'confirmed');

    expect(clashingIds($this->resource, '09:00', '13:00'))->toBe([$live->id]);
});

it('returns every clashing booking when the new slot spans several', function () {
    $morning = Booking::factory()->for($this->resource)->between('2026-03-02 08:00', '2026-03-02 10:00')->create();
    $midday = existingBooking($this->resource);
    Booking::factory()->for($this->resource)->between('2026-03-02 14:00', '2026-03-02 16:00')->create();

    expect(clashingIds($this->resource, '09:00', '13:00'))
        ->toEqualCanonicalizing([$morning->id, $midday->id]);
});

it('composes with a resource filter, so other resources do not clash', function () {
    existingBooking(Resource::factory()->create());

    expect(clashingIds($this->resource, '10:00', '12:00'))->toBe([]);
});
