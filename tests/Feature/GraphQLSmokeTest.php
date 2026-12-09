<?php

declare(strict_types=1);

it('serves GraphiQL', function () {
    $this->get('/graphiql')->assertOk();
});

it('answers a GraphQL introspection query', function () {
    $this->postJson('/graphql', ['query' => '{ __schema { queryType { name } } }'])
        ->assertOk()
        ->assertJsonPath('data.__schema.queryType.name', 'Query');
});
