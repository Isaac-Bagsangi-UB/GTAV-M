<?php

namespace App\Notifications;

use App\Models\Event;

/** A guest speaker was added to an event's programme. */
class SpeakerAssigned extends SignalNotification
{
    public function __construct(public Event $event, public ?string $topic = null)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'announcement',
            'title' => 'You are speaking at '.$this->event->title,
            'body' => ($this->topic ? 'Topic: '.$this->topic.'. ' : '').$this->event->dateRange().' at '.$this->event->venue.'. You can upload your materials from your sessions.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => ['url' => route('speaker.sessions'), 'label' => 'Open my sessions'],
        ];
    }
}
