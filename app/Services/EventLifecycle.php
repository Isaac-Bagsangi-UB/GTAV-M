<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\CertificateAvailable;
use App\Notifications\EventCancelled;
use App\Notifications\EventCapacityReached;
use App\Notifications\EventPublished;
use App\Notifications\EventScheduleChanged;
use App\Notifications\RegistrationMilestone;
use App\Notifications\SpeakerCertificateAvailable;
use App\Notifications\SpeakerSessionChanged;
use App\Support\Recipients;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * The event lifecycle: which actions an event allows at its current stage, which details are locked,
 * and the actions themselves (publish, unpublish, close or reopen registration, cancel, archive, delete).
 *
 * Every rule here is checked on the server; the management screens only show what this class allows.
 */
class EventLifecycle
{
    /** @var list<string> */
    public const DETAIL_FIELDS = ['title', 'type', 'description'];

    /** Changing these after people registered needs confirmation and notifies them. @var list<string> */
    public const SCHEDULE_FIELDS = ['venue', 'city', 'starts_at', 'ends_at'];

    /** @var list<string> */
    public const REGISTRATION_FIELDS = ['registration_opens_at', 'registration_closes_at', 'capacity', 'ticket_price'];

    /** @var list<string> */
    public const STRUCTURE_FIELDS = ['chapter_id', 'parent_id'];

    /** The management actions, in the order the screen offers them. @var array<string, string> */
    public const ACTIONS = [
        'publish' => 'Publish',
        'close_registration' => 'Close registration',
        'reopen_registration' => 'Reopen registration',
        'unpublish' => 'Unpublish',
        'cancel' => 'Cancel event',
        'archive' => 'Archive',
        'delete' => 'Delete permanently',
    ];

    /** Readable names for the fields, for messages and notifications. @var array<string, string> */
    public const FIELD_LABELS = [
        'title' => 'Title', 'type' => 'Type', 'description' => 'Description', 'venue' => 'Venue', 'city' => 'City',
        'starts_at' => 'Starts', 'ends_at' => 'Ends', 'registration_opens_at' => 'Registration opens',
        'registration_closes_at' => 'Registration cutoff', 'capacity' => 'Maximum headcount',
        'ticket_price' => 'Ticket price', 'chapter_id' => 'Chapter', 'parent_id' => 'Part of',
    ];

    /** Why the event cannot be edited at all right now, or null when it can. */
    public function editBlocker(Event $event): ?string
    {
        if ($event->chapter?->isArchived()) {
            return 'This event belongs to an archived chapter. It is kept read-only for the record.';
        }

        return match ($event->phase()) {
            'archived' => 'This event is archived. It is kept read-only for reporting.',
            'cancelled' => 'This event was cancelled. Its details are kept as they were for the record.',
            'completed' => 'This event has finished. Its details are kept as they were for the record; reports and attendance stay available.',
            default => null,
        };
    }

    /**
     * Fields that cannot change at the event's current stage, with the reason shown next to each.
     *
     * @return array<string, string>
     */
    public function lockedFields(Event $event): array
    {
        $phase = $event->phase();
        $all = [...self::DETAIL_FIELDS, ...self::SCHEDULE_FIELDS, ...self::REGISTRATION_FIELDS, ...self::STRUCTURE_FIELDS];

        if ($blocker = $this->editBlocker($event)) {
            return array_fill_keys($all, $blocker);
        }

        if ($phase === 'ongoing') {
            return array_fill_keys(array_diff($all, ['description']), 'Locked while the event is under way.');
        }

        $locked = [];

        if ($event->registrations()->exists()) {
            $locked += array_fill_keys(self::STRUCTURE_FIELDS, 'Locked once people have registered, so their tickets stay with the right chapter.');
        }

        if (in_array($phase, ['registration_open', 'registration_closed'], true)) {
            $locked['registration_opens_at'] = 'Registration has already opened.';
        }

        return $locked;
    }

