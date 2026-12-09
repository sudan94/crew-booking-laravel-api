<?php

declare(strict_types=1);

use App\Models\User;
use GraphQL\Validator\Rules\DisableIntrospection;
use Laravel\Sanctum\Sanctum;

/*
 * Introspection is on by default so GraphiQL works on the live demo.
 * See docs/DECISIONS.md. One env variable turns it off.
 */

beforeEach(function () {
    Sanctum::actingAs(User::factory()->planner()->create());
});

it('is on by default, so GraphiQL can load the schema', function () {
    $this->graphQL('{ __schema { queryType { name } } }')
        ->assertJsonPath('data.__schema.queryType.name', 'Query');
});

it('can be switched off', function () {
    config(['lighthouse.security.disable_introspection' => DisableIntrospection::ENABLED]);

    $this->graphQL('{ __schema { queryType { name } } }')
        ->assertGraphQLErrorMessage('GraphQL introspection is not allowed, but the query contained __schema or __type');
});
