<?php

namespace App\Events;

use App\Models\Event;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * A ticket was scanned at an event's gate. Goes to the event's private gate channel, which only its assigned gate
 * staff, its chapter's managers and administrators may join, so every door sees the live figures. It carries the
 * outcome and the counts only, no attendee names or ticket references.
 */
class TicketScanned implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public string $id;

    /**
     * @param  array<string, mixed>  $result  the scan result the scanning device received
     */
    public function __construct(public Event $event, public array $result, public string $gate)
    {
        $this->id = (string) Str::uuid();
    }

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('events.'.$this->event->id.'.gate')];
    }

    public function broadcastAs(): string
    {
        return 'ticket.scanned';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->id,
            'result' => $this->result['result'] ?? null,
            'label' => $this->result['label'] ?? null,
            'headcount' => $this->result['headcount'] ?? null,
            'gate' => $this->gate,
            'at' => now()->toIso8601String(),
        ];
    }
}
