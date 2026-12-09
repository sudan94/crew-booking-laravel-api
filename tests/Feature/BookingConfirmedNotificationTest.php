<?php

declare(strict_types=1);

use App\Actions\CreateBooking;
use App\Enums\BookingStatus;
use App\Exceptions\BookingConflict;
use App\Models\Booking;
use App\Models\Project;
use App\Models\Resource;
use App\Models\User;
use App\Notifications\BookingConfirmed;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();

    $this->planner = User::factory()->planner()->create();
    $this->crew = User::factory()->create(['name' => 'Casey']);
    $this->project = Project::factory()->create(['name' => 'Evening News']);
    $this->person = Resource::factory()->person($this->crew)->create();

    $this->book = fn (Resource $resource, BookingStatus $status) => app(CreateBooking::class)->handle(
        creator: $this->planner,
        projectId: $this->project->id,
        resourceId: $resource->id,
        startsAt: CarbonImmutable::parse('2026-06-14 10:00', 'UTC'),
        endsAt: CarbonImmutable::parse('2026-06-14 12:00', 'UTC'),
        status: $status,
    );
});

it('emails the crew member when they are booked as confirmed', function () {
    $booking = ($this->book)($this->person, BookingStatus::CONFIRMED);

    Notification::assertSentTo($this->crew, BookingConfirmed::class, fn ($n) => $n->booking->is($booking));
    Notification::assertCount(1);
});

it('sends nothing for a tentative booking', function () {
    ($this->book)($this->person, BookingStatus::TENTATIVE);

    Notification::assertNothingSent();
});

it('sends nothing for equipment or rooms, which have no person', function () {
    ($this->book)(Resource::factory()->create(), BookingStatus::CONFIRMED);
    ($this->book)(Resource::factory()->room()->create(), BookingStatus::CONFIRMED);

    Notification::assertNothingSent();
});

it('sends nothing when the booking is refused', function () {
    Booking::factory()->for($this->person)->between('2026-06-14 11:00', '2026-06-14 13:00')->create();

    expect(fn () => ($this->book)($this->person, BookingStatus::CONFIRMED))->toThrow(BookingConflict::class);

    Notification::assertNothingSent();
});

it('is queued, not sent during the request', function () {
    expect(new BookingConfirmed(Booking::factory()->create()))->toBeInstanceOf(ShouldQueue::class);
});

it('says who, what and when, in UTC', function () {
    $booking = ($this->book)($this->person, BookingStatus::CONFIRMED);

    $mail = (new BookingConfirmed($booking))->toMail($this->crew);

    expect($mail->subject)->toBe("You're booked: Evening News, Sun 14 Jun 2026")
        ->and($mail->greeting)->toBe('Hi Casey,')
        ->and($mail->introLines)->toContain('From: Sun 14 Jun 2026, 10:00 UTC')
        ->and($mail->introLines)->toContain('Until: Sun 14 Jun 2026, 12:00 UTC');
});
