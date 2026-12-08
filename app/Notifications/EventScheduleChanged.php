<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells ticket holders that the date, time or venue of their event has changed. */
class EventScheduleChanged extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, array{from: string, to: string}>  $changes  readable before and after values, keyed by field label
     */
    public function __construct(public Event $event, public array $changes) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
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

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event_id' => $this->event->id,
            'title' => $this->event->title,
            'changes' => $this->changes,
        ];
    }
}
