<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells ticket holders, speakers and gate staff that an event will not take place, and why. */
class EventCancelled extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Event $event) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Cancelled: '.$this->event->title)
            ->greeting('Hello '.$notifiable->first_name.',')
            ->line('"'.$this->event->title.'", planned for '.$this->event->dateRange().', has been cancelled.')
            ->line('Reason: '.$this->event->cancellation_reason)
            ->line('Your registration and its history are kept. The organizers will contact you about any refund.')
            ->action('See your registrations', route('registrations.index'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event_id' => $this->event->id,
            'title' => $this->event->title,
            'reason' => $this->event->cancellation_reason,
        ];
    }
}
