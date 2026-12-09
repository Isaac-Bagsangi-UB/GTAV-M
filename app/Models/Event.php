<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    public const TYPES = [
        'expo' => 'Regional Expo',
        'summit' => 'Technical Summit',
        'workshop' => 'Training Workshop',
    ];

    /**
     * What people decide about an event, stored in status. Time-driven stages are in PHASES.
     *
     * @var array<string, string>
     */
    public const STATUSES = [
        'draft' => 'Draft',
        'published' => 'Published',
        'unpublished' => 'Unpublished',
        'cancelled' => 'Cancelled',
    ];

    /**
     * Whether attendees can see the event: the publication half of the lifecycle.
     *
     * @var array<string, string>
     */
    public const PUBLICATION = [
        'draft' => 'Draft',
        'published' => 'Published',
        'unpublished' => 'Unpublished',
    ];

    /**
     * The lifecycle stages, in order, with the label shown for each. See phase().
     *
     * @var array<string, string>
     */
    public const PHASES = [
        'draft' => 'Draft',
        'unpublished' => 'Unpublished',
        'opens_soon' => 'Published – Opens Soon',
        'registration_open' => 'Open for Registration',
        'registration_closed' => 'Registration Closed',
        'ongoing' => 'Ongoing',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'archived' => 'Archived',
    ];

    /** Stages in which nothing about the event itself can change any more. */
    public const SPEAKER_INVITED = 'invited';

    public const SPEAKER_CONFIRMED = 'confirmed';

    public const SPEAKER_DECLINED = 'declined';

    public const FINAL_PHASES = ['completed', 'cancelled', 'archived'];

    /** Stages in which the event is public and has not started yet. */
    public const PRE_EVENT_PHASES = ['opens_soon', 'registration_open', 'registration_closed'];

    public const STATE_LABELS = [
        'open' => 'Registration open',
        'not_open' => 'Opens soon',
        'closed' => 'Registration closed',
        'full' => 'Sold out',
        'ended' => 'Event ended',
        'unavailable' => 'Not available',
    ];

    protected $fillable = [
        'chapter_id', 'parent_id', 'created_by', 'title', 'type', 'description', 'venue', 'city',
        'starts_at', 'ends_at', 'registration_opens_at', 'registration_closes_at',
        'capacity', 'ticket_price', 'status',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'registration_opens_at' => 'datetime',
            'registration_closes_at' => 'datetime',
            'published_at' => 'datetime',
            'registration_closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'archived_at' => 'datetime',
            'speaker_proposals_open' => 'boolean',
            'speaker_proposals_close_at' => 'datetime',
            'capacity' => 'integer',
            'ticket_price' => 'decimal:2',
            'chapter_id' => 'integer',
            'parent_id' => 'integer',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('starts_at');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    public function confirmedRegistrations(): HasMany
    {
        return $this->hasMany(Registration::class)->where('registrations.status', Registration::CONFIRMED);
    }

    /** Registrations waiting for their payment to be verified. Each holds a seat meanwhile. */
    public function pendingRegistrations(): HasMany
    {
        return $this->hasMany(Registration::class)->where('registrations.status', Registration::PENDING);
    }

    /** People holding a ticket for this event, joined through the registrations pivot table. */
    public function attendees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'registrations')
            ->withPivot('reference_code', 'status', 'checked_in_at')
            ->withTimestamps();
    }

    /** Speakers who agreed to speak: the programme the public sees and the people who may share materials. */
    public function speakers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_speaker')
            ->using(SpeakerAssignment::class)
            ->withPivotValue('status', self::SPEAKER_CONFIRMED)
            ->withPivot(SpeakerAssignment::COLUMNS)
            ->withTimestamps();
    }

    /** Every speaker invitation for this event, whatever the reply: invited, confirmed or declined. */
    public function speakerInvitations(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_speaker')
            ->using(SpeakerAssignment::class)
            ->withPivot(SpeakerAssignment::COLUMNS)
            ->withTimestamps();
    }

    public function speakerProposals(): HasMany
    {
        return $this->hasMany(SpeakerProposal::class);
    }

    /** Whether guest speakers can send a proposal for this event right now. */
    public function acceptsSpeakerProposals(): bool
    {
        return $this->speakerProposalBlocker() === null;
    }

    /** Why the call for speakers is not taking proposals, or null while it is. */
    public function speakerProposalBlocker(): ?string
    {
        return match (true) {
            ! $this->speaker_proposals_open => 'This event is not taking speaker proposals.',
            $this->status !== 'published' || $this->isReadOnly() => 'This event is not taking speaker proposals.',
            $this->starts_at->isPast() => 'This event has already started.',
            $this->speaker_proposals_close_at !== null && $this->speaker_proposals_close_at->isPast() => 'The call for speakers closed on '.$this->speaker_proposals_close_at->format('M j, Y').'.',
            default => null,
        };
    }

    /**
     * Why a guest speaker cannot add, replace or remove their own materials for this event right now, or null when
     * they can: only confirmed speakers, only while the event is on, and not after their materials deadline.
     */
    public function speakerMaterialsBlocker(?SpeakerAssignment $assignment): ?string
    {
        return match (true) {
            $assignment === null || ! $assignment->isConfirmed() => 'Only the confirmed speakers of this event can submit materials.',
            $this->status === 'cancelled' => 'This event was cancelled, so materials can no longer be changed.',
            $this->isReadOnly() => $this->readOnlyReason(),
            $this->ends_at->isPast() => 'This event is over, so materials can no longer be changed.',
            $assignment->materialsDeadlinePassed() => 'The deadline for materials passed on '.$assignment->materials_due_at->format('M j, Y g:i A').'. Ask the organisers to upload changes for you.',
            default => null,
        };
    }

    /** Whether a speaker invitation for this event can still be accepted or declined. */
    public function speakerReplyBlocker(): ?string
    {
        return match (true) {
            $this->status === 'cancelled' => 'This event was cancelled.',
            $this->isReadOnly() => $this->readOnlyReason(),
            $this->ends_at->isPast() => 'This event is over.',
            default => null,
        };
    }

    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_staff')
            ->withPivot('assigned_by')
            ->withTimestamps();
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class)->latest();
    }

    /** Materials attendees may see: organiser uploads, and speaker submissions once an organiser approved them. */
    public function publishedMaterials(): HasMany
    {
        return $this->materials()->where('status', Material::APPROVED);
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    /** Events attendees can browse: published and not archived. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('events.status', 'published')->whereNull('events.archived_at');
    }

    /**
     * Events anyone may see without signing in: published ones, and ones cancelled after they were announced
     * (shown with the cancellation notice). Never drafts, unpublished or archived events. Matches isPublic().
     */
    public function scopeVisibleToPublic(Builder $query): Builder
    {
        return $query->whereNull('events.archived_at')->where(fn (Builder $q) => $q
            ->where('events.status', 'published')
            ->orWhere(fn (Builder $c) => $c->where('events.status', 'cancelled')->whereNotNull('events.published_at')));
    }

    /**
     * Events at the given lifecycle stage, worked out in SQL from the same rules as phase(), so lists and filters
     * are exact at any moment (the stored recorded_phase is only used to log transitions).
     */
    public function scopeInPhase(Builder $query, string $phase): Builder
    {
        if ($phase === 'archived') {
            return $query->whereNotNull('events.archived_at');
        }

        $query->whereNull('events.archived_at');
        $now = now();
        $full = fn (Builder $q) => $q->whereRaw('events.capacity <= (select count(*) from registrations where registrations.event_id = events.id and registrations.status in (?, ?))', Registration::HOLDS_SEAT);
        $published = fn () => $query->where('events.status', 'published');

        return match ($phase) {
            'cancelled', 'draft', 'unpublished' => $query->where('events.status', $phase),
            'completed' => $published()->where('events.ends_at', '<', $now),
            'ongoing' => $published()->where('events.starts_at', '<=', $now)->where('events.ends_at', '>=', $now),
            'opens_soon' => $published()->where('events.starts_at', '>', $now)->where('events.registration_opens_at', '>', $now),
            'registration_open' => $published()->where('events.starts_at', '>', $now)
                ->where('events.registration_opens_at', '<=', $now)
                ->where('events.registration_closes_at', '>=', $now)
                ->whereNull('events.registration_closed_at')
                ->whereNot($full),
            'registration_closed' => $published()->where('events.starts_at', '>', $now)
                ->where('events.registration_opens_at', '<=', $now)
                ->where(fn (Builder $q) => $q->where('events.registration_closes_at', '<', $now)
                    ->orWhereNotNull('events.registration_closed_at')
                    ->orWhere($full)),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** Whether anyone may see the event without signing in. Matches scopeVisibleToPublic(). */
    public function isPublic(): bool
    {
        return $this->archived_at === null
            && ($this->status === 'published' || ($this->status === 'cancelled' && $this->published_at !== null));
    }

    /**
     * The flagship event to showcase first: the biggest upcoming main event (most sessions inside it, then most seats)
     * that starts within 120 days and still takes registrations. Falls back to the next main event.
     * Comes with its chapter, confirmed_registrations_count and sessions_count (its published sub-events).
     */
    public static function spotlight(): ?self
    {
        $mainEvents = fn () => static::published()
            ->whereNull('parent_id')
            ->where('ends_at', '>=', now())
            ->with('chapter')
            ->withCount(['confirmedRegistrations', 'pendingRegistrations', 'children as sessions_count' => fn ($q) => $q->where('status', 'published')]);

        return $mainEvents()
            ->where('starts_at', '<=', now()->addDays(120))
            ->where('registration_closes_at', '>=', now())
            ->orderByDesc('sessions_count')
            ->orderByDesc('capacity')
            ->orderBy('starts_at')
            ->first()
            ?? $mainEvents()->orderBy('starts_at')->first();
    }

    /** Uses the eager-loaded count when present, otherwise asks the database. */
    public function confirmedCount(): int
    {
        if (array_key_exists('confirmed_registrations_count', $this->attributes)) {
            return (int) $this->attributes['confirmed_registrations_count'];
        }

        return $this->confirmedRegistrations()->count();
    }

    /** Registrations waiting for payment verification (uses a preloaded pending_registrations_count when present). */
    public function pendingCount(): int
    {
        if (array_key_exists('pending_registrations_count', $this->attributes)) {
            return (int) $this->attributes['pending_registrations_count'];
        }
        if (! $this->exists) {
            return 0;
        }

        return $this->pendingRegistrations()->count();
    }

    /** Seats still free: confirmed tickets and payments awaiting verification both hold a seat. */
    public function seatsLeft(): int
    {
        return max(0, $this->capacity - $this->confirmedCount() - $this->pendingCount());
    }

    public function fillPercent(): int
    {
        return $this->capacity > 0 ? (int) min(100, round($this->confirmedCount() / $this->capacity * 100)) : 0;
    }

    /**
     * Capacity & attendance logic in one place.
     * Returns: open, not_open, closed, full, ended or unavailable.
     * Registration ends at the cutoff, when the doors open, or earlier when a manager closes it.
     */
    public function registrationState(): string
    {
        if ($this->status !== 'published' || $this->archived_at) {
            return 'unavailable';
        }
        if ($this->ends_at->isPast()) {
            return 'ended';
        }
        if (now()->lt($this->registration_opens_at)) {
            return 'not_open';
        }
        if ($this->registration_closed_at || now()->gt($this->registration_closes_at) || ! $this->starts_at->isFuture()) {
            return 'closed';
        }
        if ($this->seatsLeft() <= 0) {
            return 'full';
        }

        return 'open';
    }

    public function stateLabel(): string
    {
        return self::STATE_LABELS[$this->registrationState()];
    }

    /** Why registration is closed, in a sentence for attendees. */
    public function closedReason(): string
    {
        return match (true) {
            $this->registration_closed_at !== null => 'Registration was closed by the organizers on '.$this->registration_closed_at->format('M j, Y g:i A').'.',
            ! $this->starts_at->isFuture() => 'Registration closed when the event started.',
            default => 'Registration closed on '.$this->registration_closes_at->format('M j, Y g:i A').'.',
        };
    }

    /**
     * Where the event is in its lifecycle, worked out from its status, dates and seats. Always current.
     * One of the keys of PHASES.
     */
    public function phase(): string
    {
        return match (true) {
            $this->archived_at !== null => 'archived',
            $this->status === 'cancelled' => 'cancelled',
            $this->status === 'draft' => 'draft',
            $this->status === 'unpublished' => 'unpublished',
            $this->ends_at->isPast() => 'completed',
            ! $this->starts_at->isFuture() => 'ongoing',
            now()->lt($this->registration_opens_at) => 'opens_soon',
            $this->registrationState() === 'open' => 'registration_open',
            default => 'registration_closed',
        };
    }

    /**
     * Whether the gate may admit people now: from a few hours before the start (doors open) until the event ends.
     * open, not_yet (doors not open), ended, cancelled, or closed (draft, unpublished or archived: never scanned).
     */
    public function admissionState(): string
    {
        return match (true) {
            $this->status === 'cancelled' => 'cancelled',
            $this->archived_at !== null || $this->status !== 'published' => 'closed',
            $this->ends_at->isPast() => 'ended',
            now()->lt($this->admissionOpensAt()) => 'not_yet',
            default => 'open',
        };
    }

    /** Doors open this long before the start, so early arrivals can be admitted. */
    public const ADMISSION_OPENS_HOURS_BEFORE = 3;

    public function admissionOpensAt(): CarbonInterface
    {
        return $this->starts_at->copy()->subHours(self::ADMISSION_OPENS_HOURS_BEFORE);
    }

    public function admissionLabel(): string
    {
        return match ($this->admissionState()) {
            'open' => $this->starts_at->isFuture() ? 'Doors open' : 'Admitting now',
            'not_yet' => 'Opens '.$this->admissionOpensAt()->format('M j, g:i A'),
            'ended' => 'Event ended',
            'cancelled' => 'Event cancelled',
            default => 'Not open for admission',
        };
    }

    public function phaseLabel(): string
    {
        return self::PHASES[$this->phase()];
    }

    /** Draft, Published or Unpublished. A cancelled or archived event counts as published if it ever was. */
    public function publicationStatus(): string
    {
        return match ($this->status) {
            'draft' => 'draft',
            'unpublished' => 'unpublished',
            default => $this->published_at || $this->status === 'published' ? 'published' : 'draft',
        };
    }

    public function publicationLabel(): string
    {
        return self::PUBLICATION[$this->publicationStatus()];
    }

    /** Archived events are kept for reporting only: nothing about them, their speakers or files can change. */
    /** Archived events, and every event of an archived chapter, are kept as they are for the record. */
    public function isReadOnly(): bool
    {
        return $this->archived_at !== null || $this->chapter?->isArchived();
    }

    public function readOnlyReason(): string
    {
        return $this->archived_at !== null
            ? 'This event is archived and read-only.'
            : 'This event belongs to an archived chapter and is read-only.';
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }

    public function priceLabel(): string
    {
        return (float) $this->ticket_price > 0 ? '$'.number_format((float) $this->ticket_price, 2) : 'Free';
    }

    /** Address of the uploaded venue photo, or null when the event uses the drawn cover. */
    public function coverUrl(): ?string
    {
        return $this->cover_path
            ? route('events.cover', ['event' => $this, 'v' => $this->updated_at?->timestamp])
            : null;
    }

    /** Short place name for the cover: the city, or the venue when no city is set. */
    public function placeName(): string
    {
        return $this->city ?: $this->venue;
    }

    public function dateRange(): string
    {
        if ($this->starts_at->isSameDay($this->ends_at)) {
            return $this->starts_at->format('D, M j, Y').' · '.$this->starts_at->format('g:i A').' – '.$this->ends_at->format('g:i A');
        }

        return $this->starts_at->format('M j').' – '.$this->ends_at->format('M j, Y');
    }
}
