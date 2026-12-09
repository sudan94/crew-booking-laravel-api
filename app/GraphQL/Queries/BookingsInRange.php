<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Booking;
use Illuminate\Database\Eloquent\Builder;

final class BookingsInRange
{
    /**
     * Query builder for the `bookings` query. @paginate does the paging.
     *
     * @param  array{resourceId: string, from: \Illuminate\Support\Carbon, to: \Illuminate\Support\Carbon}  $args
     * @return Builder<Booking>
     */
    public function __invoke(mixed $root, array $args): Builder
    {
        return Booking::query()
            ->where('resource_id', $args['resourceId'])
            ->overlapping($args['from'], $args['to'])
            ->orderBy('starts_at')
            ->orderBy('id');
    }
}
