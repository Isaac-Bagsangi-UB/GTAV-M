<?php

namespace App\Services;

use App\Events\TicketScanned;
use App\Exceptions\RegistrationException;
use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationCorrection;
use App\Models\User;
use App\Notifications\CertificateAvailable;
use App\Notifications\RegistrationRecordCorrected;
use App\Support\Realtime;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Validates a scanned pass against the central database.
 * Shared by the browser scanner (/gate) and the mobile endpoint (POST /api/v1/checkins/scan).
 *
 * The checks, in order: the ticket exists, belongs to this event, the event is admitting now (not cancelled, doors
 * open, not ended), the ticket is valid (confirmed, not cancelled or awaiting payment), and it was not used before.
 * The staff member's assignment to the event is checked by the caller (the scan-event gate) before anything runs.
 *
 * Every scan is stored in check_ins, including repeats and refusals, so the record is complete and never edited.
 * Admission is atomic: the first admission is a conditional update ("only if not checked in yet"), so when two doors
 * scan the same ticket at the same moment exactly one admits and the other gets "already inside".
 */
class CheckInService
{
    /** HTTP status the API answers with for each outcome. */
    public const HTTP_STATUS = [
        'admitted' => 200,
        'duplicate' => 409,
        'invalid' => 404,
        'wrong_event' => 422,
        'cancelled' => 422,
        'voided' => 422,
        'not_yet_valid' => 422,
        'expired' => 422,
    ];

    /**
     * What the gate screen tells staff to do for each outcome.
     *
     * @var array<string, array{tone: string, instruction: string, label: string}>
     */
    public const VERDICTS = [
        'admitted' => ['tone' => 'ok', 'instruction' => 'LET IN', 'label' => 'Success'],
        'duplicate' => ['tone' => 'warn', 'instruction' => 'ALREADY INSIDE', 'label' => 'Already inside'],
        'invalid' => ['tone' => 'bad', 'instruction' => 'DO NOT LET IN', 'label' => 'Invalid ticket'],
        'wrong_event' => ['tone' => 'bad', 'instruction' => 'DO NOT LET IN', 'label' => 'Wrong event'],
        'cancelled' => ['tone' => 'bad', 'instruction' => 'DO NOT LET IN', 'label' => 'Event cancelled'],
        'voided' => ['tone' => 'bad', 'instruction' => 'DO NOT LET IN', 'label' => 'Ticket voided'],
        'not_yet_valid' => ['tone' => 'bad', 'instruction' => 'NOT YET', 'label' => 'Not yet valid'],
        'expired' => ['tone' => 'bad', 'instruction' => 'DO NOT LET IN', 'label' => 'Expired'],
    ];

    /** Outcomes counted as "other refusals" in the live statistics (duplicates and invalid codes have their own). */
    public const OTHER_REFUSALS = ['wrong_event', 'cancelled', 'voided', 'not_yet_valid', 'expired'];

