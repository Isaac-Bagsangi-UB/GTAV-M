<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use LogicException;

/**
 * Attendees and speakers confirm their sign-in address from an emailed link before using their area (the "verified"
 * middleware); invited accounts are confirmed when they accept their invitation.
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MANAGER = 'chapter_manager';

    public const ROLE_ATTENDEE = 'attendee';

    public const ROLE_SPEAKER = 'speaker';

    public const ROLE_GATE = 'gate_staff';

    public const ROLES = [
        self::ROLE_ADMIN => 'Global Event Administrator',
        self::ROLE_MANAGER => 'Regional Chapter Manager',
        self::ROLE_ATTENDEE => 'Corporate Attendee',
        self::ROLE_SPEAKER => 'Guest Speaker',
        self::ROLE_GATE => 'Venue Gate Staff',
    ];

    /** Roles that must belong to a chapter. */
    public const CHAPTER_ROLES = [self::ROLE_MANAGER, self::ROLE_GATE];

    /** Created by the old invitation flow and never set up: the person has not chosen a password yet. */
    public const STATUS_PENDING = 'pending_verification';

    public const STATUS_ACTIVE = 'active';

    /** Temporarily blocked by an administrator, with a reason; reactivating restores everything. */
    public const STATUS_SUSPENDED = 'suspended';

    /** Closed by an administrator: cannot sign in. Kept, never deleted, so its history stays intact. */
    public const STATUS_DEACTIVATED = 'deactivated';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending verification',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_SUSPENDED => 'Suspended',
        self::STATUS_DEACTIVATED => 'Deactivated',
    ];

    protected $fillable = [
        'first_name', 'last_name', 'email', 'password', 'role', 'company', 'job_title', 'phone', 'chapter_id',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'chapter_id' => 'integer',
            'deactivated_at' => 'datetime',
            'suspended_at' => 'datetime',
            'invited_at' => 'datetime',
            'notification_preferences' => 'array',
        ];
    }

    /**
     * Accounts are deactivated, never deleted: several tables still cascade from users (registrations, check-ins,
     * speaker assignments, materials), so a deletion would silently take tickets, payments and attendance with it.
     */
    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Accounts cannot be deleted. Deactivate the account instead, which keeps its history.'));
    }

    /**
     * One spelling per address: trimmed and in lower case. With the unique index on the column, two accounts can
     * never share an address that differs only in letter case or surrounding spaces.
     */
    public static function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : self::normalizeEmail($value));
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * Event participation matrix: every event this user holds a ticket for,
     * joined through the registrations pivot table.
     */
    public function registeredEvents(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'registrations')
            ->withPivot('reference_code', 'status', 'checked_in_at')
            ->withTimestamps();
    }

    /** Events this user agreed to speak at. */
    public function sessions(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_speaker')
            ->using(SpeakerAssignment::class)
            ->withPivotValue('status', Event::SPEAKER_CONFIRMED)
            ->withPivot(SpeakerAssignment::COLUMNS)
            ->withTimestamps();
    }

    /** Every invitation this user received to speak, whatever the reply. */
    public function speakerInvitations(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_speaker')
            ->using(SpeakerAssignment::class)
            ->withPivot(SpeakerAssignment::COLUMNS)
            ->withTimestamps();
    }

    public function speakerProposals(): HasMany
    {
        return $this->hasMany(SpeakerProposal::class);
    }

    /** Workshop files this user uploaded (a speaker's submissions, an organiser's handouts). */
    public function materialsUploaded(): HasMany
    {
        return $this->hasMany(Material::class, 'uploaded_by');
    }

    /** Events this gate staff member is assigned to check people in at. */
    public function gateAssignments(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_staff')->withPivot('assigned_by')->withTimestamps();
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(self::class, 'invited_by');
    }

    /** Every invitation sent to this account's address, newest first. */
    public function accountInvitations(): HasMany
    {
        return $this->hasMany(AccountInvitation::class, 'email', 'email')->latest('id');
    }

    /** Created by the old invitation flow and still waiting for the person to set their own password. */
    public function hasPendingInvitation(): bool
    {
        return $this->invited_at !== null && $this->email_verified_at === null;
    }

    /** One of STATUSES. Deactivation outranks suspension, which outranks an unfinished set-up. */
    public function accountStatus(): string
    {
        return match (true) {
            $this->deactivated_at !== null => self::STATUS_DEACTIVATED,
            $this->suspended_at !== null => self::STATUS_SUSPENDED,
            $this->hasPendingInvitation() => self::STATUS_PENDING,
            default => self::STATUS_ACTIVE,
        };
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->accountStatus()];
    }

    /** Only an active account can sign in and use the application. */
    public function isActive(): bool
    {
        return $this->accountStatus() === self::STATUS_ACTIVE;
    }

    public function isSuspended(): bool
    {
        return $this->accountStatus() === self::STATUS_SUSPENDED;
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    /** What the person is told when they cannot sign in. */
    public function blockedMessage(): string
    {
        return match ($this->accountStatus()) {
            self::STATUS_SUSPENDED => 'This account is suspended'.($this->status_reason ? ': '.$this->status_reason : '.').' Contact an administrator to have it restored.',
            self::STATUS_PENDING => 'This account has not been set up yet. Use the invitation email, or ask an administrator to send a new one.',
            default => 'This account has been deactivated. Contact an administrator if you think this is a mistake.',
        };
    }

    /**
     * The sign-in address with most of the mailbox name hidden ("je•••••@gmail.com"), for pages that only need to
     * remind the person which address it is. The domain stays visible, so a typo such as "gmial.com" can be spotted.
     */
    public function maskedEmail(): string
    {
        [$mailbox, $domain] = array_pad(explode('@', (string) $this->email, 2), 2, '');
        $shown = mb_substr($mailbox, 0, mb_strlen($mailbox) > 3 ? 2 : 1);

        return $shown.str_repeat('•', max(3, mb_strlen($mailbox) - mb_strlen($shown))).'@'.$domain;
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role] ?? ucfirst($this->role);
    }

    /** Address of the profile picture, or null when the person shows their initials instead. */
    public function photoUrl(): ?string
    {
        return $this->photo_path
            ? route('profile.photo', ['v' => $this->updated_at?->timestamp])
            : null;
    }

    public function getNameAttribute(): string
    {
        return trim(($this->first_name ?? '').' '.($this->last_name ?? ''));
    }

    public function scopeActive(Builder $query): Builder
    {
        return self::constrainToActive($query);
    }

    /**
     * Limits a query on users to active accounts; also usable in validation rules, which get a plain query builder.
     *
     * @template TQuery of Builder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function constrainToActive(Builder|QueryBuilder $query): Builder|QueryBuilder
    {
        return $query->whereNull('deactivated_at')->whereNull('suspended_at')
            ->where(fn ($q) => $q->whereNull('invited_at')->orWhereNotNull('email_verified_at'));
    }

    /** Accounts in one of STATUSES. */
    public function scopeWithStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            self::STATUS_DEACTIVATED => $query->whereNotNull('deactivated_at'),
            self::STATUS_SUSPENDED => $query->whereNull('deactivated_at')->whereNotNull('suspended_at'),
            self::STATUS_PENDING => $query->whereNull('deactivated_at')->whereNull('suspended_at')->whereNotNull('invited_at')->whereNull('email_verified_at'),
            default => self::constrainToActive($query),
        };
    }

    public function scopeMatchingName(Builder $query, string $term): Builder
    {
        $parts = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $nameQuery) use ($parts): void {
            foreach ($parts as $part) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $part).'%';

                $nameQuery->where(fn (Builder $partQuery) => $partQuery
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like));
            }
        });
    }

    /** Name of the route each role lands on after logging in. */
    public function homeRoute(): string
    {
        return match ($this->role) {
            self::ROLE_ADMIN, self::ROLE_MANAGER => 'manage.dashboard',
            self::ROLE_SPEAKER => 'speaker.dashboard',
            self::ROLE_GATE => 'gate.scanner',
            default => 'attendee.dashboard',
        };
    }
}
