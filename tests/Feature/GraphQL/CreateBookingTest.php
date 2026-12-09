<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Project;
use App\Models\Resource;
use App\Models\User;

/*
 * createBooking through the real GraphQL endpoint.
 *
 * These tests prove the logic: check, refuse, insert. They can NOT prove the
 * lock: RefreshDatabase runs everything in one transaction on one connection,
 * so there is never a second request to race with. That is step 4's job.
 */

const CREATE_BOOKING = 'mutation ($projectId: ID!, $resourceId: ID!, $startsAt: DateTime!, $endsAt: DateTime!, $status: BookingStatus) {
    createBooking(projectId: $projectId, resourceId: $resourceId, startsAt: $startsAt, endsAt: $endsAt, status: $status) {
        id startsAt endsAt status
        resource { id }
        project { id }
        creator { id }
    }
}';

beforeEach(function () {
    $this->planner = User::factory()->planner()->create();
    $this->project = Project::factory()->create();
    $this->resource = Resource::factory()->create();

    // Every test books against this: 10:00–12:00 UTC on 2026-06-14.
    $this->existing = Booking::factory()
        ->for($this->resource)
        ->between('2026-06-14 10:00', '2026-06-14 12:00')
        ->create();

    $this->book = fn (string $from, string $to, array $extra = []) => $this->actingAs($this->planner)
        ->graphQL(CREATE_BOOKING, [
            'projectId' => $this->project->id,
            'resourceId' => $this->resource->id,
            'startsAt' => "2026-06-14T{$from}:00Z",
            'endsAt' => "2026-06-14T{$to}:00Z",
            ...$extra,
        ]);
});

describe('a free slot', function () {
    it('creates the booking and returns it', function () {
        $response = ($this->book)('13:00', '15:00')
            ->assertJsonPath('data.createBooking.startsAt', '2026-06-14T13:00:00Z')
            ->assertJsonPath('data.createBooking.endsAt', '2026-06-14T15:00:00Z')
            ->assertJsonPath('data.createBooking.status', 'TENTATIVE')
            ->assertJsonPath('data.createBooking.resource.id', (string) $this->resource->id)
            ->assertJsonPath('data.createBooking.project.id', (string) $this->project->id)
            ->assertJsonPath('data.createBooking.creator.id', (string) $this->planner->id);

        $booking = Booking::findOrFail($response->json('data.createBooking.id'));
        expect($booking->created_by)->toBe($this->planner->id)
            ->and($booking->status)->toBe(BookingStatus::TENTATIVE);
    });

    it('uses the status that was asked for', function () {
        ($this->book)('13:00', '15:00', ['status' => 'CONFIRMED'])
            ->assertJsonPath('data.createBooking.status', 'CONFIRMED');
    });

    it('allows a slot that touches the existing booking', function (string $from, string $to) {
        ($this->book)($from, $to)->assertJsonMissingPath('errors');

        expect(Booking::count())->toBe(2);
    })->with([
        'ends when existing starts' => ['08:00', '10:00'],
        'starts when existing ends' => ['12:00', '14:00'],
    ]);

    it('allows a slot that only clashes with a cancelled booking', function () {
        $this->existing->update(['status' => BookingStatus::CANCELLED]);

        ($this->book)('10:00', '12:00')->assertJsonMissingPath('errors');
    });

    it('allows the same time on a different resource', function () {
        $other = Resource::factory()->create();

        $this->actingAs($this->planner)->graphQL(CREATE_BOOKING, [
            'projectId' => $this->project->id,
            'resourceId' => $other->id,
            'startsAt' => '2026-06-14T10:00:00Z',
            'endsAt' => '2026-06-14T12:00:00Z',
        ])->assertJsonMissingPath('errors');
    });

    it('stores an input with an offset in UTC', function () {
        // 15:00–16:00 at +02:00 is 13:00–14:00 UTC.
        $response = $this->actingAs($this->planner)->graphQL(CREATE_BOOKING, [
            'projectId' => $this->project->id,
            'resourceId' => $this->resource->id,
            'startsAt' => '2026-06-14T15:00:00+02:00',
            'endsAt' => '2026-06-14T16:00:00+02:00',
        ]);

        $booking = Booking::findOrFail($response->json('data.createBooking.id'));
        expect($booking->getRawOriginal('starts_at'))->toBe('2026-06-14 13:00:00');
    });
});

describe('a clash', function () {
    it('refuses with BOOKING_CONFLICT and the clashing booking id', function () {
        ($this->book)('11:00', '13:00')
            ->assertJsonPath('errors.0.extensions.code', 'BOOKING_CONFLICT')
            ->assertJsonPath('errors.0.extensions.conflictingBookingIds', [$this->existing->id])
            ->assertJsonPath('data', null);

        expect(Booking::count())->toBe(1);
    });

    it('refuses a tentative clash too', function () {
        $this->existing->update(['status' => BookingStatus::TENTATIVE]);

        ($this->book)('10:30', '11:30')
            ->assertJsonPath('errors.0.extensions.code', 'BOOKING_CONFLICT');
    });

    it('lists every clashing booking', function () {
        $afternoon = Booking::factory()
            ->for($this->resource)
            ->between('2026-06-14 14:00', '2026-06-14 16:00')
            ->create();

        $ids = ($this->book)('09:00', '15:00')->json('errors.0.extensions.conflictingBookingIds');

        expect($ids)->toEqualCanonicalizing([$this->existing->id, $afternoon->id]);
    });
});

describe('validation', function () {
    it('rejects an end that is not after the start', function () {
        ($this->book)('13:00', '13:00')->assertGraphQLValidationKeys(['endsAt']);
    });

    it('rejects an unknown resource', function () {
        ($this->book)('13:00', '15:00', ['resourceId' => 999999])
            ->assertGraphQLValidationKeys(['resourceId']);
    });

    it('rejects an unknown project', function () {
        ($this->book)('13:00', '15:00', ['projectId' => 999999])
            ->assertGraphQLValidationKeys(['projectId']);
    });
});
