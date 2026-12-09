<?php

namespace App\Models;

use Database\Factories\SpeakerProposalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A guest speaker's offer to speak at an event that has a call for speakers open, and the decision on it. */
class SpeakerProposal extends Model
{
    /** @use HasFactory<SpeakerProposalFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    /** @var array<string, string> */
    public const STATUSES = [
        self::PENDING => 'Under review',
        self::ACCEPTED => 'Accepted',
        self::DECLINED => 'Declined',
        self::WITHDRAWN => 'Withdrawn',
    ];

    protected $fillable = ['event_id', 'user_id', 'topic', 'summary', 'experience', 'link', 'status'];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
            'event_id' => 'integer',
            'user_id' => 'integer',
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

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }
}
