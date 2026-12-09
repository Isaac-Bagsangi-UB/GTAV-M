<?php

namespace App\Notifications;

use App\Models\Material;

/** For the guest speaker: an organiser approved their file, or asked for changes. */
class MaterialReviewed extends SignalNotification
{
    protected string $category = 'assignments';

    public function __construct(public Material $material)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        $event = $this->material->event;
        $approved = $this->material->isApproved();

        return [
            'kind' => $approved ? 'success' : 'failure',
            'title' => $approved ? 'Material approved: '.$this->material->title : 'Changes requested: '.$this->material->title,
            'body' => $approved
                ? 'Registered attendees of '.$event->title.' can now download it.'
                : 'Note from the organisers: '.$this->material->review_note.' Upload a new version from your materials.',
            'event' => $event->title,
            'event_id' => $event->id,
            'action' => ['url' => route('speaker.materials'), 'label' => 'Open my materials'],
        ];
    }
}
