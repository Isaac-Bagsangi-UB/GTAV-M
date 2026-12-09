<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Notifications\Messages\MailMessage;

/** Tells ticket holders, speakers and gate staff that an event will not take place, and why. Urgent. */
class EventCancelled extends SignalNotification
{
    protected string $category = 'events';

    public function __construct(public Event $event)
    {
        $this->afterCommit();
        $this->mail = true;
    }

    public function signal(object $notifiable): array
    {
        $isAttendee = $this->event->registrations()->where('user_id', $notifiable->getKey())->exists();

        return [
            'kind' => 'critical',
            'urgent' => true,
            'title' => 'Event cancelled: '.$this->event->title,
            'body' => 'Planned for '.$this->event->dateRange().'. Reason: '.$this->event->cancellation_reason
                .($isAttendee ? ' Your ticket is no longer valid for entry. If you paid, you can request a refund.' : ''),
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'reason' => $this->event->cancellation_reason,
            'action' => $isAttendee
                ? ['url' => route('registrations.index', ['show' => 'cancelled']), 'label' => 'See my registration']
                : ['url' => route('events.show', $this->event), 'label' => 'View the event'],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Cancelled: '.$this->event->title)
            ->greeting('Hello '.$notifiable->first_name.',')
            ->line('"'.$this->event->title.'", planned for '.$this->event->dateRange().', has been cancelled.')
            ->line('Reason: '.$this->event->cancellation_reason)
            ->line('Your registration and its history are kept. If you paid for a ticket, you can request a refund from your registrations.')
            ->action('See your registrations', route('registrations.index'));
    }

    public function dedupeKey(): ?string
    {
        return 'event:'.$this->event->id.':cancelled';
    }
}
