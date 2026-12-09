<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\BookingStatus;
use App\Exceptions\BookingConflict;
use App\Models\Booking;
use App\Models\Resource;
use App\Models\User;
use App\Notifications\BookingConfirmed;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class CreateBooking
{
    /**
     * @param  bool  $lockResource  Always true in the app. Only the race demonstration
     *                              (booking:race-worker --without-lock) turns it off,
     *                              to measure how many double bookings get through.
     */
    public function __construct(private readonly bool $lockResource = true) {}

    /**
     * Book a resource for [startsAt, endsAt), refusing double bookings.
     *
     * @throws BookingConflict when a live booking of the resource overlaps
     */
    public function handle(
        User $creator,
        int $projectId,
        int $resourceId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        BookingStatus $status,
    ): Booking {
        $booking = DB::transaction(function () use ($creator, $projectId, $resourceId, $startsAt, $endsAt, $status): Booking {
            // 1. Lock the resource row: SELECT ... FOR UPDATE. A second request for the
            //    same resource waits here until this transaction commits or rolls back.
            //    We lock the resource, not the bookings: when the slot is free there are
            //    no booking rows to lock, and a free slot is exactly when two requests race.
            if ($this->lockResource) {
                Resource::query()->whereKey($resourceId)->lockForUpdate()->firstOrFail();
            }

            // 2. Check for overlaps. Safe now: nobody else can insert for this resource
            //    until we're done.
            $conflictingIds = array_values(Booking::query()
                ->where('resource_id', $resourceId)
                ->overlapping($startsAt, $endsAt)
                ->orderBy('id')
                ->get(['id'])
                ->map(static fn (Booking $clash): int => $clash->id)
                ->all());

            if ($conflictingIds !== []) {
                throw new BookingConflict($conflictingIds);
            }

            // 3. Insert. The lock is released when the transaction commits.
            return Booking::create([
                'project_id' => $projectId,
                'resource_id' => $resourceId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => $status,
                'created_by' => $creator->id,
            ]);
        });

        // 4. After the commit, never inside the transaction: a rolled-back booking
        //    must not send an email. Only person resources have someone to tell.
        if ($booking->status === BookingStatus::CONFIRMED) {
            $booking->resource?->user?->notify(new BookingConfirmed($booking));
        }

        return $booking;
    }
}
