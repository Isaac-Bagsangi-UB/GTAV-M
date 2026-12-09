<?php

namespace App\Models;

use Database\Factories\AccountInvitationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An administrator's invitation to join with a given role (and chapter). It is not an account: the account is
 * created only when the person opens the emailed link and chooses a password. Its status is kept apart from any
 * account's status.
 *
 * The link's token is never stored, only its SHA-256 hash; the link works once and expires after
 * auth.invitations.expire minutes. While an invitation is pending its address is also in pending_email, whose unique
 * index allows one open invitation per address even when two administrators send at the same moment.
 *
 * @property string $status one of STATUSES
 */
class AccountInvitation extends Model
{
    /** @use HasFactory<AccountInvitationFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const STATUSES = [
        self::PENDING => 'Pending',
        self::ACCEPTED => 'Accepted',
        self::CANCELLED => 'Cancelled',
        self::EXPIRED => 'Expired',
    ];

    protected $fillable = ['email', 'first_name', 'last_name', 'role', 'chapter_id'];

    protected $hidden = ['token_hash', 'pending_email'];

    protected function casts(): array
    {
        return [
            'chapter_id' => 'integer',
            'expires_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'closed_at' => 'datetime',
            'sent_count' => 'integer',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => User::normalizeEmail($value));
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** The account this invitation created, or the old-style pending account it will activate. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function roleLabel(): string
    {
        return User::ROLES[$this->role] ?? ucfirst($this->role);
    }

    /** The status as it stands now: a pending invitation whose link has run out counts as expired. */
    public function currentStatus(): string
    {
        if ($this->status === self::PENDING && $this->expires_at !== null && $this->expires_at->isPast()) {
            return self::EXPIRED;
        }

        return $this->status;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->currentStatus()];
    }

    public function isPending(): bool
    {
        return $this->currentStatus() === self::PENDING;
    }

    /** Pending, but the email could not be sent, so there is no working link yet. */
    public function awaitingDelivery(): bool
    {
        return $this->isPending() && $this->token_hash === null;
    }

    /** The link in the email can still be used. */
    public function isUsable(): bool
    {
        return $this->isPending() && $this->token_hash !== null;
    }

    /** Pending and expired invitations can be sent again; accepted and cancelled ones are closed for good. */
    public function canBeResent(): bool
    {
        return in_array($this->currentStatus(), [self::PENDING, self::EXPIRED], true);
    }

    /** Invitations whose status is one of STATUSES now, counting a lapsed pending invitation as expired. */
    public function scopeCurrentlyIn(Builder $query, string $status): Builder
    {
        return match ($status) {
            self::PENDING => $query->where('status', self::PENDING)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            self::EXPIRED => $query->where(fn ($q) => $q->where('status', self::EXPIRED)
                ->orWhere(fn ($q) => $q->where('status', self::PENDING)->where('expires_at', '<=', now()))),
            default => $query->where('status', $status),
        };
    }
}