    /**
     * @param  string  $code  The QR token, or the ticket code typed by hand (e.g. EX-7F3K9Q2M).
     * @return array{authorized: bool, result: string, instruction: string, tone: string, label: string, message: string, attendee: array{name: string, company: ?string}|null, reference_code: ?string, checked_in_at: ?string, activity: array<string, mixed>, event: array<string, mixed>}
     */
    public function scan(string $code, Event $event, User $staff, ?string $device = null): array
    {
        $code = trim($code);

        $outcome = DB::transaction(function () use ($code, $event, $staff, $device) {
            $registration = Registration::with(['user', 'event'])
                ->where(fn ($q) => $q->where('qr_token', $code)->orWhere('reference_code', strtoupper($code)))
                ->lockForUpdate()
                ->first();

            [$result, $message] = $this->assess($registration, $event);
            $firstCheckIn = $registration?->checked_in_at;

            if ($result === 'admitted') {
                // Only one scan can win: the row is updated only while nobody has checked it in yet.
                $won = Registration::query()->whereKey($registration->id)->whereNull('checked_in_at')->update(['checked_in_at' => now()]) === 1;
                $registration->refresh();
                $firstCheckIn = $registration->checked_in_at;
                if (! $won) {
                    [$result, $message] = $this->duplicateVerdict($registration);
                }
            }

            CheckIn::create([
                'registration_id' => $registration?->id,
                'event_id' => $event->id,
                'scanned_by' => $staff->id,
                'result' => $result,
                'code_scanned' => substr($code, 0, 64),
                'device' => $device ? substr($device, 0, 255) : null,
            ]);

            AuditLog::record(
                $result === 'admitted' ? 'checkin.admitted' : 'checkin.refused',
                ($result === 'admitted' ? 'Admitted ' : 'Refused entry ('.str_replace('_', ' ', $result).') for ')
                    .($registration ? $registration->user->name.', ticket '.$registration->reference_code : 'unknown code')
                    .' at "'.$event->title.'"'.($device ? ' · '.$device : ''),
                $staff,
                $result === 'admitted' ? AuditLog::SUCCESS : AuditLog::FAILED,
                $registration ?? $event,
            );

            $scansOfThisTicket = $event->checkIns()
                ->with('registration.user')
                ->where('scanned_by', $staff->id)
                ->when(
                    $registration,
                    fn ($q) => $q->where('registration_id', $registration->id),
                    fn ($q) => $q->whereNull('registration_id')->where('code_scanned', substr($code, 0, 64)),
                )
                ->latest('id')
                ->get();

            return [
                'authorized' => $result === 'admitted',
                'result' => $result,
                'instruction' => self::VERDICTS[$result]['instruction'],
                'tone' => self::VERDICTS[$result]['tone'],
                'label' => self::VERDICTS[$result]['label'],
                'message' => $message,
                // Only a ticket of this event reveals its holder; a ticket of another event shows no personal details.
                'attendee' => $registration && $registration->event_id === $event->id ? [
                    'name' => $registration->user->name,
                    'company' => $registration->user->company,
                ] : null,
                'reference_code' => $registration?->reference_code,
                'checked_in_at' => $firstCheckIn?->toIso8601String(),
                'activity' => $this->activityRow($scansOfThisTicket),
                'event' => $this->attendance($event),
            ];
        });

        // Every door of this event sees the new figures at once (private gate channel). No personal details.
        Realtime::broadcast(new TicketScanned($event, [
            'result' => $outcome['result'],
            'label' => $outcome['label'],
            'headcount' => $outcome['event'],
        ], $device ?: 'Gate'));

        return $outcome;
    }

    /**
     * The admission decision for a ticket at an event, without changing anything.
     * Scanning and the manual search both use it, so a hand search can never let in someone a scan would refuse.
     *
     * @return array{0: string, 1: string} [result, message for the gate screen]
     */
    public function assess(?Registration $registration, Event $event): array
    {
        if (! $registration) {
            return ['invalid', 'No ticket matches this code. Send the guest to the help desk.'];
        }

        if ($registration->event_id !== $event->id) {
            return ['wrong_event', 'This ticket is for another event'.($registration->event ? ' on '.$registration->event->starts_at->format('M j') : '').', not this one.'];
        }

        return match ($event->admissionState()) {
            'cancelled' => ['cancelled', 'This event was cancelled, so no ticket for it is valid. Send the guest to the help desk.'],
            'not_yet' => ['not_yet_valid', 'Doors open at '.$event->admissionOpensAt()->format('g:i A, M j').'. Ask the guest to come back then.'],
            'ended', 'closed' => ['expired', 'Admission for this event has closed.'],
            default => match (true) {
                $registration->isPending() => ['voided', 'The payment for this ticket has not been verified yet, so it is not valid. Send the guest to the help desk.'],
                ! $registration->isConfirmed() => ['voided', 'This ticket was cancelled. Send the guest to the help desk.'],
                $registration->checked_in_at !== null => $this->duplicateVerdict($registration),
                default => ['admitted', 'Valid ticket. Welcome them in.'],
            },
        };
    }

    /** @return array{0: string, 1: string} */
    private function duplicateVerdict(Registration $registration): array
    {
        return ['duplicate', 'Entered at '.$registration->checked_in_at->format('g:i A, M j').'. Check their ID before letting them back in.'];
    }

    /**
     * Latest gate activity for an event: one row per ticket (or per unknown code), newest first.
     * Repeated scans of the same ticket are counted instead of listed again. Gate staff see only their own scans.
     *
     * @return list<array<string, mixed>>
     */
    public function recentActivity(Event $event, int $limit = 8, ?User $scannedBy = null): array
    {
        return $event->checkIns()
            ->with('registration.user')
            ->when($scannedBy, fn ($q) => $q->where('scanned_by', $scannedBy->id))
            ->latest('id')
            ->limit(500)
            ->get()
            ->groupBy(fn (CheckIn $scan) => $this->activityKey($scan))
            ->take($limit)
            ->map(fn (Collection $scans) => $this->activityRow($scans))
            ->values()
            ->all();
    }

