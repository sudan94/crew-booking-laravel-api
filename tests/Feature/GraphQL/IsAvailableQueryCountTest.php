<?php

declare(strict_types=1);

use App\Models\Booking;
use App\Models\Resource;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Sanctum::actingAs(User::factory()->planner()->create());
});

/*
 * N+1 in a computed field. Lighthouse batches relationship directives
 * (@belongsTo, @hasMany, ...) on its own, but not a custom @field resolver.
 * This test pins the number of SQL queries for 50 resources with isAvailable.
 */
it('loads isAvailable for 50 resources with a fixed number of queries', function () {
    $resources = Resource::factory()->count(50)->create();

    // Every even resource has a booking that clashes with the window.
    foreach ($resources->values() as $i => $resource) {
        if ($i % 2 === 0) {
            Booking::factory()->for($resource)->between('2026-06-14 10:00', '2026-06-14 12:00')->create();
        }
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = $this->graphQL('{
        resources(first: 50) {
            edges { node { id isAvailable(from: "2026-06-14T11:00:00Z", to: "2026-06-14T13:00:00Z") } }
        }
    }');

    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    // Correctness first: a batched version must give the same answers.
    $available = collect($response->json('data.resources.edges'))
        ->mapWithKeys(fn (array $edge) => [$edge['node']['id'] => $edge['node']['isAvailable']]);
    expect($available)->toHaveCount(50);
    foreach ($resources->values() as $i => $resource) {
        expect($available[(string) $resource->id])->toBe($i % 2 !== 0);
    }

    fwrite(STDERR, "\n  isAvailable for 50 resources: {$queryCount} queries\n");

    // Measured 2026-12-09.
    // Naive resolver: 51 = 1 select on resources + 50 EXISTS, one per resource.
    // Batch loader:    2 = 1 select on resources + 1 select distinct resource_id ... where resource_id in (50 ids).
    // (No count(*) either way: Lighthouse uses simple pagination when pageInfo is not selected.)
    expect($queryCount)->toBe(2);
});

it('keeps aliased isAvailable fields with different windows apart', function () {
    $resource = Resource::factory()->create();
    Booking::factory()->for($resource)->between('2026-06-14 10:00', '2026-06-14 12:00')->create();

    // The loader is keyed by field path. Aliases give different paths
    // (…node.morning vs …node.evening), so each window gets its own loader.
    $this->graphQL('{
        resources(first: 10) {
            edges { node {
                morning: isAvailable(from: "2026-06-14T11:00:00Z", to: "2026-06-14T13:00:00Z")
                evening: isAvailable(from: "2026-06-14T18:00:00Z", to: "2026-06-14T20:00:00Z")
            } }
        }
    }')
        ->assertJsonPath('data.resources.edges.0.node.morning', false)
        ->assertJsonPath('data.resources.edges.0.node.evening', true);
});
