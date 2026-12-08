<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\ChapterStatusChanged;
use App\Support\Recipients;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Chapter lifecycle and dependency checks.
 *
 * Every number comes from the database at the moment of asking: the dependency summary shown before an action
 * is the same one the action re-checks, inside a transaction with the chapter row locked, before it runs.
 * Nothing attached to a chapter is ever deleted or reassigned here; the database also refuses to delete a
 * chapter that events or accounts still point at (ON DELETE RESTRICT).
 */
class ChapterGovernance
{
    /** @var array<string, string> */
    public const ACTIONS = [
        'deactivate' => 'Deactivate chapter',
        'reactivate' => 'Reactivate chapter',
        'archive' => 'Archive chapter',
        'restore' => 'Restore chapter',
        'delete' => 'Delete permanently',
    ];

    /** Actions that need a written reason, kept with the chapter and in the audit log. */
    public const NEEDS_REASON = ['deactivate', 'archive'];

    /**
     * Everything connected to the chapter, counted from the database.
     *
     * @return array<string, int|float>
     */
    public function dependencies(Chapter $chapter): array
    {
        $events = fn (): Builder => Event::query()->where('events.chapter_id', $chapter->id);
        $eventIds = fn () => Event::query()->select('id')->where('chapter_id', $chapter->id);
        $registrations = fn (): Builder => Registration::query()->whereIn('event_id', $eventIds());
        $published = fn (): Builder => $events()->whereNull('archived_at')->where('status', 'published');

        return [
            'events' => $events()->count(),
            'ongoing_events' => $events()->inPhase('ongoing')->count(),
            'upcoming_events' => $published()->where('starts_at', '>', now())->count(),
            'open_registration' => $events()->inPhase('registration_open')->count(),
            'unpublished_events' => $events()->whereNull('archived_at')->whereIn('status', ['draft', 'unpublished'])->count(),
            'registrations' => $registrations()->count(),
            'tickets' => $registrations()->where('status', Registration::CONFIRMED)->count(),
            'check_ins' => CheckIn::query()->whereIn('event_id', $eventIds())->count(),
            'attended' => $registrations()->whereNotNull('checked_in_at')->count(),
            // Certificates are issued from the attendance record: confirmed, scanned in, and the event has ended.
            'certificates' => $registrations()->where('status', Registration::CONFIRMED)->whereNotNull('checked_in_at')
                ->whereHas('event', fn (Builder $q) => $q->where('ends_at', '<', now()))->count(),
            'materials' => Material::query()->whereIn('event_id', $eventIds())->count(),
            'users' => $chapter->users()->count(),
            'active_users' => $chapter->users()->whereNull('deactivated_at')->count(),
            'managers' => $chapter->managers()->count(),
            'financial_records' => $registrations()->where('amount_paid', '>', 0)->count(),
            'revenue' => (float) $registrations()->where('status', Registration::CONFIRMED)->sum('amount_paid'),
            'audit_history' => $this->operationalAuditHistory($chapter),
        ];
    }

