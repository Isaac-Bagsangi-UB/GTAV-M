<?php

namespace App\Models;

use Database\Factories\ChapterFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * A regional chapter. Its status decides what it may still do:
 * active chapters run normally; inactive ones keep their events but take on no new work (no new events,
 * publishing, staff or speaker assignments, or accounts); archived ones are read-only history.
 * Nothing attached to a chapter is removed or reassigned when its status changes.
 */
class Chapter extends Model
{
    /** @use HasFactory<ChapterFactory> */
    use HasFactory;

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const ARCHIVED = 'archived';

    /** @var array<string, string> */
    public const STATUSES = [self::ACTIVE => 'Active', self::INACTIVE => 'Inactive', self::ARCHIVED => 'Archived'];

    /** Letters and digits, starting with a letter, 2 to 8 characters (e.g. APAC, NA1). */
    public const CODE_PATTERN = '/^[A-Za-z][A-Za-z0-9]{1,7}$/';

    protected $fillable = ['name', 'code', 'region'];

    protected $attributes = ['status' => self::ACTIVE];

    protected function casts(): array
    {
        return ['status_changed_at' => 'datetime'];
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** The chapter's managers: accounts holding the Chapter Manager role in this chapter. */
    public function managers(): HasMany
    {
        return $this->users()->where('role', User::ROLE_MANAGER);
    }

    /** Every registration for every event (and sub-event) in this chapter. */
    public function registrations(): HasManyThrough
    {
        return $this->hasManyThrough(Registration::class, Event::class);
    }

    /** Who last changed the status. */
    public function statusChanger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }

    /** @param  Builder<Chapter>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function isArchived(): bool
    {
        return $this->status === self::ARCHIVED;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    /** Why the chapter cannot take on new work (events, publishing, assignments), or null when it can. */
    public function newWorkBlocker(): ?string
    {
        return match ($this->status) {
            self::ACTIVE => null,
            self::ARCHIVED => "{$this->name} is archived. It is kept read-only for the record.",
            default => "{$this->name} is inactive, so it cannot take on new events or assignments. An administrator can reactivate it.",
        };
    }
}
