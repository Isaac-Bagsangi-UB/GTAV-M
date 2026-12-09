<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * One entry in the audit trail: who did what, to which record, with what outcome, from where and when.
 *
 * Every module writes through record(), so entries share one shape. Entries are append-only:
 * the application can add them but refuses to change or delete one. Only the scheduled retention task removes
 * entries older than config('audit.retention_days'). Secrets (passwords, tokens) are never stored.
 */
class AuditLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    public const SUCCESS = 'success';

    public const FAILED = 'failed';

    public const DENIED = 'denied';

    /** @var array<string, string> */
    public const STATUSES = [self::SUCCESS => 'Success', self::FAILED => 'Failed', self::DENIED => 'Denied'];

    /** @var array<string, string> */
    public const MODULES = [
        'auth' => 'Authentication and Authorization',
        'user' => 'User Management',
        'chapter' => 'Chapter Management',
        'event' => 'Event Management',
        'registration' => 'Registration',
        'document' => 'Document Management',
        'checkin' => 'Check-In and QR Validation',
        'report' => 'Reporting and Dashboard',
        'system' => 'System Administration',
    ];

    /**
     * Short module names for the table.
     *
     * @var array<string, string>
     */
    public const MODULE_SHORT = [
        'auth' => 'Authentication', 'user' => 'Users', 'chapter' => 'Chapters', 'event' => 'Events',
        'registration' => 'Registration', 'document' => 'Documents', 'checkin' => 'Check-in',
        'report' => 'Reports', 'system' => 'System',
    ];

    /**
     * The module each action prefix belongs to.
     *
     * @var array<string, string>
     */
    public const PREFIX_MODULES = [
        'auth' => 'auth', 'access' => 'auth', 'user' => 'user', 'invitation' => 'user', 'profile' => 'user', 'chapter' => 'chapter',
        'event' => 'event', 'registration' => 'registration', 'pass' => 'registration', 'material' => 'document',
        'certificate' => 'document', 'checkin' => 'checkin', 'payment' => 'registration', 'refund' => 'registration', 'proposal' => 'event', 'report' => 'report', 'audit' => 'system',
    ];

    /**
     * Readable names for the actions the application records.
     *
     * @var array<string, string>
     */
    public const ACTIONS = [
        'auth.login' => 'Signed in',
        'auth.logout' => 'Signed out',
        'auth.login_failed' => 'Failed sign-in',
        'auth.login_blocked' => 'Blocked sign-in',
        'auth.password_reset' => 'Reset password',
        'auth.invitation_accepted' => 'Accepted account invitation',
        'access.denied' => 'Access denied',
        'user.registered' => 'Created own account',
        'user.email_verified' => 'Confirmed email address',
        'profile.email_changed' => 'Changed sign-in email',
        'user.created' => 'Created account',
        'user.updated' => 'Changed access',
        'user.deactivated' => 'Deactivated account',
        'user.reactivated' => 'Reactivated account',
        'user.password_reset_sent' => 'Sent password reset link',
        'user.invitation_resent' => 'Resent account invitation',
        'user.suspended' => 'Suspended account',
        'user.duplicate_reviewed' => 'Reviewed possible duplicate',
        'invitation.created' => 'Sent account invitation',
        'invitation.resent' => 'Resent account invitation',
        'invitation.cancelled' => 'Cancelled account invitation',
        'invitation.expired' => 'Expired account invitation',
        'invitation.accepted' => 'Accepted account invitation',
        'invitation.delivery_failed' => 'Invitation email not sent',
        'profile.updated' => 'Updated profile',
        'profile.password_changed' => 'Changed password',
        'profile.photo_uploaded' => 'Uploaded profile photo',
        'profile.photo_removed' => 'Removed profile photo',
        'chapter.created' => 'Created chapter',
        'chapter.updated' => 'Updated chapter',
        'chapter.deleted' => 'Deleted chapter',
        'chapter.delete_refused' => 'Refused chapter deletion',
        'chapter.update_refused' => 'Refused chapter edit',
        'chapter.deactivated' => 'Deactivated chapter',
        'chapter.reactivated' => 'Reactivated chapter',
        'chapter.archived' => 'Archived chapter',
        'chapter.restored' => 'Restored chapter',
        'chapter.manager_assigned' => 'Assigned chapter manager',
        'event.created' => 'Created event',
        'event.updated' => 'Updated event',
        'event.deleted' => 'Deleted event',
        'event.delete_refused' => 'Refused event deletion',
        'event.published' => 'Published event',
        'event.unpublished' => 'Unpublished event',
        'event.registration_closed' => 'Closed registration',
        'event.registration_reopened' => 'Reopened registration',
        'event.cancelled' => 'Cancelled event',
        'event.archived' => 'Archived event',
        'event.phase_changed' => 'Lifecycle stage changed',
        'event.registrants_notified' => 'Notified registrants',
        'event.cover_uploaded' => 'Uploaded cover photo',
        'event.cover_removed' => 'Removed cover photo',
        'event.speaker_assigned' => 'Assigned speaker',
        'event.speaker_removed' => 'Removed speaker',
        'event.speaker_invited' => 'Invited speaker',
        'event.speaker_confirmed' => 'Speaker accepted invitation',
        'event.speaker_declined' => 'Speaker declined invitation',
        'event.speaker_call_opened' => 'Opened call for speakers',
        'event.speaker_call_closed' => 'Closed call for speakers',
        'proposal.submitted' => 'Sent speaker proposal',
        'proposal.withdrawn' => 'Withdrew speaker proposal',
        'proposal.accepted' => 'Accepted speaker proposal',
        'proposal.declined' => 'Declined speaker proposal',
        'event.staff_assigned' => 'Assigned gate staff',
        'event.staff_removed' => 'Removed gate staff',
        'registration.created' => 'Registered for event',
        'registration.cancelled' => 'Cancelled registration',
        'payment.verified' => 'Verified payment',
        'payment.rejected' => 'Rejected payment',
        'refund.requested' => 'Requested refund',
        'refund.processed' => 'Refunded payment',
        'refund.declined' => 'Declined refund',
        'pass.downloaded' => 'Downloaded entry pass',
        'certificate.downloaded' => 'Downloaded certificate',
        'material.uploaded' => 'Uploaded material',
        'material.downloaded' => 'Downloaded material',
        'material.removed' => 'Removed material',
        'material.replaced' => 'Replaced material file',
        'material.approved' => 'Approved speaker material',
        'material.rejected' => 'Requested material changes',
        'event.speaker_session_updated' => 'Updated speaker session',
        'checkin.admitted' => 'Admitted guest',
        'checkin.refused' => 'Refused entry',
        'report.generated' => 'Generated report',
        'audit.exported' => 'Exported audit log',
    ];

    /** Attribute names whose values are never written to the log, at any depth. */
    private const SECRET_KEYS = ['password', 'token', 'secret', 'remember', 'qr_token', '_token', 'api_key'];

    protected $fillable = [
        'user_id', 'user_role', 'action', 'module', 'status', 'description',
        'subject_type', 'subject_id', 'subject_label', 'old_values', 'new_values', 'ip_address', 'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** The application can add entries but never change or delete them. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Audit log entries cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Write one audit entry. Never throws: a logging problem must not break the person's action.
     *
     * @param  string  $action  dotted name, e.g. "auth.login", "event.updated", "report.generated"
     * @param  User|null  $user  who did it (defaults to whoever is signed in)
     * @param  string  $status  self::SUCCESS, self::FAILED or self::DENIED
     * @param  Model|null  $subject  the record the action affected
     * @param  array<string, mixed>  $old  values before a change
     * @param  array<string, mixed>  $new  values after a change
     * @param  bool  $automatic  done by the system (e.g. the scheduler), so no person is named even if one is signed in
     */
    public static function record(
        string $action,
        string $description,
        ?User $user = null,
        string $status = self::SUCCESS,
        ?Model $subject = null,
        array $old = [],
        array $new = [],
        bool $automatic = false,
    ): ?self {
        try {
            $user ??= $automatic ? null : auth()->user();
            $request = request();

            return static::create([
                'user_id' => $user?->id,
                'user_role' => $user?->role,
                'action' => Str::limit($action, 60, ''),
                'module' => self::PREFIX_MODULES[Str::before($action, '.')] ?? 'system',
                'status' => array_key_exists($status, self::STATUSES) ? $status : self::SUCCESS,
                'description' => Str::limit($description, 480),
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => $subject ? self::labelFor($subject) : null,
                'old_values' => $old === [] ? null : self::withoutSecrets($old),
                'new_values' => $new === [] ? null : self::withoutSecrets($new),
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent() ? Str::limit($request->userAgent(), 250, '') : null,
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The fields a save just changed, as [before, after], ready for record(). Timestamps are left out.
     *
     * @param  list<string>|null  $only  limit to these attributes
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function changesOf(Model $model, ?array $only = null): array
    {
        $changed = collect($model->getChanges())->except(['updated_at', 'created_at']);
        if ($only !== null) {
            $changed = $changed->only($only);
        }
        $previous = $model->getPrevious();

        return [
            $changed->mapWithKeys(fn ($value, string $key) => [$key => $previous[$key] ?? null])->all(),
            $changed->all(),
        ];
    }

    /**
     * Replaces the value of any password, token or secret with a marker, at any depth.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function withoutSecrets(array $values): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            $isSecret = Str::contains(Str::lower((string) $key), self::SECRET_KEYS);
            $clean[$key] = match (true) {
                $isSecret => '[hidden]',
                is_array($value) => self::withoutSecrets($value),
                $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
                is_object($value) => method_exists($value, '__toString') ? (string) $value : class_basename($value),
                default => $value,
            };
        }

        return $clean;
    }

    /** A short name for the affected record: its title, name or reference. */
    private static function labelFor(Model $subject): ?string
    {
        foreach (['title', 'name', 'reference_code', 'email'] as $attribute) {
            $value = $subject->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return Str::limit($value, 150);
            }
        }

        return null;
    }

    /** Entries older than the retention period, removed daily by "model:prune". */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(1, (int) config('audit.retention_days'))));
    }

    /** Refused sign-ins and every denied request. */
    public function scopeSecurity(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('status', self::DENIED)
            ->orWhere(fn (Builder $auth) => $auth->where('module', 'auth')->where('status', self::FAILED)));
    }

    /** First part of the action: "auth", "event", "report"… */
    public function group(): string
    {
        return Str::before($this->action, '.');
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action] ?? Str::headline(Str::after($this->action, '.'));
    }

    public function moduleLabel(bool $short = false): string
    {
        $module = $this->module ?? 'system';

        return ($short ? self::MODULE_SHORT : self::MODULES)[$module] ?? Str::headline($module);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? Str::headline((string) $this->status);
    }

    /** The role the person held when they acted. */
    public function roleLabel(): string
    {
        return $this->user_role ? (User::ROLES[$this->user_role] ?? Str::headline($this->user_role)) : 'Not signed in';
    }

    public function subjectSummary(): ?string
    {
        if (! $this->subject_type) {
            return null;
        }

        return Str::headline($this->subject_type).' #'.$this->subject_id.($this->subject_label ? ' · '.$this->subject_label : '');
    }

    /** "Chrome 131 on Windows", from the stored user agent. */
    public function browserSummary(): ?string
    {
        $agent = (string) $this->user_agent;
        if ($agent === '') {
            return null;
        }

        $browser = match (true) {
            (bool) preg_match('#Edg/([\d]+)#', $agent, $m) => 'Edge '.$m[1],
            (bool) preg_match('#OPR/([\d]+)#', $agent, $m) => 'Opera '.$m[1],
            (bool) preg_match('#Firefox/([\d]+)#', $agent, $m) => 'Firefox '.$m[1],
            (bool) preg_match('#Chrome/([\d]+)#', $agent, $m) => 'Chrome '.$m[1],
            (bool) preg_match('#Version/([\d]+).*Safari#', $agent, $m) => 'Safari '.$m[1],
            default => Str::limit(Str::before($agent, ' '), 40),
        };
        $platform = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $browser.($platform ? ' on '.$platform : '');
    }
}
