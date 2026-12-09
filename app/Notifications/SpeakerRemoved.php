<?php

namespace App\Notifications;

use App\Models\Event;

/** The organisers withdrew a speaking invitation or removed a confirmed speaker from an event. */
class SpeakerRemoved extends SignalNotification
{
    protected string $category = 'assignments';

    public function __construct(public Event $event, public bool $wasInvitation) {}

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'admin',
            'title' => ($this->wasInvitation ? 'Invitation withdrawn: ' : 'Removed from ').$this->event->title,
            'body' => $this->wasInvitation
                ? 'The organizers withdrew their invitation to speak at this event.'
                : 'You are no longer speaking at this event. Contact the organizers if you have questions.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => ['url' => route('speaker.events'), 'label' => 'See my events'],
        ];
    }
}
