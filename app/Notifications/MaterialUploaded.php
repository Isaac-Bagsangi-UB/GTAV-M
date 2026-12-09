<?php

namespace App\Notifications;

use App\Models\Material;

/** A workshop file was added to an event the recipient attends, speaks at or manages. */
class MaterialUploaded extends SignalNotification
{
    protected string $category = 'events';

    public function __construct(public Material $material)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        $event = $this->material->event;

        return [
            'kind' => 'announcement',
            'title' => 'New material: '.$this->material->title,
            'body' => 'Added to '.$event->title.'. Available to confirmed attendees, speakers and organisers.',
            'event' => $event->title,
            'event_id' => $event->id,
            'action' => ['url' => route('events.show', $event).'#materials', 'label' => 'Open materials'],
        ];
    }
}
