<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One speaker's place at one event (the event_speaker row): the invitation and its reply, and the session the
 * organisers set up for them: topic, time slot, room, instructions and the deadline for their materials.
 */
class SpeakerAssignment extends Pivot
{
    protected $table = 'event_speaker';

    public $incrementing = true;

    /** Every column of the row, so each relationship that uses this pivot loads the same details. */
    public const COLUMNS = [
        'topic', 'status', 'invited_by', 'responded_at', 'response_note',
        'session_starts_at', 'session_ends_at', 'room', 'instructions', 'materials_due_at', 'materials_reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'responded_at' => 'datetime',
            'session_starts_at' => 'datetime',
            'session_ends_at' => 'datetime',
            'materials_due_at' => 'datetime',
            'materials_reminded_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function speaker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isConfirmed(): bool
    {
        return $this->status === Event::SPEAKER_CONFIRMED;
    }

    /** The session's time slot, such as "Sat, Jan 2 · 10:00 AM – 11:00 AM"; the event's own times until one is set. */
    public function slotLabel(Event $event): string
    {
        if ($this->session_starts_at === null) {
            return $event->dateRange().' · time to be confirmed';
        }

        return $this->session_starts_at->format('D, M j · g:i A').($this->session_ends_at ? ' – '.$this->session_ends_at->format('g:i A') : '');
    }

    /** Where the session takes place: the room (when set) at the event's venue. */
    public function placeLabel(Event $event): string
    {
        return ($this->room ? $this->room.', ' : '').$event->venue.($event->city ? ', '.$event->city : '');
    }

    /** Whether the materials deadline has passed (no deadline means materials are taken until the event ends). */
    public function materialsDeadlinePassed(): bool
    {
        return $this->materials_due_at !== null && $this->materials_due_at->isPast();
    }
}
