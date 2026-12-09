<?php

declare(strict_types=1);

use App\Models\Booking;
use App\Models\Project;
use App\Models\Resource;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

// Every query is behind @guard now (guests are covered in AuthTest).
beforeEach(function () {
    Sanctum::actingAs(User::factory()->planner()->create());
});

describe('me', function () {
    it('returns the logged-in user with their person resource', function () {
        $user = User::factory()->create();
        $resource = Resource::factory()->person($user)->create();

        $this->actingAs($user)
            ->graphQL('{ me { id email role resource { id type } } }')
            ->assertJsonPath('data.me.id', (string) $user->id)
            ->assertJsonPath('data.me.role', 'CREW')
            ->assertJsonPath('data.me.resource.id', (string) $resource->id)
            ->assertJsonPath('data.me.resource.type', 'PERSON');
    });
});

describe('projects', function () {
    it('pages through projects newest first with a connection', function () {
        Project::factory()->create(['starts_on' => '2026-01-01']);
        $newest = Project::factory()->create(['starts_on' => '2026-09-01']);
        Project::factory()->create(['starts_on' => '2026-05-01']);

        $this->graphQL('{ projects(first: 2) {
                edges { node { id startsOn creator { role } } }
                pageInfo { hasNextPage total }
            } }')
            ->assertJsonCount(2, 'data.projects.edges')
            ->assertJsonPath('data.projects.edges.0.node.id', (string) $newest->id)
            ->assertJsonPath('data.projects.edges.0.node.startsOn', '2026-09-01')
            ->assertJsonPath('data.projects.edges.0.node.creator.role', 'PLANNER')
            ->assertJsonPath('data.projects.pageInfo.hasNextPage', true)
            ->assertJsonPath('data.projects.pageInfo.total', 3);
    });
});

describe('resource', function () {
    it('finds one resource by id', function () {
        $resource = Resource::factory()->room()->create();

        $this->graphQL('query ($id: ID!) { resource(id: $id) { id type name } }', ['id' => $resource->id])
            ->assertJsonPath('data.resource.type', 'ROOM')
            ->assertJsonPath('data.resource.name', $resource->name);
    });

    it('returns null for an unknown id', function () {
        $this->graphQL('{ resource(id: 999999) { id } }')->assertJsonPath('data.resource', null);
    });
});

describe('bookings', function () {
    beforeEach(function () {
        $this->resource = Resource::factory()->create();
        $this->live = Booking::factory()->for($this->resource)->between('2026-06-14 10:00', '2026-06-14 12:00')->create();
        Booking::factory()->for($this->resource)->cancelled()->between('2026-06-14 10:00', '2026-06-14 12:00')->create();
        Booking::factory()->for($this->resource)->between('2026-06-14 12:00', '2026-06-14 14:00')->create(); // touching
        Booking::factory()->between('2026-06-14 10:00', '2026-06-14 12:00')->create(); // other resource
    });

    $query = 'query ($resourceId: ID!, $from: DateTime!, $to: DateTime!) {
        bookings(resourceId: $resourceId, from: $from, to: $to) {
            edges { node { id startsAt endsAt status } }
        }
    }';

    it('returns live bookings of the resource that overlap the range, in UTC', function () use ($query) {
        $this->graphQL($query, [
            'resourceId' => $this->resource->id,
            'from' => '2026-06-14T09:00:00Z',
            'to' => '2026-06-14T12:00:00Z',
        ])
            ->assertJsonCount(1, 'data.bookings.edges')
            ->assertJsonPath('data.bookings.edges.0.node.id', (string) $this->live->id)
            ->assertJsonPath('data.bookings.edges.0.node.startsAt', '2026-06-14T10:00:00Z')
            ->assertJsonPath('data.bookings.edges.0.node.status', 'CONFIRMED');
    });

    it('converts an input offset to UTC before querying', function () use ($query) {
        // 13:00–14:00 at +02:00 is 11:00–12:00 UTC: overlaps the live booking only.
        // Without conversion it would be read as 13:00–14:00 UTC and hit the touching one.
        $this->graphQL($query, [
            'resourceId' => $this->resource->id,
            'from' => '2026-06-14T13:00:00+02:00',
            'to' => '2026-06-14T14:00:00+02:00',
        ])
            ->assertJsonCount(1, 'data.bookings.edges')
            ->assertJsonPath('data.bookings.edges.0.node.id', (string) $this->live->id);
    });

    it('rejects a range where to is not after from', function () use ($query) {
        $this->graphQL($query, [
            'resourceId' => $this->resource->id,
            'from' => '2026-06-14T12:00:00Z',
            'to' => '2026-06-14T12:00:00Z',
        ])->assertGraphQLValidationKeys(['to']);
    });

    it('rejects a date-time that is not ISO 8601', function () use ($query) {
        $this->graphQL($query, [
            'resourceId' => $this->resource->id,
            'from' => '2026-06-14 09:00:00',
            'to' => '2026-06-14T12:00:00Z',
        ])
            ->assertJsonPath('errors.0.message', fn (string $message) => str_contains($message, '$from'))
            ->assertJsonMissingPath('data.bookings');
    });
});

describe('isAvailable', function () {
    it('is false when a live booking overlaps and true otherwise', function (string $from, string $to, bool $expected) {
        $resource = Resource::factory()->create();
        Booking::factory()->for($resource)->between('2026-06-14 10:00', '2026-06-14 12:00')->create();
        Booking::factory()->for($resource)->cancelled()->between('2026-06-14 14:00', '2026-06-14 16:00')->create();

        $this->graphQL('query ($id: ID!, $from: DateTime!, $to: DateTime!) {
                resource(id: $id) { isAvailable(from: $from, to: $to) }
            }', ['id' => $resource->id, 'from' => $from, 'to' => $to])
            ->assertJsonPath('data.resource.isAvailable', $expected);
    })->with([
        'overlapping' => ['2026-06-14T11:00:00Z', '2026-06-14T13:00:00Z', false],
        'touching the end' => ['2026-06-14T12:00:00Z', '2026-06-14T13:00:00Z', true],
        'only a cancelled booking' => ['2026-06-14T14:00:00Z', '2026-06-14T16:00:00Z', true],
    ]);
});
