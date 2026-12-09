<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Booking;
use App\Models\Project;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a crew member they've been booked. Queued: notify() only stores a job,
 * and a queue worker (php artisan queue:work) sends the mail.
 */
final class BookingConfirmed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Booking $booking) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $booking = $this->booking;
        $project = Project::query()->findOrFail($booking->project_id);

        return (new MailMessage)
            ->subject("You're booked: {$project->name}, {$booking->starts_at->format('D j M Y')}")
            ->greeting("Hi {$notifiable->name},")
            ->line("You've been booked for **{$project->name}**.")
            ->line('From: ' . $booking->starts_at->format('D j M Y, H:i') . ' UTC')
            ->line('Until: ' . $booking->ends_at->format('D j M Y, H:i') . ' UTC')
            ->line('All times are UTC.');
    }
}