    /**
     * Audit entries about the chapter's operations: anything recorded against its events (including events that
     * were since deleted, found through the chapter they were created in or moved out of). The chapter's own
     * administration entries (created, renamed, status changes) are not counted: they describe the chapter itself.
     */
    public function operationalAuditHistory(Chapter $chapter): int
    {
        $id = $chapter->id;

        return AuditLog::query()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $e) => $e->where('subject_type', 'Event')->whereIn('subject_id', Event::query()->select('id')->where('chapter_id', $id)))
                ->orWhereIn('new_values->chapter_id', [$id, (string) $id])
                ->orWhereIn('old_values->chapter_id', [$id, (string) $id]))
            ->count();
    }

    /**
     * The summary shown before a sensitive action, in the order people read it.
     *
     * @param  array<string, int|float>  $counts
     * @return list<array{label: string, value: string}>
     */
    public function summary(array $counts): array
    {
        $rows = [
            ['Events', $counts['events']],
            ['Ongoing events', $counts['ongoing_events']],
            ['Upcoming published events', $counts['upcoming_events']],
            ['Open for registration', $counts['open_registration']],
            ['Drafts and unpublished events', $counts['unpublished_events']],
            ['Registrations', $counts['registrations']],
            ['Valid tickets', $counts['tickets']],
            ['Attendance records (gate scans)', $counts['check_ins']],
            ['Attendees checked in', $counts['attended']],
            ['Certificates issued', $counts['certificates']],
            ['Uploaded documents', $counts['materials']],
            ['Assigned users', $counts['users']],
            ['Chapter managers', $counts['managers']],
            ['Financial records (paid registrations)', $counts['financial_records']],
            ['Operational audit entries', $counts['audit_history']],
        ];

        return array_map(fn (array $row) => ['label' => $row[0], 'value' => number_format($row[1])], $rows);
    }

    /**
     * Each action with whether it applies now, whether it is allowed, why not, and what to keep in mind.
     *
     * @param  array<string, int|float>  $counts
     * @return array<string, array{label: string, visible: bool, allowed: bool, blockers: list<string>, warnings: list<string>}>
     */
    public function actions(Chapter $chapter, array $counts): array
    {
        $visible = [
            'deactivate' => $chapter->status === Chapter::ACTIVE,
            'reactivate' => $chapter->status === Chapter::INACTIVE,
            'archive' => $chapter->status !== Chapter::ARCHIVED,
            'restore' => $chapter->status === Chapter::ARCHIVED,
            'delete' => true,
        ];
        $result = [];

        foreach (self::ACTIONS as $action => $label) {
            $blockers = $this->blockers($action, $chapter, $counts);
            $result[$action] = [
                'label' => $label,
                'visible' => $visible[$action],
                'allowed' => $blockers === [],
                'blockers' => $blockers,
                'warnings' => $this->warnings($action, $counts),
            ];
        }

        return $result;
    }

    /**
     * Everything that stops the action. Empty when it may go ahead.
     *
     * @param  array<string, int|float>  $counts
     * @return list<string>
     */
    public function blockers(string $action, Chapter $chapter, array $counts): array
    {
        $n = fn (int|float $count, string $noun) => number_format($count).' '.str($noun)->plural((int) $count);

        return match ($action) {
            'deactivate' => array_values(array_filter([
                $chapter->status !== Chapter::ACTIVE ? 'Only an active chapter can be deactivated.' : null,
                $counts['ongoing_events'] > 0 ? $n($counts['ongoing_events'], 'event').' happening right now. Deactivate once '.($counts['ongoing_events'] === 1 ? 'it has' : 'they have').' ended, so the gate and the organisers keep working.' : null,
            ])),
            'reactivate' => $chapter->status === Chapter::INACTIVE ? [] : ['Only an inactive chapter can be reactivated. An archived chapter is restored first.'],
            'archive' => array_values(array_filter([
                $chapter->status === Chapter::ARCHIVED ? 'The chapter is already archived.' : null,
                $counts['ongoing_events'] > 0 ? $n($counts['ongoing_events'], 'event').' happening right now.' : null,
                $counts['upcoming_events'] > 0 ? $n($counts['upcoming_events'], 'published event').' still to come. Let '.($counts['upcoming_events'] === 1 ? 'it' : 'them').' finish, or cancel '.($counts['upcoming_events'] === 1 ? 'it' : 'them').' first.' : null,
                $counts['unpublished_events'] > 0 ? $n($counts['unpublished_events'], 'draft or unpublished event').' still open. Delete the drafts, or cancel the unpublished events, first.' : null,
            ])),
            'restore' => $chapter->status === Chapter::ARCHIVED ? [] : ['Only an archived chapter can be restored.'],
            'delete' => $this->deletionBlockers($counts),
            default => ['Unknown action.'],
        };
    }

    /**
     * Everything that must be kept, and so stops permanent deletion. Empty only for a genuinely empty chapter.
     *
     * @param  array<string, int|float>  $counts
     * @return list<string>
     */
    public function deletionBlockers(array $counts): array
    {
        $n = fn (int|float $count, string $noun) => number_format($count).' '.str($noun)->plural((int) $count);
        $blockers = [];

        if ($counts['events'] > 0) {
            $blockers[] = 'It has '.$n($counts['events'], 'event').' (archived and cancelled ones included).';
        }
        if ($counts['registrations'] > 0) {
            $blockers[] = 'It has '.$n($counts['registrations'], 'registration').' and '.$n($counts['tickets'], 'valid ticket').'.';
        }
        if ($counts['check_ins'] > 0 || $counts['attended'] > 0) {
            $blockers[] = 'It has attendance records ('.$n($counts['check_ins'], 'gate scan').').';
        }
        if ($counts['certificates'] > 0) {
            $blockers[] = 'Attendees hold '.$n($counts['certificates'], 'certificate').' issued for its events.';
        }
        if ($counts['materials'] > 0) {
            $blockers[] = 'It has '.$n($counts['materials'], 'uploaded document').'.';
        }
        if ($counts['users'] > 0) {
            $blockers[] = $n($counts['users'], 'account').' '.($counts['users'] === 1 ? 'is' : 'are').' assigned to it'.($counts['managers'] > 0 ? ', including '.$n($counts['managers'], 'chapter manager') : '').'. Move them to another chapter first.';
        }
        if ($counts['financial_records'] > 0) {
            $blockers[] = 'It has '.$n($counts['financial_records'], 'paid registration').' that must be kept as financial records.';
        }
        if ($counts['audit_history'] > 0) {
            $blockers[] = 'The audit log holds '.$n($counts['audit_history'], 'entry').' about its events, which must stay traceable to it.';
        }

        return $blockers;
    }

    /**
     * What to keep in mind when the action is allowed.
     *
     * @param  array<string, int|float>  $counts
     * @return list<string>
     */
    public function warnings(string $action, array $counts): array
    {
        $n = fn (int|float $count, string $noun) => number_format($count).' '.str($noun)->plural((int) $count);

        return match ($action) {
            'deactivate' => array_values(array_filter([
                $counts['upcoming_events'] > 0 ? $n($counts['upcoming_events'], 'upcoming event').' will still take place, and ticket holders keep their tickets.' : null,
                $counts['open_registration'] > 0 ? $n($counts['open_registration'], 'event').' stay open for registration until '.($counts['open_registration'] === 1 ? 'its' : 'their').' cutoff.' : null,
                $counts['unpublished_events'] > 0 ? $n($counts['unpublished_events'], 'draft').' cannot be published while the chapter is inactive.' : null,
                $counts['active_users'] > 0 ? $n($counts['active_users'], 'account').' keep signing in and keep access to the chapter\'s records.' : null,
            ])),
            'archive' => array_values(array_filter([
                $counts['active_users'] > 0 ? $n($counts['active_users'], 'account').' stay assigned and can still read the chapter\'s records, but nothing in it can change.' : null,
                $counts['events'] > 0 ? 'Its '.$n($counts['events'], 'event').', tickets, attendance and revenue stay in reports.' : null,
            ])),
            'restore' => ['The chapter comes back as inactive. Reactivate it to start new work.'],
            'delete' => $counts['events'] + $counts['users'] > 0 ? [] : ['Permanent deletion cannot be undone. The audit log keeps a record that the chapter existed.'],
            default => [],
        };
    }

    /**
     * Runs a status change after re-checking it with the chapter row locked, and records it.
     *
     * @throws ValidationException when the action is no longer allowed
     */
    public function transition(Chapter $chapter, string $action, User $actor, ?string $reason = null): void
    {
        $to = [
            'deactivate' => Chapter::INACTIVE,
            'reactivate' => Chapter::ACTIVE,
            'archive' => Chapter::ARCHIVED,
            'restore' => Chapter::INACTIVE,
        ][$action];

        $from = DB::transaction(function () use ($chapter, $action, $actor, $reason, $to) {
            $locked = Chapter::query()->lockForUpdate()->findOrFail($chapter->id);

            if ($blockers = $this->blockers($action, $locked, $this->dependencies($locked))) {
                throw ValidationException::withMessages(['action' => $blockers]);
            }

            $from = $locked->status;
            $locked->forceFill([
                'status' => $to,
                'status_reason' => $reason,
                'status_changed_at' => now(),
                'status_changed_by' => $actor->id,
            ])->save();
            $chapter->setRawAttributes($locked->getAttributes(), true);

            return $from;
        });

        AuditLog::record(
            'chapter.'.['deactivate' => 'deactivated', 'reactivate' => 'reactivated', 'archive' => 'archived', 'restore' => 'restored'][$action],
            self::ACTIONS[$action].' '.$chapter->name.' ('.$chapter->code.')'.($reason ? ': '.$reason : ''),
            $actor,
            subject: $chapter,
            old: ['status' => Chapter::STATUSES[$from] ?? $from],
            new: array_filter(['status' => Chapter::STATUSES[$to], 'reason' => $reason]),
        );

        // The chapter's managers hear about it, and every other administrator; the person who made the change does not.
        $recipients = Recipients::chapterManagers($chapter->id)->merge(Recipients::administrators())
            ->unique('id')->reject(fn (User $user) => $user->id === $actor->id);
        Notification::send($recipients, new ChapterStatusChanged($chapter, $action, $reason));
    }

    /**
     * Deletes a genuinely empty chapter. Returns the reasons it was refused, or an empty list when it was deleted.
     * Every attempt is recorded, refused ones included.
     *
     * @return list<string>
     */
    public function delete(Chapter $chapter, User $actor): array
    {
        $snapshot = $chapter->only(['name', 'code', 'region', 'status']);

        try {
            $blockers = DB::transaction(function () use ($chapter) {
                $locked = Chapter::query()->lockForUpdate()->findOrFail($chapter->id);
                $blockers = $this->deletionBlockers($this->dependencies($locked));

                if ($blockers === []) {
                    $locked->delete();
                }

                return $blockers;
            });
        } catch (QueryException $e) {
            // The database refused: something still points at the chapter that the checks above did not see.
            report($e);
            $blockers = ['The database still holds records linked to this chapter.'];
        }

        if ($blockers !== []) {
            AuditLog::record('chapter.delete_refused', 'Refused to delete chapter '.$chapter->name.': '.implode(' ', $blockers), $actor, AuditLog::FAILED, $chapter);

            return $blockers;
        }

        AuditLog::record('chapter.deleted', 'Deleted chapter '.$chapter->name.' ('.$chapter->code.')', $actor, subject: $chapter, old: $snapshot);

        return [];
    }

    /**
     * Makes an existing chapter manager this chapter's manager, moving them from wherever they were.
     *
     * @throws ValidationException when the chapter cannot take on new staff or the account is not eligible
     */
    public function assignManager(Chapter $chapter, User $manager, User $actor): void
    {
        if ($blocker = $chapter->newWorkBlocker()) {
            throw ValidationException::withMessages(['manager_id' => $blocker]);
        }
        if ($manager->is($actor)) {
            throw ValidationException::withMessages(['manager_id' => 'You cannot change your own chapter assignment.']);
        }
        if (! $manager->hasRole(User::ROLE_MANAGER) || ! $manager->isActive()) {
            throw ValidationException::withMessages(['manager_id' => 'Choose an active account with the Chapter Manager role.']);
        }
        if ($manager->chapter_id === $chapter->id) {
            return;
        }

        $previous = $manager->chapter;
        $manager->forceFill(['chapter_id' => $chapter->id])->save();

        AuditLog::record(
            'chapter.manager_assigned',
            'Made '.$manager->name.' a manager of '.$chapter->name.($previous ? ' (moved from '.$previous->name.')' : ''),
            $actor,
            subject: $chapter,
            old: ['manager' => $manager->name, 'chapter' => $previous?->name ?? 'No chapter'],
            new: ['manager' => $manager->name, 'chapter' => $chapter->name],
        );
    }
}