    /**
     * What must be true before the event can be published, each with whether it is.
     *
     * @return list<array{label: string, ok: bool, detail: string|null}>
     */
    public function publishChecklist(Event $event, ?User $user = null): array
    {
        $item = fn (string $label, bool $ok, ?string $detail = null) => ['label' => $label, 'ok' => $ok, 'detail' => $ok ? null : $detail];
        $confirmed = $event->confirmedRegistrations()->count();
        $parent = $event->parent;

        return [
            $item('Title, type and description', filled($event->title) && array_key_exists((string) $event->type, Event::TYPES) && filled($event->description), 'Add a description so attendees know what to expect.'),
            $item('Chapter assigned', $event->chapter_id !== null, 'Choose the chapter that runs the event.'),
            $item('Chapter is active', (bool) $event->chapter?->isActive(), 'An inactive or archived chapter cannot publish events. An administrator can reactivate it.'),
            $item('Venue and city', filled($event->venue) && filled($event->city), 'Add the city as well as the venue.'),
            $item('Starts in the future and ends after it starts', $event->starts_at?->isFuture() && $event->ends_at?->gt($event->starts_at), 'Set a start date in the future and an end after it.'),
            $item('Registration opens before the cutoff', $event->registration_opens_at?->lt($event->registration_closes_at), 'Registration must open before it closes.'),
            $item('Cutoff is in the future, no later than the start', $event->registration_closes_at?->isFuture() && $event->registration_closes_at->lte($event->starts_at), 'Set the cutoff between now and the start of the event.'),
            $item('Valid price and a positive headcount', (float) $event->ticket_price >= 0 && $event->capacity >= 1, 'Set a price of 0 or more and at least one seat.'),
            $item('Registrations fit the headcount', $confirmed <= $event->capacity, "{$confirmed} people already hold tickets; raise the headcount."),
            $item('Parent event is published', ! $parent || $parent->status === 'published', 'Publish "'.$parent?->title.'" first.'),
            $item('You may publish for this chapter', ! $user || Gate::forUser($user)->allows('manage-event', $event), 'Only this chapter\'s managers and administrators can publish it.'),
        ];
    }

    /**
     * Every management action with whether it is allowed now and, when it is not, why.
     *
     * Actions that make no sense at this stage are not visible; visible ones that are blocked are shown disabled
     * with the reason.
     *
     * @return array<string, array{label: string, visible: bool, allowed: bool, reason: string|null}>
     */
    public function actions(Event $event, User $user): array
    {
        $phase = $event->phase();
        $visible = [
            'publish' => in_array($phase, ['draft', 'unpublished'], true),
            'close_registration' => $phase === 'registration_open',
            'reopen_registration' => $phase === 'registration_closed',
            'unpublish' => in_array($phase, Event::PRE_EVENT_PHASES, true),
            'cancel' => ! in_array($phase, ['draft', ...Event::FINAL_PHASES], true),
            'archive' => in_array($phase, ['completed', 'cancelled'], true),
            'delete' => $event->status === 'draft',
        ];
        $result = [];

        foreach (self::ACTIONS as $action => $label) {
            $reason = $this->blocker($action, $event, $user);
            $result[$action] = ['label' => $label, 'visible' => $visible[$action], 'allowed' => $reason === null, 'reason' => $reason];
        }

        return $result;
    }

