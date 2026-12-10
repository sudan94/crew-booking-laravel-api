<?php

declare(strict_types=1);

it('shows the landing page with a link to GraphiQL and the demo logins', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Crew Booking API')
        ->assertSee(url('/graphiql'), false)
        ->assertSee('planner@example.com')
        ->assertDontSee('Laravel has an incredibly rich ecosystem');
});
