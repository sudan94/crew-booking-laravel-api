<?php

declare(strict_types=1);

use App\Models\User;
use GraphQL\Type\Introspection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Depth and complexity limits (config/lighthouse.php, security).
 * Both checks are validation rules: an abusive query is rejected before any
 * resolver runs, so it never reaches the database.
 */

beforeEach(function () {
    Sanctum::actingAs(User::factory()->planner()->create());
});

/** Nest `resource { user { … } }` $levels times under `me`. */
function cyclicQuery(int $levels): string
{
    $inner = 'id';
    for ($i = 0; $i < $levels; $i++) {
        $inner = "resource { user { {$inner} } }";
    }

    return "{ me { {$inner} } }";
}

it('rejects a deeply nested cyclic query, and never touches the database', function () {
    DB::enableQueryLog();

    // Depth 20: cheap by complexity (22), so only the depth limit can stop it.
    $this->graphQL(cyclicQuery(10))
        ->assertGraphQLErrorMessage('Max query depth should be 15 but got 20.');

    expect(DB::getQueryLog())->toBe([]);
});

it('rejects a fan-out query whose result would multiply out, and never touches the database', function () {
    DB::enableQueryLog();

    // Depth 9 only, but 100 x 200 x 200 bookings: complexity 12,080,301.
    $response = $this->graphQL('{
        projects(first: 100) { edges { node {
            bookings(first: 200) { edges { node {
                project { bookings(first: 200) { edges { node { id } } } }
            } } }
        } } }
    }');

    // graphql-php stops counting once a subtree is over the limit, so the "got" number
    // in the message is a lower bound. Only the limit part is asserted.
    expect($response->json('errors.0.message'))->toStartWith('Max query complexity should be 20000 but got ')
        ->and(DB::getQueryLog())->toBe([]);
});

it('still allows the heaviest real query we measured', function () {
    // Planner dashboard: 20 projects x 50 bookings, complexity 9,101, depth 6.
    $this->graphQL('{ projects(first: 20) { edges { node { id name
        bookings(first: 50) { edges { node { id startsAt endsAt status resource { name type } } } }
    } } } }')->assertJsonMissingPath('errors');
});

it('still allows a cyclic query at a sensible depth', function () {
    $this->graphQL(cyclicQuery(3))->assertJsonMissingPath('errors');
});

it('still allows the GraphiQL introspection query, so the docs panel works', function () {
    $this->graphQL(Introspection::getIntrospectionQuery())
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.__schema.queryType.name', 'Query');
});
