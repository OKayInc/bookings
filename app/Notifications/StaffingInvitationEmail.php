<?php

namespace App\Notifications;

use App\Domain\Staffing\StaffingService;
use App\Enums\AppointmentStatus;
use App\Models\StaffingInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StaffingInvitationEmail extends Notification implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(public readonly StaffingInvitation $invitation, public readonly string $token)
    {
        $this->afterCommit();
        $this->onQueue('notifications');
    }

    public function via(object $notifiable): array { return ['mail']; }

    /** Suppress queued offers that became obsolete before delivery. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $current = $this->invitation->fresh(['request.appointment', 'resource']);

        return $current !== null && $current->status === 'pending'
            && $current->expires_at_utc?->isFuture()
            && $current->request->closed_at_utc === null
            && $current->request->appointment->status === AppointmentStatus::Scheduled
            && $current->resource->person_id === $current->person_id
            && $current->request->group->is_active
            && $current->request->group->members()->whereKey($current->resource_id)->exists()
            && $current->resource->organizations()->whereKey($current->request->organization_id)->exists()
            && app(StaffingService::class)->tokenMatches($current, $this->token);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->invitation->request;
        $appointment = $request->appointment;
        $timezone = $appointment->scheduling_timezone;

        return (new MailMessage)
            ->subject('Availability invitation: '.$request->group_name)
            ->greeting('Hello,')
            ->line($request->organization->name.' is inviting you to help with '.$appointment->appointmentType->name.'.')
            ->line('Role: '.$request->group_name)
            ->line('Starts: '.$request->starts_at_utc->setTimezone($timezone)->format('D, M j Y · g:i A').' ('.$timezone.')')
            ->line('Ends: '.$request->ends_at_utc->setTimezone($timezone)->format('D, M j Y · g:i A').' ('.$timezone.')')
            ->line('Please reply by '.$this->invitation->expires_at_utc->setTimezone($timezone)->format('D, M j Y · g:i A').'.')
            ->line('Accept only if you can attend. Availability and the remaining places will be checked when you accept.')
            ->action('View invitation and reply', route('public.staffing-invitations.show', [$this->invitation, $this->token]))
            ->line('This private link is for you. You can reply without signing in.');
    }
}
