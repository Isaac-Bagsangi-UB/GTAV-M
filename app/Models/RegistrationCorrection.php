<?php

namespace App\Models;

use Database\Factories\RegistrationCorrectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One correction to a registration's payment or attendance: the values before and after, why, and who made it.
 * The history is append-only: a correction is never changed or deleted, so the original values always survive.
 */
class RegistrationCorrection extends Model
{
    /** @use HasFactory<RegistrationCorrectionFactory> */
    use HasFactory;

    public const PAYMENT = 'payment';

    public const ATTENDANCE = 'attendance';

    protected $fillable = ['registration_id', 'kind', 'old', 'new', 'reason', 'corrected_by'];

    protected function casts(): array
    {
        return [
            'old' => 'array',
            'new' => 'array',
            'registration_id' => 'integer',
            'corrected_by' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Corrections are permanent and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Corrections are permanent and cannot be deleted.'));
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    public function corrector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }

    /**
     * Each changed value as "Label: before → after", for the history lists.
     *
     * @return list<string>
     */
    public function changes(): array
    {
        $labels = ['amount_paid' => 'Amount', 'payment_reference' => 'Reference', 'payment_method' => 'Method', 'checked_in_at' => 'Checked in'];
        $show = fn (string $field, mixed $value): string => match (true) {
            $value === null || $value === '' => 'none',
            $field === 'amount_paid' => '$'.number_format((float) $value, 2),
            $field === 'payment_method' => Registration::PAYMENT_METHODS[$value] ?? (string) $value,
            $field === 'checked_in_at' => Carbon::parse($value)->format('M j, Y g:i A'),
            default => (string) $value,
        };

        return array_values(array_map(
            fn (string $field) => ($labels[$field] ?? $field).': '.$show($field, $this->old[$field] ?? null).' → '.$show($field, $this->new[$field] ?? null),
            array_keys($this->new),
        ));
    }
}
