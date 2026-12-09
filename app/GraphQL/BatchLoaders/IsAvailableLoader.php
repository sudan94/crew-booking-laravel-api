<?php

declare(strict_types=1);

namespace App\GraphQL\BatchLoaders;

use App\Models\Booking;
use Carbon\CarbonInterface;
use GraphQL\Deferred;

/**
 * Answers isAvailable for many resources with one query.
 *
 * Each resolver calls load() with its resource ID and gets a Deferred back.
 * graphql-php runs all Deferreds after the rest of the level is resolved,
 * so by then every ID is collected and the first Deferred queries for all.
 */
final class IsAvailableLoader
{
    /** @var array<int, true> resource IDs asked about, as keys */
    private array $requested = [];

    /** @var array<int, true>|null resource IDs with a clash, as keys; null until queried */
    private ?array $busy = null;

    public function __construct(
        private readonly CarbonInterface $from,
        private readonly CarbonInterface $to,
    ) {}

    public function load(int $resourceId): Deferred
    {
        $this->requested[$resourceId] = true;

        return new Deferred(function () use ($resourceId): bool {
            $this->resolve();

            return ! isset($this->busy[$resourceId]);
        });
    }

    private function resolve(): void
    {
        if ($this->busy !== null) {
            return; // Already queried: the other 49 Deferreds land here.
        }

        $this->busy = [];

        $clashes = Booking::query()
            ->whereIn('resource_id', array_keys($this->requested))
            ->overlapping($this->from, $this->to)
            ->distinct()
            ->get(['resource_id']);

        foreach ($clashes as $clash) {
            $this->busy[$clash->resource_id] = true;
        }
    }
}
