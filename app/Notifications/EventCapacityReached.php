<?php

namespace App\Notifications;

use App\Models\Event;

/** For the event's chapter managers and administrators: every seat is taken, so registration closed. */
class EventCapacityReached extends SignalNotification
{
    public function __construct(public Event $event)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'admin',
            'title' => 'Sold out: '.$this->event->title,
            'body' => 'All '.number_format($this->event->capacity).' seats are taken, so registration closed automatically. Raise the headcount to reopen it.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'resource' => 'Event',
            'action' => ['url' => route('manage.events.show', $this->event), 'label' => 'Manage event'],
        ];
    }
}