    /**
     * Manual lookup for when a QR code cannot be scanned: this event's ticket holders by name, company or ticket code,
     * with what a scan would decide right now. Admitting from the results goes through scan(), never around it.
     *
     * @return list<array{reference_code: string, name: string, company: ?string, registration: string, ticket: string, can_admit: bool, verdict: string, checked_in_at: ?string}>
     */
    public function search(Event $event, string $term, int $limit = 10): array
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($term)).'%';

        return $event->registrations()
            ->with(['user', 'event'])
            ->where(fn ($q) => $q
                ->where('reference_code', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->matchingName($term)->orWhere('company', 'like', $like)))
            ->limit($limit)
            ->get()
            ->map(function (Registration $r) use ($event) {
                [$result] = $this->assess($r, $event);

                return [
                    'reference_code' => $r->reference_code,
                    'name' => $r->user->name,
                    'company' => $r->user->company,
                    'registration' => match ($r->status) {
                        Registration::CONFIRMED => 'Confirmed',
                        Registration::PENDING => 'Payment pending',
                        default => 'Cancelled',
                    },
                    'ticket' => $r->isConfirmed() && $event->status !== 'cancelled' ? 'Valid' : 'Not valid',
                    'can_admit' => $result === 'admitted',
                    'verdict' => self::VERDICTS[$result]['label'],
                    'checked_in_at' => $r->checked_in_at?->toIso8601String(),
                ];
            })
            ->all();
    }

    /**
     * Live figures for one event. Entries come from attendance records (one per admitted ticket), never from the
     * number of scans; duplicates, invalid codes and other refusals are counted separately from the scan log.
     *
     * @return array{id: int, title: string, capacity: int, confirmed: int, checked_in: int, remaining: int, duplicates: int, invalid: int, rejected: int, capacity_left: ?int}
     */
    public function attendance(Event $event): array
    {
        $confirmed = $event->confirmedRegistrations()->count();
        $checkedIn = $event->confirmedRegistrations()->whereNotNull('checked_in_at')->count();
        $refusals = $event->checkIns()->where('result', '!=', 'admitted')
            ->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result');

        return [
            'id' => $event->id,
            'title' => $event->title,
            'capacity' => $event->capacity,
            'confirmed' => $confirmed,
            'checked_in' => $checkedIn,
            'remaining' => max(0, $confirmed - $checkedIn),
            'duplicates' => (int) ($refusals['duplicate'] ?? 0),
            'invalid' => (int) ($refusals['invalid'] ?? 0),
            'rejected' => (int) collect(self::OTHER_REFUSALS)->sum(fn ($result) => $refusals[$result] ?? 0),
            'capacity_left' => $event->capacity > 0 ? max(0, $event->capacity - $checkedIn) : null,
        ];
    }

    private function activityKey(CheckIn $scan): string
    {
        return $scan->registration_id ? 'ticket-'.$scan->registration_id : 'code-'.md5((string) $scan->code_scanned);
    }

    /**
     * Summarize all scans of one ticket (newest first) as a single row for the gate screen.
     *
     * @param  Collection<int, CheckIn>  $scans
     * @return array{key: string, name: string, company: ?string, reference: ?string, status: string, status_label: string, detail: string, last_scan_at: string, device: ?string, scans: int, repeat_note: ?string}
     */
    private function activityRow(Collection $scans): array
    {
        $latest = $scans->first();
        $registration = $latest->registration;
        $entered = $scans->firstWhere('result', 'admitted');
        // Details of a ticket for another event stay hidden: the scan only says it is not for this one.
        $ownTicket = $registration && $registration->event_id === $latest->event_id;

        [$status, $label, $detail] = match (true) {
            $entered !== null => ['inside', 'Inside', 'Entered '.$entered->created_at->format('g:i A')],
            $latest->result === 'duplicate' => ['inside', 'Duplicate', 'Entered '.$registration?->checked_in_at?->format('g:i A, M j')],
            $latest->result === 'cancelled' => ['refused', 'Not let in', 'Event was cancelled'],
            $latest->result === 'voided' => ['refused', 'Not let in', 'Ticket is not valid'],
            $latest->result === 'not_yet_valid' => ['refused', 'Not let in', 'Doors not open yet'],
            $latest->result === 'expired' => ['refused', 'Not let in', 'Admission closed'],
            $latest->result === 'wrong_event' => ['refused', 'Not let in', 'Ticket is for another event'],
            default => ['refused', 'Not let in', 'Ticket not found'],
        };

        if ($status === 'refused') {
            $detail .= ' · '.$latest->created_at->format('g:i A');
        }
        $count = $scans->count();

        return [
            'key' => $this->activityKey($latest),
            'name' => $ownTicket ? $registration->user?->name : ($registration ? 'Ticket for another event' : 'Unknown ticket'),
            'company' => $ownTicket ? $registration->user?->company : null,
            'reference' => $registration?->reference_code ?? $latest->code_scanned,
            'status' => $status,
            'status_label' => $label,
            'detail' => $detail,
            'last_scan_at' => $latest->created_at->format('g:i A'),
            'device' => $latest->device,
            'scans' => $count,
            'repeat_note' => $count > 1 ? 'Scanned '.$count.' times · last '.$latest->created_at->format('g:i A') : null,
        ];
    }

    /**
     * Why an organiser cannot correct this registration's attendance, or null when they can. Attendance can be
     * corrected once the event has started, while it is neither cancelled nor archived.
     */
    public function attendanceCorrectionBlocker(Registration $registration): ?string
    {
        $event = $registration->event;

        return match (true) {
            $event->status === 'cancelled' => 'This event was cancelled, so nobody attended it.',
            $event->isReadOnly() => $event->readOnlyReason(),
            $event->starts_at->isFuture() => 'Attendance can be corrected once the event has started.',
            $registration->checked_in_at === null && ! $registration->isConfirmed() => 'Only a valid ticket can be marked as attended.',
            default => null,
        };
    }

    /**
     * Corrects attendance by hand: records a missed scan ($attendedAt given) or removes an admission recorded by
     * mistake ($attendedAt null), with a reason. The gate scans in check_ins are never touched, and the value before
     * the change is kept in the registration's correction history and the audit log.
     */
    public function correctAttendance(Registration $registration, User $actor, ?CarbonInterface $attendedAt, string $reason): RegistrationCorrection
    {
        [$registration, $correction] = DB::transaction(function () use ($registration, $actor, $attendedAt, $reason) {
            $locked = Registration::query()->with('event')->lockForUpdate()->findOrFail($registration->id);

            if ($blocker = $this->attendanceCorrectionBlocker($locked)) {
                throw new RegistrationException($blocker);
            }
            if ($attendedAt !== null && $locked->checked_in_at !== null) {
                throw new RegistrationException('This ticket is already recorded as attended at '.$locked->checked_in_at->format('g:i A, M j').'. Nothing was changed.');
            }
            if ($attendedAt === null && $locked->checked_in_at === null) {
                throw new RegistrationException('This ticket is not recorded as attended. Nothing was changed.');
            }
            if ($attendedAt !== null && ($attendedAt->lt($locked->event->starts_at) || $attendedAt->gt($locked->event->ends_at->min(now())))) {
                throw new RegistrationException('The arrival time must fall between the start of the event and '.($locked->event->ends_at->isPast() ? 'its end' : 'now').'.');
            }

            $old = ['checked_in_at' => $locked->checked_in_at?->toDateTimeString()];
            $locked->forceFill(['checked_in_at' => $attendedAt])->save();

            $correction = $locked->corrections()->create([
                'kind' => RegistrationCorrection::ATTENDANCE,
                'old' => $old,
                'new' => ['checked_in_at' => $attendedAt?->toDateTimeString()],
                'reason' => $reason,
                'corrected_by' => $actor->id,
            ]);

            return [$locked, $correction];
        });

        AuditLog::record('attendance.corrected', ($attendedAt ? 'Recorded '.$registration->reference_code.' as attended' : 'Removed the admission of '.$registration->reference_code)
            .' at "'.$registration->event->title.'". Reason: '.$reason, $actor, subject: $registration, old: $correction->old, new: $correction->new + ['reason' => $reason]);

        $registration->loadMissing('user');
        $registration->user->notify(new RegistrationRecordCorrected($registration, $correction));
        if ($attendedAt && $registration->event->phase() === 'completed') {
            $registration->user->notify(new CertificateAvailable($registration));
        }

        return $correction;
    }
}
