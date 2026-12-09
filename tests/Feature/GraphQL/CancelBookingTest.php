<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Project;
use App\Models\User;

const CANCEL_BOOKING = 'mutation ($id: ID!) { cancelBooking(id: $id) { id status } }';

beforeEach(function () {
    $this->planner = User::factory()->planner()->create();
    $this->booking = Booking::factory()->between('2026-06-14 10:00', '2026-06-14 12:00')->create();
});

it('cancels a booking', function () {
    $this->actingAs($this->planner)
        ->graphQL(CANCEL_BOOKING, ['id' => $this->booking->id])
        ->assertJsonPath('data.cancelBooking.status', 'CANCELLED');

    expect($this->booking->fresh()->status)->toBe(BookingStatus::CANCELLED);
});

it('is harmless to cancel twice', function () {
    $this->actingAs($this->planner)->graphQL(CANCEL_BOOKING, ['id' => $this->booking->id]);

    $this->actingAs($this->planner)
        ->graphQL(CANCEL_BOOKING, ['id' => $this->booking->id])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.cancelBooking.status', 'CANCELLED');
});

it('frees the slot for a new booking', function () {
    $this->actingAs($this->planner)->graphQL(CANCEL_BOOKING, ['id' => $this->booking->id]);

    $this->actingAs($this->planner)->graphQL(
        'mutation ($p: ID!, $r: ID!) {
            createBooking(projectId: $p, resourceId: $r, startsAt: "2026-06-14T10:00:00Z", endsAt: "2026-06-14T12:00:00Z") { id }
        }',
        ['p' => Project::factory()->create()->id, 'r' => $this->booking->resource_id],
    )->assertJsonMissingPath('errors');
});

it('rejects an unknown booking id', function () {
    $this->actingAs($this->planner)
        ->graphQL(CANCEL_BOOKING, ['id' => 999999])
        ->assertGraphQLValidationKeys(['id']);
});
