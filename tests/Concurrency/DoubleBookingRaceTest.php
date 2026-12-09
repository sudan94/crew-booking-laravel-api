<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Project;
use App\Models\Resource;
use App\Models\User;
use Illuminate\Process\Pool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;

/*
 * The double-booking race, for real: 20 separate PHP processes, each with its
 * own MySQL connection, try to book the same resource for the same slot at the
 * same moment. (Not HTTP: `php artisan serve` handles one request at a time on
 * Windows, which would queue the requests and hide the race.)
 */

const RACE_WORKERS = 20;

/**
 * Run the race and return one output line per worker.
 *
 * @return Collection<int, string>
 */
function runRace(Resource $resource, bool $withLock): Collection
{
    $project = Project::factory()->create();
    $user = User::factory()->planner()->create();

    // Point the workers at the test database, not the dev one from .env.
    $db = config('database.connections.mysql');
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => $db['host'],
        'DB_PORT' => (string) $db['port'],
        'DB_DATABASE' => $db['database'],
        'DB_USERNAME' => $db['username'],
        'DB_PASSWORD' => $db['password'],
    ];

    // Give all workers time to boot before the shared start time.
    $startAt = sprintf('%.6F', microtime(true) + 8);

    $command = [
        PHP_BINARY, 'artisan', 'booking:race-worker',
        (string) $resource->id, (string) $project->id, (string) $user->id,
        "--start-at={$startAt}",
        ...($withLock ? [] : ['--without-lock']),
    ];

    $results = Process::pool(function (Pool $pool) use ($command, $env) {
        foreach (range(1, RACE_WORKERS) as $i) {
            $pool->path(base_path())->env($env)->timeout(60)->command($command);
        }
    })->start()->wait();

    return $results->collect()->map(fn ($result) => trim($result->output() . $result->errorOutput()));
}

it('lets exactly one of 20 simultaneous bookings through when the resource is locked', function () {
    $resource = Resource::factory()->create();

    $lines = runRace($resource, withLock: true);

    expect($lines->filter(fn ($l) => str_contains($l, 'LATE')))->toBeEmpty('a worker missed the start, so this was no real race')
        ->and($lines->filter(fn ($l) => str_starts_with($l, 'ERROR')))->toBeEmpty()
        ->and($lines->filter(fn ($l) => str_starts_with($l, 'OK')))->toHaveCount(1)
        ->and($lines->filter(fn ($l) => $l === 'CONFLICT'))->toHaveCount(RACE_WORKERS - 1)
        ->and(Booking::where('resource_id', $resource->id)->where('status', '!=', BookingStatus::CANCELLED)->count())->toBe(1);
});

/*
 * The demonstration: the same race without the lock. Its result varies from
 * run to run, so it asserts nothing about the count and only runs on request:
 *     RACE_DEMO=1 php artisan test --testsuite=Concurrency
 */
it('lets double bookings through without the lock (demonstration)', function () {
    $resource = Resource::factory()->create();

    $lines = runRace($resource, withLock: false);

    $ok = $lines->filter(fn ($l) => str_starts_with($l, 'OK'))->count();
    $stored = Booking::where('resource_id', $resource->id)->count();
    $late = $lines->filter(fn ($l) => str_contains($l, 'LATE'))->count();

    fwrite(STDERR, sprintf(
        "\n  WITHOUT LOCK: %d of %d workers booked the same slot (%d rows stored, %d conflicts, %d late)\n",
        $ok, RACE_WORKERS, $stored, $lines->filter(fn ($l) => $l === 'CONFLICT')->count(), $late,
    ));

    expect($lines->filter(fn ($l) => str_starts_with($l, 'ERROR')))->toBeEmpty();
})->skip(fn () => getenv('RACE_DEMO') !== '1', 'Demonstration only: set RACE_DEMO=1 to run it.');
