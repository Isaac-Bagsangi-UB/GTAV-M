<?php

namespace App\Events;

use App\Models\Event;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Seats left on a public event changed (someone registered, cancelled or a payment was refused).
 * Public channel, so it carries only what the public event page already shows: no names, no references.
 */
class EventSeatsChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public Event $event) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new Channel('events.'.$this->event->id)];
    }

    public function broadcastAs(): string
    {
        return 'seats.changed';
    }

    /** Hidden events (drafts, unpublished, archived) never broadcast on a public channel. */
    public function broadcastWhen(): bool
    {
        return $this->event->isPublic();
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->event->id,
            'seats_left' => $this->event->seatsLeft(),
            'capacity' => $this->event->capacity,
            'fill_percent' => $this->event->fillPercent(),
            'state' => $this->event->registrationState(),
            'state_label' => $this->event->stateLabel(),
        ];
    }
}
