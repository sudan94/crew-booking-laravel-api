<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Actions\CreateBooking as CreateBookingAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Support\Carbon;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

/**
 * Thin resolver: GraphQL args in, action call, model out. No business logic here.
 */
final class CreateBooking
{
    public function __construct(private readonly CreateBookingAction $createBooking) {}

    /**
     * @param  array{projectId: string, resourceId: string, startsAt: Carbon, endsAt: Carbon, status: BookingStatus}  $args
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): Booking
    {
        /** @var User $creator */
        $creator = $context->user();

        return $this->createBooking->handle(
            creator: $creator,
            projectId: (int) $args['projectId'],
            resourceId: (int) $args['resourceId'],
            startsAt: $args['startsAt'],
            endsAt: $args['endsAt'],
            status: $args['status'],
        );
    }
}
