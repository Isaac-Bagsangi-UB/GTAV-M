<?php

namespace App\Notifications;

use App\Models\Material;

/**
 * A guest speaker submitted a file. The speaker gets a receipt (sent only after the file is stored); the event's
 * organisers get a file to review before attendees can see it.
 */
class MaterialSubmitted extends SignalNotification
{
    public function __construct(public Material $material, public bool $forOrganisers)
    {
        $this->afterCommit();
        $this->category = $forOrganisers ? 'review' : 'assignments';
    }

    public function signal(object $notifiable): array
    {
        $event = $this->material->event;

        if ($this->forOrganisers) {
            return [
                'kind' => 'admin',
                'title' => 'Speaker material to review',
                'body' => $this->material->uploader->name.' submitted "'.$this->material->title.'" ('.$this->material->typeLabel().', '.$this->material->sizeLabel().').',
                'event' => $event->title,
                'event_id' => $event->id,
                'resource' => 'Material',
                'action' => ['url' => route('manage.events.show', $event).'#materials', 'label' => 'Review material'],
            ];
        }

        return [
            'kind' => 'success',
            'title' => 'Material received: '.$this->material->title,
            'body' => 'Your file for '.$event->title.' was uploaded. The organisers review it before attendees can see it.',
            'event' => $event->title,
            'event_id' => $event->id,
            'action' => ['url' => route('speaker.materials'), 'label' => 'Open my materials'],
        ];
    }
}
