<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An administrator's decision on a pair of accounts the duplicate check flagged. user_id is always the lower id of
 * the pair, so each pair has one decision. Nothing is merged or deleted by a decision.
 */
class DuplicateReview extends Model
{
    /** The two accounts belong to the same person (the administrator verified it). */
    public const CONFIRMED = 'confirmed';

    /** The two accounts belong to different people; the pair is no longer flagged. */
    public const SEPARATE = 'separate';

    public const DECISIONS = [
        self::CONFIRMED => 'Confirmed duplicate',
        self::SEPARATE => 'Not a duplicate',
    ];

    protected $fillable = ['user_id', 'other_user_id', 'decision', 'note', 'reviewed_by'];

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * The two ids of a pair in storage order.
     *
     * @return array{0: int, 1: int}
     */
    public static function pairKey(int $first, int $second): array
    {
        return [min($first, $second), max($first, $second)];
    }
}
