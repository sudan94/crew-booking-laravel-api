<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Project;
use App\Models\Resource;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * Every role against every operation, allowed and forbidden.
 *   planner: everything
 *   crew:    read-only, and bookings only on their own person resource
 */

const NOT_AUTHORIZED = 'This action is unauthorized.';

beforeEach(function () {
    $this->planner = User::factory()->planner()->create();
    $this->crew = User::factory()->create();

    $this->project = Project::factory()->create();
    $this->ownResource = Resource::factory()->person($this->crew)->create();
    $this->otherCrewResource = Resource::factory()->person()->create();
    $this->camera = Resource::factory()->create();

    $this->ownBooking = Booking::factory()->for($this->project)->for($this->ownResource)
        ->between('2026-06-14 10:00', '2026-06-14 12:00')->create();
    $this->otherCrewBooking = Booking::factory()->for($this->project)->for($this->otherCrewResource)
        ->between('2026-06-14 10:00', '2026-06-14 12:00')->create();
    $this->cameraBooking = Booking::factory()->for($this->project)->for($this->camera)
        ->between('2026-06-14 10:00', '2026-06-14 12:00')->create();

    $this->as = function (string $role) {
        Sanctum::actingAs($role === 'planner' ? $this->planner : $this->crew);

        return $this;
    };
});

function bookingsOf(Resource $resource): array
{
    return [
        'query ($id: ID!) { bookings(resourceId: $id, from: "2026-06-14T00:00:00Z", to: "2026-06-15T00:00:00Z") { edges { node { id } } } }',
        ['id' => $resource->id],
    ];
}

describe('createBooking', function () {
    $mutation = 'mutation ($p: ID!, $r: ID!) {
        createBooking(projectId: $p, resourceId: $r, startsAt: "2026-06-15T10:00:00Z", endsAt: "2026-06-15T12:00:00Z") { id }
    }';

    it('is allowed for a planner', function () use ($mutation) {
        ($this->as)('planner')->graphQL($mutation, ['p' => $this->project->id, 'r' => $this->camera->id])
            ->assertJsonMissingPath('errors');

        expect(Booking::count())->toBe(4);
    });

    it('is forbidden for crew, even on their own resource', function () use ($mutation) {
        ($this->as)('crew')->graphQL($mutation, ['p' => $this->project->id, 'r' => $this->ownResource->id])
            ->assertGraphQLErrorMessage(NOT_AUTHORIZED);

        expect(Booking::count())->toBe(3);
    });
});

describe('cancelBooking', function () {
    $mutation = 'mutation ($id: ID!) { cancelBooking(id: $id) { status } }';

    it('is allowed for a planner', function () use ($mutation) {
        ($this->as)('planner')->graphQL($mutation, ['id' => $this->cameraBooking->id])
            ->assertJsonPath('data.cancelBooking.status', 'CANCELLED');
    });

    it('is forbidden for crew, even on their own booking', function () use ($mutation) {
        ($this->as)('crew')->graphQL($mutation, ['id' => $this->ownBooking->id])
            ->assertGraphQLErrorMessage(NOT_AUTHORIZED);

        expect($this->ownBooking->fresh()->status)->toBe(BookingStatus::CONFIRMED);
    });
});

describe('bookings query', function () {
    it('lets a planner read any resource', function (string $resource) {
        ($this->as)('planner')->graphQL(...bookingsOf($this->{$resource}))
            ->assertJsonCount(1, 'data.bookings.edges');
    })->with(['ownResource', 'otherCrewResource', 'camera']);

    it('lets crew read their own person resource', function () {
        ($this->as)('crew')->graphQL(...bookingsOf($this->ownResource))
            ->assertJsonPath('data.bookings.edges.0.node.id', (string) $this->ownBooking->id);
    });

    it('forbids crew from reading any other resource', function (string $resource) {
        ($this->as)('crew')->graphQL(...bookingsOf($this->{$resource}))
            ->assertGraphQLErrorMessage(NOT_AUTHORIZED)
            ->assertJsonPath('data', null);
    })->with([
        'another crew member' => ['otherCrewResource'],
        'equipment' => ['camera'],
    ]);
});

describe('Project.bookings (the back door)', function () {
    $query = '{ projects(first: 5) { edges { node { id bookings(first: 10) { edges { node { id } } } } } } }';

    it('lists all bookings of a project for a planner', function () use ($query) {
        ($this->as)('planner')->graphQL($query)
            ->assertJsonCount(3, 'data.projects.edges.0.node.bookings.edges');
    });

    it('is forbidden for crew', function () use ($query) {
        ($this->as)('crew')->graphQL($query)->assertGraphQLErrorMessage(NOT_AUTHORIZED);
    });
});

describe('reads crew may do', function () {
    it('works for crew', function (string $query) {
        ($this->as)('crew')->graphQL($query)->assertJsonMissingPath('errors');
    })->with([
        'me' => ['{ me { id resource { id } } }'],
        'projects without bookings' => ['{ projects(first: 5) { edges { node { id name } } } }'],
        'resources with isAvailable' => ['{ resources(first: 5) { edges { node { id isAvailable(from: "2026-06-14T10:00:00Z", to: "2026-06-14T11:00:00Z") } } } }'],
        'a single resource' => ['{ resource(id: 1) { id } }'],
    ]);
});