    /** Why the action is not allowed for this user and event right now, or null when it is. */
    public function blocker(string $action, Event $event, User $user): ?string
    {
        $phase = $event->phase();
        $label = mb_strtolower(Event::PHASES[$phase]);

        if ($event->chapter?->isArchived()) {
            return 'This event belongs to an archived chapter and is read-only.';
        }

        return match ($action) {
            'publish' => match (true) {
                ! in_array($phase, ['draft', 'unpublished'], true) => 'The event is already '.$label.'.',
                collect($this->publishChecklist($event, $user))->contains('ok', false) => 'Complete the publishing checklist first.',
                default => null,
            },
            'unpublish' => match (true) {
                ! Gate::forUser($user)->allows('unpublish-event', $event) => 'Only administrators can unpublish an event.',
                ! in_array($phase, Event::PRE_EVENT_PHASES, true) => 'Only a published event that has not started can be unpublished.',
                default => null,
            },
            'close_registration' => $phase === 'registration_open' ? null : 'Registration is not open.',
            'reopen_registration' => match (true) {
                $phase !== 'registration_closed' => 'Registration can only be reopened while it is closed and the event has not started.',
                $event->registration_closes_at->isPast() => 'The cutoff has passed. Edit the event and set a later cutoff instead.',
                $event->seatsLeft() <= 0 => 'Every seat is taken. Raise the headcount instead.',
                default => null,
            },
            'cancel' => match (true) {
                ! Gate::forUser($user)->allows('cancel-event', $event) => 'You cannot cancel this event.',
                $phase === 'draft' => 'A draft was never public. Delete it, or keep it as a draft.',
                in_array($phase, Event::FINAL_PHASES, true) => 'The event is already '.$label.'.',
                default => null,
            },
            'archive' => match (true) {
                ! Gate::forUser($user)->allows('archive-event', $event) => 'Only administrators can archive events.',
                ! in_array($phase, ['completed', 'cancelled'], true) => 'Only completed or cancelled events can be archived.',
                default => null,
            },
            'delete' => match (true) {
                ! Gate::forUser($user)->allows('delete-event', $event) => 'Only administrators can delete events.',
                default => $this->deletionBlockers($event)[0] ?? null,
            },
            default => 'Unknown action.',
        };
    }

    /**
     * Everything that stops the event from being deleted permanently. Empty when it can be.
     *
     * @return list<string>
     */
    public function deletionBlockers(Event $event): array
    {
        $blockers = [];

        if ($event->status !== 'draft') {
            $blockers[] = 'Only drafts can be deleted. A published event is kept: unpublish, cancel or archive it instead.';
        }
        if ($count = $event->registrations()->count()) {
            $blockers[] = "It has {$count} ".str('registration')->plural($count).' (including cancelled ones), which are kept as financial records.';
        }
        if ($event->checkIns()->exists()) {
            $blockers[] = 'It has attendance records.';
        }
        if ($count = $event->materials()->count()) {
            $blockers[] = "It has {$count} uploaded ".str('file')->plural($count).'.';
        }
        if ($count = $event->children()->count()) {
            $blockers[] = "It has {$count} ".str('sub-event')->plural($count).'.';
        }

        return $blockers;
    }

    public function publish(Event $event, User $user): void
    {
        $from = $event->status;
        $event->forceFill(['status' => 'published', 'published_at' => $event->published_at ?? now()])->save();

        AuditLog::record('event.published', 'Published "'.$event->title.'"', $user, subject: $event,
            old: ['status' => $from], new: ['status' => 'published']);
        $this->syncPhase($event, log: false);

        // The organisers (except whoever published it), and the speakers and gate staff already assigned to it.
        Notification::send(Recipients::paymentReviewers($event)->reject(fn (User $person) => $person->is($user)), new EventPublished($event));
        Notification::send(User::active()->whereIn('id', $event->speakers()->select('users.id'))->get(), new EventPublished($event, EventPublished::SPEAKER));
        Notification::send(User::active()->whereIn('id', $event->staff()->select('users.id'))->get(), new EventPublished($event, EventPublished::GATE));
    }

    /**
     * Tells the event's organisers when registrations pass half and 90% of the seats. Each milestone is announced
     * once (see RegistrationMilestone::dedupeKey); the last seat has its own notification.
     */
    public function announceMilestones(Event $event): void
    {
        if ($event->status !== 'published' || $event->capacity <= 0) {
            return;
        }

        $confirmed = $event->confirmedCount();
        $reached = collect(RegistrationMilestone::PERCENTS)
            ->filter(fn (int $percent) => $confirmed * 100 >= $percent * $event->capacity && $confirmed < $event->capacity)
            ->last();

        if ($reached !== null) {
            Notification::send(Recipients::paymentReviewers($event), new RegistrationMilestone($event, $reached, $confirmed));
        }
    }

