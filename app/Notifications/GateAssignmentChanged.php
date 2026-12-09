<?php

namespace App\Notifications;

use App\Models\Event;

/** Gate staff were assigned to, or removed from, an event's door. */
class GateAssignmentChanged extends SignalNotification
{
    protected string $category = 'assignments';

    public function __construct(public Event $event, public bool $assigned)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => $this->assigned ? 'announcement' : 'admin',
            'title' => $this->assigned ? 'New gate assignment: '.$this->event->title : 'Removed from '.$this->event->title,
            'body' => $this->assigned
                ? 'You can scan tickets for this event, '.$this->event->dateRange().' at '.$this->event->venue.'.'
                : 'You can no longer scan tickets for this event.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => ['url' => route('gate.scanner'), 'label' => 'Open the scanner'],
        ];
    }
}
