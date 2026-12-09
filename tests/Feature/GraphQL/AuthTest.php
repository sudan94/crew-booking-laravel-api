<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

const LOGIN = 'mutation ($email: String!, $password: String!) {
    login(email: $email, password: $password) { token user { id role } }
}';

beforeEach(function () {
    // The factory's password is "password".
    $this->user = User::factory()->create(['email' => 'casey@example.com']);
});

it('logs in and returns a token plus the user', function () {
    $response = $this->graphQL(LOGIN, ['email' => 'casey@example.com', 'password' => 'password'])
        ->assertJsonPath('data.login.user.id', (string) $this->user->id)
        ->assertJsonPath('data.login.user.role', 'CREW');

    expect($response->json('data.login.token'))->toBeString()->not->toBeEmpty()
        ->and(PersonalAccessToken::count())->toBe(1);
});

it('gives the same error for a wrong password and an unknown email', function (string $email, string $password) {
    $this->graphQL(LOGIN, ['email' => $email, 'password' => $password])
        ->assertGraphQLValidationError('email', __('auth.failed'));

    expect(PersonalAccessToken::count())->toBe(0);
})->with([
    'wrong password' => ['casey@example.com', 'wrong'],
    'unknown email' => ['nobody@example.com', 'password'],
]);

it('accepts the token as a Bearer header', function () {
    $token = $this->graphQL(LOGIN, ['email' => 'casey@example.com', 'password' => 'password'])
        ->json('data.login.token');

    $this->graphQL('{ me { id } }', [], [], ['Authorization' => "Bearer {$token}"])
        ->assertJsonPath('data.me.id', (string) $this->user->id);
});

it('rejects every query and protected mutation without a token', function (string $query) {
    $this->graphQL($query)->assertGraphQLErrorMessage('Unauthenticated.');
})->with([
    'me' => ['{ me { id } }'],
    'projects' => ['{ projects(first: 1) { edges { node { id } } } }'],
    'resources' => ['{ resources(first: 1) { edges { node { id } } } }'],
    'resource' => ['{ resource(id: 1) { id } }'],
    'bookings' => ['{ bookings(resourceId: 1, from: "2026-06-14T00:00:00Z", to: "2026-06-15T00:00:00Z") { edges { node { id } } } }'],
    'createBooking' => ['mutation { createBooking(projectId: 1, resourceId: 1, startsAt: "2026-06-14T10:00:00Z", endsAt: "2026-06-14T12:00:00Z") { id } }'],
    'cancelBooking' => ['mutation { cancelBooking(id: 1) { id } }'],
    'logout' => ['mutation { logout }'],
]);

it('rejects a made-up token', function () {
    $this->graphQL('{ me { id } }', [], [], ['Authorization' => 'Bearer 1|not-a-real-token'])
        ->assertGraphQLErrorMessage('Unauthenticated.');
});

it('revokes the token on logout, so it stops working', function () {
    $token = $this->graphQL(LOGIN, ['email' => 'casey@example.com', 'password' => 'password'])
        ->json('data.login.token');
    $header = ['Authorization' => "Bearer {$token}"];

    $this->graphQL('mutation { logout }', [], [], $header)->assertJsonPath('data.logout', true);

    expect(PersonalAccessToken::count())->toBe(0);

    // The guard caches the user within one PHP process; forget it to act like a new request.
    app('auth')->forgetGuards();
    $this->graphQL('{ me { id } }', [], [], $header)->assertGraphQLErrorMessage('Unauthenticated.');
});