    public function unpublish(Event $event, User $user): void
    {
        $event->forceFill(['status' => 'unpublished'])->save();

        AuditLog::record('event.unpublished', 'Unpublished "'.$event->title.'": hidden from attendees, '.$event->confirmedCount().' existing tickets kept', $user, subject: $event,
            old: ['status' => 'published'], new: ['status' => 'unpublished']);
        $this->syncPhase($event, log: false);
    }

    public function closeRegistration(Event $event, User $user): void
    {
        $event->forceFill(['registration_closed_at' => now()])->save();

        AuditLog::record('event.registration_closed', 'Closed registration early for "'.$event->title.'" at '.$event->confirmedCount().' of '.$event->capacity.' seats', $user, subject: $event,
            new: ['registration_closed_at' => $event->registration_closed_at->toDateTimeString()]);
        $this->syncPhase($event, log: false);
    }

    public function reopenRegistration(Event $event, User $user): void
    {
        $closedAt = $event->registration_closed_at;
        $event->forceFill(['registration_closed_at' => null])->save();

        AuditLog::record('event.registration_reopened', 'Reopened registration for "'.$event->title.'" until '.$event->registration_closes_at->format('M j, Y g:i A'), $user, subject: $event,
            old: ['registration_closed_at' => $closedAt?->toDateTimeString()], new: ['registration_closed_at' => null]);
        $this->syncPhase($event, log: false);
    }

    /**
     * Cancels the event and tells everyone involved. Registrations, tickets and attendance are kept as they are;
     * the gate refuses tickets for a cancelled event.
     */
    public function cancel(Event $event, User $user, string $reason): void
    {
        $from = $event->status;
        $event->forceFill([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $user->id,
            'cancellation_reason' => $reason,
        ])->save();

        $recipients = User::active()
            ->where(fn ($q) => $q->whereIn('id', $event->confirmedRegistrations()->select('user_id'))
                ->orWhereIn('id', $event->speakerInvitations()->wherePivot('status', '!=', Event::SPEAKER_DECLINED)->select('users.id'))
                ->orWhereIn('id', $event->staff()->select('users.id')))
            ->get();
        Notification::send($recipients, new EventCancelled($event));

        AuditLog::record('event.cancelled', 'Cancelled "'.$event->title.'" and notified '.$recipients->count().' people. Reason: '.$reason, $user, subject: $event,
            old: ['status' => $from], new: ['status' => 'cancelled', 'cancellation_reason' => $reason]);
        $this->syncPhase($event, log: false);
    }

    public function archive(Event $event, User $user): void
    {
        $event->forceFill(['archived_at' => now()])->save();

        AuditLog::record('event.archived', 'Archived "'.$event->title.'": now read-only, records kept for reporting', $user, subject: $event,
            new: ['archived_at' => $event->archived_at->toDateTimeString()]);
        $this->syncPhase($event, log: false);
    }

