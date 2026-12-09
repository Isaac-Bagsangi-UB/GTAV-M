<?php

namespace App\Notifications;

use App\Models\Event;

/** For a confirmed guest speaker: the organisers changed the event's date or venue, or their own session's details. */
class SpeakerSessionChanged extends SignalNotification
{
    protected string $category = 'assignments';

    /**
     * @param  array<string, array{from: string, to: string}>  $changes  readable before and after values, keyed by label
     */
    public function __construct(public Event $event, public array $changes)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'announcement',
            'title' => 'Session updated: '.$this->event->title,
            'body' => collect($this->changes)->map(fn ($change, $label) => $label.': '.$change['from'].' → '.$change['to'])->implode('. ').'.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'changes' => $this->changes,
            'action' => ['url' => route('speaker.sessions.show', $this->event), 'label' => 'View my session'],
        ];
    }
}
