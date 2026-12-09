<?php

namespace App\Notifications;

use App\Models\Event;

/** An event's registrations passed half, or 90%, of its seats (its chapter's managers and administrators). */
class RegistrationMilestone extends SignalNotification
{
    /** @var list<int> */
    public const PERCENTS = [50, 90];

    protected string $category = 'milestones';

    public function __construct(public Event $event, public int $percent, public int $confirmed) {}

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'admin',
            'title' => $this->percent.'% registered: '.$this->event->title,
            'body' => $this->confirmed.' of '.$this->event->capacity.' seats are taken, '.max(0, $this->event->capacity - $this->confirmed).' left.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => ['url' => route('manage.events.show', $this->event), 'label' => 'Open the event'],
        ];
    }

    /** Each milestone is announced once per capacity: cancellations and new sign-ups around the line do not repeat it. */
    public function dedupeKey(): ?string
    {
        return 'event:'.$this->event->id.':milestone:'.$this->percent.':'.$this->event->capacity;
    }
}