    /**
     * Saves changes to an event's details. The capacity is checked again while the event row is locked, so a
     * registration arriving at the same moment cannot leave more tickets than seats.
     * Ticket holders are told about changes to the date, time or venue.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: int} before, after, and how many people were notified
     */
    public function update(Event $event, array $data, bool $registrantsConfirmed): array
    {
        [$old, $new, $notified] = DB::transaction(function () use ($event, $data, $registrantsConfirmed) {
            $locked = Event::whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $confirmed = $locked->registrations()->whereIn('status', Registration::HOLDS_SEAT)->count();

            if ($data['capacity'] < $confirmed) {
                throw ValidationException::withMessages([
                    'capacity' => "Capacity cannot go below the {$confirmed} seats already taken (confirmed tickets and payments awaiting verification).",
                ]);
            }

            $before = $event->only(self::SCHEDULE_FIELDS);
            $event->fill($data);
            $scheduleChanged = $event->isDirty(self::SCHEDULE_FIELDS);
            $mustNotify = $scheduleChanged && $confirmed > 0 && $event->status !== 'draft';

            if ($mustNotify && ! $registrantsConfirmed) {
                throw ValidationException::withMessages([
                    'notify_registrants' => "{$confirmed} people hold tickets. Confirm that they should be told about the new date, time or venue.",
                ]);
            }

            $event->save();
            [$old, $new] = AuditLog::changesOf($event);

            $changes = [];
            foreach (self::SCHEDULE_FIELDS as $field) {
                if (array_key_exists($field, $new)) {
                    $changes[self::FIELD_LABELS[$field]] = ['from' => $this->readable($before[$field]), 'to' => $this->readable($event->{$field})];
                }
            }

            // Confirmed speakers and assigned gate staff always hear about a new date, time or venue, whether or not
            // tickets were sold.
            if ($scheduleChanged && $event->status !== 'draft') {
                Notification::send(User::active()->whereIn('id', $event->speakers()->select('users.id'))->get(), new SpeakerSessionChanged($event, $changes));
                Notification::send(User::active()->whereIn('id', $event->staff()->select('users.id'))->get(), new EventScheduleChanged($event, $changes, forGateStaff: true));
            }

            $notified = 0;
            if ($mustNotify) {
                $holders = User::active()->whereIn('id', $event->confirmedRegistrations()->select('user_id'))->get();
                Notification::send($holders, new EventScheduleChanged($event, $changes));
                $notified = $holders->count();
            }

            return [$old, $new, $notified];
        });

        if ($notified > 0) {
            AuditLog::record('event.registrants_notified', 'Told '.$notified.' ticket holders that the date, time or venue of "'.$event->title.'" changed', subject: $event, old: $old, new: $new);
        }
        $this->syncPhase($event, log: false);

        return [$old, $new, $notified];
    }

    /**
     * Stores the event's current stage, and logs the change when it happened on its own (dates passing,
     * the last seat taken). Manual actions log themselves and pass log: false.
     *
     * @return bool whether the stage changed
     */
    public function syncPhase(Event $event, bool $log = true): bool
    {
        $previous = $event->getAttributes()['recorded_phase'] ?? null;
        $current = $event->phase();

        if ($previous === $current) {
            return false;
        }

        // Without touching updated_at: the event itself did not change.
        DB::table('events')->where('id', $event->id)->update(['recorded_phase' => $current]);
        $event->setAttribute('recorded_phase', $current)->syncOriginalAttribute('recorded_phase');

        if ($log && $previous !== null) {
            $why = match ($current) {
                'registration_open' => 'registration opened on schedule',
                'registration_closed' => $event->seatsLeft() <= 0 ? 'all '.$event->capacity.' seats are taken' : 'the registration cutoff passed',
                'ongoing' => 'the event started',
                'completed' => 'the event ended',
                default => 'its dates or seats changed',
            };

            AuditLog::record(
                'event.phase_changed',
                '"'.$event->title.'" moved from '.Event::PHASES[$previous].' to '.Event::PHASES[$current].' automatically: '.$why,
                subject: $event,
                old: ['phase' => $previous],
                new: ['phase' => $current],
                automatic: true,
            );

            $this->announcePhase($event, $current);
        }

        return true;
    }

    /**
     * Tells the right people about a stage the event reached on its own: the last seat taken (its chapter's managers
     * and administrators) or the event ending (attendees who were checked in, whose certificates are now ready).
     */
    private function announcePhase(Event $event, string $phase): void
    {
        if ($phase === 'registration_closed' && $event->seatsLeft() <= 0) {
            Notification::send(Recipients::chapterManagers($event->chapter_id)->merge(Recipients::administrators())->unique('id'), new EventCapacityReached($event));
        }

        if ($phase === 'completed') {
            Notification::send(User::active()->whereIn('id', $event->speakers()->select('users.id'))->get(), new SpeakerCertificateAvailable($event));
            $event->confirmedRegistrations()->whereNotNull('checked_in_at')->with('user')->get()
                ->each(fn (Registration $registration) => $registration->user->notify(new CertificateAvailable($registration->setRelation('event', $event))));
        }
    }

    private function readable(mixed $value): string
    {
        return $value instanceof DateTimeInterface ? $value->format('M j, Y g:i A') : (string) ($value ?? '-');
    }
}
