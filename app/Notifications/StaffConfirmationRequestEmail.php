<?php

namespace App\Notifications;

use App\Models\ResourceConfirmation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StaffConfirmationRequestEmail extends Notification implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(
        private readonly ResourceConfirmation $confirmation,
        private readonly string $token,
        private readonly bool $reminder = false,
    ) {
        $this->afterCommit();
        $this->onQueue('notifications');
    }

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->confirmation->booking;
        $url = route('public.staff-confirmations.show', [$this->confirmation, $this->token]);
        $start = $booking->appointment->starts_at_utc
            ->setTimezone($booking->appointment->scheduling_timezone)
            ->format('D, M j Y · g:i A');
        $requirement = $this->confirmation->replacement_group
            ? 'One confirmation from the “'.$this->confirmation->replacement_group.'” replacement group is required'
            : ($this->confirmation->is_required ? 'Your confirmation is required' : 'You are an optional resource');

        $asset = $this->confirmation->resource->type !== 'person';
        if ($asset) {
            $requirement = 'Please confirm availability of '.$this->confirmation->resource->name;
        }

        $message = (new MailMessage)
            ->subject(($this->reminder ? 'Reminder: ' : '').($asset
                ? 'Availability request for '.$this->confirmation->resource->name
                : 'Appointment confirmation required'))
            ->greeting('Hello,')
            ->line($requirement.' for '.$booking->appointmentType->name.'.')
            ->line('Booking reference: '.$booking->reference);
        if ($asset) {
            $message->line('Only the resource is being reserved. Your personal calendar stays free.');
            if ($this->confirmation->replacement_group) {
                $message->line('The first acceptance in this group reserves that resource and releases the others.');
            }
        }
        if ($booking->appointment->ticketing_enabled) {
            $message
                ->line('Doors open: '.$start.' ('.$booking->appointment->scheduling_timezone.')')
                ->line('Show starts: '.$booking->appointment->show_starts_at_utc->setTimezone($booking->appointment->scheduling_timezone)->format('D, M j Y · g:i A'))
                ->line('Resource booking ends: '.$booking->appointment->ends_at_utc->setTimezone($booking->appointment->scheduling_timezone)->format('D, M j Y · g:i A'));
        } else {
            $message->line('Scheduled: '.$start.' ('.$booking->appointment->scheduling_timezone.')');
        }

        return $message
            ->action('Accept or decline', $url)
            ->line('The response link is private and can be used without logging in.');
    }
}
