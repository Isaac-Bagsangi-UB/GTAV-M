<?php

namespace App\Models;

use Database\Factories\MaterialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A workshop file on the private disk. Files an organiser uploads are published at once; files a guest speaker
 * submits wait for an organiser's review, and attendees only ever see approved ones.
 */
class Material extends Model
{
    /** @use HasFactory<MaterialFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** @var array<string, string> */
    public const STATUSES = [
        self::PENDING => 'Awaiting review',
        self::APPROVED => 'Approved',
        self::REJECTED => 'Changes requested',
    ];

    /** File types accepted for upload, and the largest size in kilobytes. */
    public const MIMES = 'pdf,ppt,pptx,doc,docx,xls,xlsx,zip,txt,png,jpg,jpeg';

    public const MAX_KILOBYTES = 20480;

    protected $fillable = ['event_id', 'uploaded_by', 'title', 'path', 'original_name', 'size', 'status'];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'event_id' => 'integer',
            'uploaded_by' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    /** Upper-case file extension, such as PDF or PPTX, for lists. */
    public function typeLabel(): string
    {
        return strtoupper(pathinfo($this->original_name, PATHINFO_EXTENSION)) ?: 'FILE';
    }

    public function sizeLabel(): string
    {
        return $this->size >= 1048576
            ? number_format($this->size / 1048576, 1).' MB'
            : max(1, (int) round($this->size / 1024)).' KB';
    }
}
