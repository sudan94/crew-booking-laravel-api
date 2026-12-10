<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\Resource;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * User.email is personal data. Planners see every email; everyone else sees
 * only their own. Hidden emails resolve to null so the rest of the query works.
 */

beforeEach(function () {
    $this->planner = User::factory()->planner()->create(['email' => 'pat@example.com']);
    $this->crew = User::factory()->create(['email' => 'casey@example.com']);
    $this->otherCrew = User::factory()->create(['email' => 'robin@example.com']);

    $this->ownResource = Resource::factory()->person($this->crew)->create();
    $this->otherResource = Resource::factory()->person($this->otherCrew)->create();
    $this->project = Project::factory()->create(['created_by' => $this->planner->id]);
});

const RESOURCE_USER = 'query ($id: ID!) { resource(id: $id) { user { name email } } }';

it('hides another user\'s email from crew but keeps their name', function () {
    Sanctum::actingAs($this->crew);

    $this->graphQL(RESOURCE_USER, ['id' => $this->otherResource->id])
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.resource.user.name', $this->otherCrew->name)
        ->assertJsonPath('data.resource.user.email', null);
});

it('hides the project creator\'s email from crew', function () {
    Sanctum::actingAs($this->crew);

    $this->graphQL('{ projects(first: 10) { edges { node { creator { name email } } } } }')
        ->assertGraphQLErrorFree()
        ->assertJsonPath('data.projects.edges.0.node.creator.name', $this->planner->name)
        ->assertJsonPath('data.projects.edges.0.node.creator.email', null);
});

it('shows crew their own email', function () {
    Sanctum::actingAs($this->crew);

    $this->graphQL('{ me { email } }')
        ->assertJsonPath('data.me.email', 'casey@example.com');

    $this->graphQL(RESOURCE_USER, ['id' => $this->ownResource->id])
        ->assertJsonPath('data.resource.user.email', 'casey@example.com');
});

it('shows planners every email', function () {
    Sanctum::actingAs($this->planner);

    $this->graphQL(RESOURCE_USER, ['id' => $this->otherResource->id])
        ->assertJsonPath('data.resource.user.email', 'robin@example.com');
});

it('returns the email in the login response, before any token is sent', function () {
    $this->graphQL(
        'mutation { login(email: "casey@example.com", password: "password") { user { email } } }'
    )->assertJsonPath('data.login.user.email', 'casey@example.com');
});
