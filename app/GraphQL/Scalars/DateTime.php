<?php

declare(strict_types=1);

namespace App\GraphQL\Scalars;

use Illuminate\Support\Carbon;
use Nuwave\Lighthouse\Schema\Types\Scalars\DateScalar;

/**
 * ISO 8601 date-time that enforces the UTC rule at the API edge.
 *
 * Input accepts any offset ("2026-06-14T18:00:00+02:00" or "...Z") and is
 * converted to UTC, because Eloquent writes Carbon values to DATETIME columns
 * without converting them. Output is always UTC with a "Z" suffix.
 */
final class DateTime extends DateScalar
{
    protected function format(Carbon $carbon): string
    {
        return $carbon->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    protected function parse(string $value): Carbon
    {
        $carbon = Carbon::createFromFormat(Carbon::ATOM, $value);

        if ($carbon === null) {
            throw new \InvalidArgumentException("Not an ISO 8601 date-time: {$value}");
        }

        return $carbon->utc();
    }
}
