<?php

namespace App\Models;

use Database\Factories\RegistrationFactory;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One person's place at one event.
 *
 * Free events confirm straight away. For a paid event the registration waits as "pending" (holding a seat) until
 * the chapter or an administrator checks the payment: verified payments confirm it and issue the ticket, rejected
 * ones cancel it and release the seat. Paid registrations that are later cancelled can ask for a refund.
 */
class Registration extends Model
{
    /** @use HasFactory<RegistrationFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    /** Statuses that hold a seat at the event. */
    public const HOLDS_SEAT = [self::PENDING, self::CONFIRMED];

    public const PAYMENT_NOT_REQUIRED = 'not_required';

    public const PAYMENT_PENDING = 'pending';

    public const PAYMENT_VERIFIED = 'verified';

    public const PAYMENT_FAILED = 'failed';

    public const PAYMENT_REFUNDED = 'refunded';

    /** Part of the payment was paid back; the rest was kept (a cancellation fee, for example). */
    public const PAYMENT_PARTIALLY_REFUNDED = 'partially_refunded';

    /** @var array<string, string> */
    public const PAYMENT_STATUSES = [
        self::PAYMENT_NOT_REQUIRED => 'No payment needed',
        self::PAYMENT_PENDING => 'Awaiting verification',
        self::PAYMENT_VERIFIED => 'Paid',
        self::PAYMENT_FAILED => 'Payment not accepted',
        self::PAYMENT_PARTIALLY_REFUNDED => 'Partly refunded',
        self::PAYMENT_REFUNDED => 'Refunded',
    ];

    /**
     * Payments whose money was received. Collected = amount_paid; net collected = amount_paid - refunded_amount.
     * Pending and rejected payments were never received, so they count for nothing.
     */
    public const COLLECTED = [self::PAYMENT_VERIFIED, self::PAYMENT_PARTIALLY_REFUNDED, self::PAYMENT_REFUNDED];

    /** @var array<string, string> */
    public const PAYMENT_METHODS = [
        'bank_transfer' => 'Bank transfer',
        'company_invoice' => 'Company purchase order',
    ];

    public const REFUND_REQUESTED = 'requested';

    public const REFUND_REFUNDED = 'refunded';

    public const REFUND_DECLINED = 'declined';

    /** @var array<string, string> */
    public const REFUND_STATUSES = [
        self::REFUND_REQUESTED => 'Refund requested',
        self::REFUND_REFUNDED => 'Refunded',
        self::REFUND_DECLINED => 'Refund declined',
    ];

    protected $fillable = [
        'user_id', 'event_id', 'reference_code', 'qr_token', 'status',
        'amount_paid', 'checked_in_at', 'cancelled_at',
        'payment_method', 'payment_reference', 'payment_status', 'paid_at',
    ];

    protected $hidden = ['qr_token'];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'paid_at' => 'datetime',
            'rejected_at' => 'datetime',
            'refund_requested_at' => 'datetime',
            'refunded_at' => 'datetime',
            'amount_paid' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'user_id' => 'integer',
            'event_id' => 'integer',
        ];
    }

    /**
     * Validation rules for how a paid registration was paid. Shared by the website and the API.
     *
     * @return array<string, list<mixed>>
     */
    public static function paymentRules(): array
    {
        return [
            'payment_method' => ['required', 'in:'.implode(',', array_keys(self::PAYMENT_METHODS))],
            'payment_reference' => ['required', 'string', 'min:4', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9 \/#._-]*$/'],
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function refundProcessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refund_processed_by');
    }

    /** Every gate scan of this ticket, including refused repeat scans. */
    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    /** The SQL for money kept per registration (paid less refunded), for sums in reports. */
    public static function netCollectedSql(): Expression
    {
        return DB::raw('registrations.amount_paid - registrations.refunded_amount');
    }

    /**
     * Registrations whose payment was received, optionally only at events that went ahead (not cancelled): what
     * revenue is counted from.
     *
     * @param  Builder<Registration>  $query
     */
    public function scopeCollected(Builder $query, bool $recognisedOnly = false): Builder
    {
        return $query->whereIn('registrations.payment_status', self::COLLECTED)
            ->when($recognisedOnly, fn (Builder $q) => $q->whereHas('event', fn (Builder $e) => $e->where('status', '!=', 'cancelled')));
    }

    /** Corrections to this registration's payment or attendance, newest first. */
    public function corrections(): HasMany
    {
        return $this->hasMany(RegistrationCorrection::class)->latest('id');
    }

    public function isCollected(): bool
    {
        return in_array($this->payment_status, self::COLLECTED, true);
    }

    /** Money received and kept: what was paid, less what was refunded. Zero when nothing was received. */
    public function netCollected(): float
    {
        return $this->isCollected() ? round((float) $this->amount_paid - (float) $this->refunded_amount, 2) : 0.0;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function paymentLabel(): string
    {
        return self::PAYMENT_STATUSES[$this->payment_status] ?? 'Unknown';
    }

    public function paymentMethodLabel(): ?string
    {
        return $this->payment_method ? (self::PAYMENT_METHODS[$this->payment_method] ?? $this->payment_method) : null;
    }

    /**
     * Where the registration stands, as one of the shared transaction states:
     * pending, successful, failed, cancelled or attention (a refund waiting on someone).
     */
    public function transactionState(): string
    {
        return match (true) {
            $this->refund_status === self::REFUND_REQUESTED => 'attention',
            $this->isPending() => 'pending',
            $this->payment_status === self::PAYMENT_FAILED && $this->rejected_at !== null => 'failed',
            $this->isConfirmed() => 'successful',
            default => 'cancelled',
        };
    }

    /** Attendees may cancel until the event starts, as long as they have not been admitted. */
    public function canCancel(): bool
    {
        return in_array($this->status, self::HOLDS_SEAT, true) && ! $this->checked_in_at && $this->event->starts_at->isFuture();
    }

    /** Certificates are issued only to people who were actually scanned in, once the event is over. */
    public function canDownloadCertificate(): bool
    {
        return $this->isConfirmed() && $this->checked_in_at && $this->event->ends_at->isPast();
    }

    /** Why a refund cannot be requested, or null when it can. */
    public function refundBlocker(): ?string
    {
        return match (true) {
            (float) $this->amount_paid <= 0 || $this->payment_status !== self::PAYMENT_VERIFIED => 'Only verified payments can be refunded.',
            $this->refund_status !== null => 'A refund was already '.($this->refund_status === self::REFUND_REQUESTED ? 'requested' : 'processed').' for this registration.',
            (bool) $this->checked_in_at => 'You attended this event, so it cannot be refunded.',
            $this->status !== self::CANCELLED && $this->event->status !== 'cancelled' => 'Cancel your registration first, or wait: if the event is cancelled you can ask for a refund.',
            default => null,
        };
    }

    public function canRequestRefund(): bool
    {
        return $this->refundBlocker() === null;
    }
}
