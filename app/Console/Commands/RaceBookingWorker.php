<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\CreateBooking;
use App\Enums\BookingStatus;
use App\Exceptions\BookingConflict;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * One contender in the double-booking race. tests/Concurrency starts 20 of
 * these as separate processes (separate DB connections). They all sleep until
 * the same start time, then try to book the same slot at once.
 *
 * Prints exactly one line: "OK <id>", "CONFLICT" or "ERROR <message>",
 * plus " LATE" if the worker was not ready before the start time (then the
 * race was not a real race, and the test fails).
 */
final class RaceBookingWorker extends Command
{
    protected $signature = 'booking:race-worker
        {resource : Resource ID}
        {project : Project ID}
        {user : ID of the creating user}
        {--start-at= : Unix time (float) at which to fire}
        {--without-lock : Skip the resource lock, to show the race}';

    protected $description = 'One process in the double-booking race test';

    public function handle(): int
    {
        $action = new CreateBooking(lockResource: ! $this->option('without-lock'));
        $user = User::findOrFail((int) $this->argument('user'));

        // Boot, connect to MySQL and load everything first, then wait for the
        // shared start time, so all workers hit the database together.
        $startAt = (float) $this->option('start-at');
        $waitMicroseconds = (int) (($startAt - microtime(true)) * 1_000_000);
        $late = $waitMicroseconds <= 0 ? ' LATE' : '';
        if ($waitMicroseconds > 0) {
            usleep($waitMicroseconds);
        }

        try {
            $booking = $action->handle(
                creator: $user,
                projectId: (int) $this->argument('project'),
                resourceId: (int) $this->argument('resource'),
                startsAt: CarbonImmutable::parse('2026-06-14 10:00', 'UTC'),
                endsAt: CarbonImmutable::parse('2026-06-14 12:00', 'UTC'),
                status: BookingStatus::CONFIRMED,
            );
            $this->line("OK {$booking->id}{$late}");
        } catch (BookingConflict) {
            $this->line('CONFLICT' . $late);
        } catch (\Throwable $e) {
            $this->line('ERROR ' . $e->getMessage() . $late);
        }

        return self::SUCCESS;
    }
}
