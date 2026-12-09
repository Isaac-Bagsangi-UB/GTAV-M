<?php

namespace App\Notifications;

use App\Models\Event;

/** A chapter manager invited a guest speaker to an event; the speaker accepts or declines from their sessions. */
class SpeakerInvited extends SignalNotification
{
    protected string $category = 'assignments';

    public function __construct(public Event $event, public ?string $topic = null)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'announcement',
            'title' => 'You are invited to speak at '.$this->event->title,
            'body' => ($this->topic ? 'Topic: '.$this->topic.'. ' : '').$this->event->dateRange().' at '.$this->event->venue.'. Accept or decline the invitation from your sessions.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => ['url' => route('speaker.sessions.show', $this->event), 'label' => 'Reply to invitation'],
        ];
    }
}
