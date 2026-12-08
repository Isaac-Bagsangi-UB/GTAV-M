<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Notifications\Messages\MailMessage;

/** Tells ticket holders that the date, time or venue of their event has changed. */
class EventScheduleChanged extends SignalNotification
{
    /**
     * @param  array<string, array{from: string, to: string}>  $changes  readable before and after values, keyed by field label
     */
    public function __construct(public Event $event, public array $changes)
    {
        $this->afterCommit();
        $this->mail = true;
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'announcement',
            'title' => 'Event updated: '.$this->event->title,
            'body' => collect($this->changes)->map(fn ($change, $label) => $label.': '.$change['from'].' → '.$change['to'])->implode('. ')
                .'. Your ticket stays valid.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'changes' => $this->changes,
            'action' => ['url' => route('events.show', $this->event), 'label' => 'View the event'],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Updated: '.$this->event->title)
            ->greeting('Hello '.$notifiable->first_name.',')
            ->line('The organizers changed the details of "'.$this->event->title.'", which you are registered for:');

        foreach ($this->changes as $label => $change) {
            $mail->line($label.': '.$change['from'].' → '.$change['to']);
        }

        return $mail
            ->line('Your ticket stays valid. If you can no longer attend, you can cancel your registration.')
            ->action('View the event', route('events.show', $this->event));
    }
}
