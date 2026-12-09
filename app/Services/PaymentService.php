<?php

namespace App\Services;

use App\Exceptions\RegistrationException;
use App\Models\AuditLog;
use App\Models\Registration;
use App\Models\RegistrationCorrection;
use App\Models\User;
use App\Notifications\PaymentRejected;
use App\Notifications\RefundProcessed;
use App\Notifications\RefundRequested;
use App\Notifications\RegistrationConfirmed;
use App\Notifications\RegistrationRecordCorrected;
use App\Support\Recipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Payment verification and refunds.
 *
 * GTAV-M takes payment outside the site (bank transfer or a company purchase order), so a person checks each one:
 * the event's chapter managers or an administrator verify or reject it, and administrators process refunds.
 * Every decision re-reads the registration with its row locked, so two people acting at once, or a double click,
 * can never decide the same payment twice. Notifications go out only after the change is saved.
 */
class PaymentService
{
    public function __construct(private EventLifecycle $lifecycle) {}

    /** Confirms a pending registration and issues its ticket. */
    public function verify(Registration $registration, User $actor): Registration
    {
        $registration = DB::transaction(function () use ($registration, $actor) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if (! $locked->isPending()) {
                throw new RegistrationException('This payment was already '.($locked->isConfirmed() ? 'verified' : 'decided').'. Nothing was changed.');
            }

            $locked->forceFill([
                'status' => Registration::CONFIRMED,
                'payment_status' => Registration::PAYMENT_VERIFIED,
                'paid_at' => now(),
                'verified_by' => $actor->id,
            ])->save();

            return $locked;
        });

        $registration->load(['user', 'event']);
        AuditLog::record('payment.verified', 'Verified the payment for '.$registration->reference_code.' ('.$registration->event->title.')', $actor, subject: $registration,
            old: ['payment' => 'Awaiting verification'], new: ['payment' => 'Paid', 'amount' => (string) $registration->amount_paid]);
        $registration->user->notify(new RegistrationConfirmed($registration, paymentVerified: true));
        $this->lifecycle->announceMilestones($registration->event->fresh());

        return $registration;
    }

    /** Refuses a pending payment: the registration is cancelled and its seat released. */
    public function reject(Registration $registration, User $actor, string $reason): Registration
    {
        $registration = DB::transaction(function () use ($registration, $actor, $reason) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if (! $locked->isPending()) {
                throw new RegistrationException('This payment was already decided. Nothing was changed.');
            }

            $locked->forceFill([
                'status' => Registration::CANCELLED,
                'cancelled_at' => now(),
                'payment_status' => Registration::PAYMENT_FAILED,
                'rejected_at' => now(),
                'rejected_by' => $actor->id,
                'rejection_reason' => $reason,
            ])->save();

            return $locked;
        });

        $registration->load(['user', 'event']);
        AuditLog::record('payment.rejected', 'Rejected the payment for '.$registration->reference_code.': '.$reason, $actor, subject: $registration,
            old: ['payment' => 'Awaiting verification'], new: ['payment' => 'Payment not accepted', 'reason' => $reason]);
        $registration->user->notify(new PaymentRejected($registration));
        $this->lifecycle->syncPhase($registration->event->fresh());

        return $registration;
    }

    /** The attendee asks for their money back on a cancelled registration, or one for a cancelled event. */
    public function requestRefund(Registration $registration, string $reason): Registration
    {
        $registration = DB::transaction(function () use ($registration, $reason) {
            $locked = Registration::query()->with('event')->lockForUpdate()->findOrFail($registration->id);

            if ($blocker = $locked->refundBlocker()) {
                throw new RegistrationException($blocker);
            }

            $locked->forceFill([
                'refund_status' => Registration::REFUND_REQUESTED,
                'refund_reason' => $reason,
                'refund_requested_at' => now(),
                'refund_amount' => $locked->amount_paid,
            ])->save();

            return $locked;
        });

        $registration->load(['user', 'event']);
        AuditLog::record('refund.requested', 'Requested a refund of $'.number_format((float) $registration->refund_amount, 2).' for '.$registration->reference_code, subject: $registration,
            new: ['refund' => 'Requested', 'reason' => $reason]);
        Notification::send(Recipients::administrators(), new RefundRequested($registration));

        return $registration;
    }

    /**
     * An administrator records the refund as paid back, in full or in part, or declines it with a note.
     * A partial refund keeps the rest of the payment (a cancellation fee, for example) as money collected.
     */
    public function processRefund(Registration $registration, User $actor, bool $approve, ?string $note = null, ?float $amount = null): Registration
    {
        $registration = DB::transaction(function () use ($registration, $actor, $approve, $note, $amount) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if ($locked->refund_status !== Registration::REFUND_REQUESTED) {
                throw new RegistrationException('This refund was already processed. Nothing was changed.');
            }

            $requested = round((float) $locked->refund_amount, 2);
            $refunded = $amount === null ? $requested : round($amount, 2);
            if ($approve && ($refunded <= 0 || $refunded > $requested)) {
                throw new RegistrationException('The refund must be more than $0.00 and at most the $'.number_format($requested, 2).' that was paid. Nothing was changed.');
            }

            $locked->forceFill([
                'refund_status' => $approve ? Registration::REFUND_REFUNDED : Registration::REFUND_DECLINED,
                'refunded_at' => $approve ? now() : null,
                'refund_processed_by' => $actor->id,
                'refund_note' => $note,
            ]);

            if ($approve) {
                // The money (or part of it) is returned, so the ticket is void; only what was kept still counts.
                $locked->forceFill([
                    'refunded_amount' => $refunded,
                    'payment_status' => $refunded < (float) $locked->amount_paid ? Registration::PAYMENT_PARTIALLY_REFUNDED : Registration::PAYMENT_REFUNDED,
                    'status' => Registration::CANCELLED,
                    'cancelled_at' => $locked->cancelled_at ?? now(),
                ]);
            }
            $locked->save();

            return $locked;
        });

        $registration->load(['user', 'event']);
        $partial = $registration->payment_status === Registration::PAYMENT_PARTIALLY_REFUNDED;
        AuditLog::record($approve ? 'refund.processed' : 'refund.declined',
            ($approve ? 'Refunded $'.number_format((float) $registration->refunded_amount, 2).($partial ? ' of $'.number_format((float) $registration->amount_paid, 2) : '').' for ' : 'Declined the refund for ').$registration->reference_code.($note ? ': '.$note : ''),
            $actor, subject: $registration, old: ['refund' => 'Requested', 'requested' => (string) $registration->refund_amount],
            new: array_filter(['refund' => $approve ? ($partial ? 'Partly refunded' : 'Refunded') : 'Declined', 'refunded' => $approve ? (string) $registration->refunded_amount : null, 'note' => $note]));
        $registration->user->notify(new RefundProcessed($registration));
        if ($approve) {
            Notification::send(Recipients::chapterManagers($registration->event->chapter_id), new RefundProcessed($registration, forOrganisers: true));
        }

        return $registration;
    }

    /**
     * An administrator corrects a received payment's amount, reference or method, with a reason. The values before
     * the change are kept in the registration's correction history and in the audit log; nothing is overwritten
     * without a trace.
     *
     * @param  array{amount_paid?: float|string|null, payment_reference?: string|null, payment_method?: string|null}  $values
     */
    public function correctPayment(Registration $registration, User $actor, array $values, string $reason): RegistrationCorrection
    {
        [$registration, $correction] = DB::transaction(function () use ($registration, $actor, $values, $reason) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if (! $locked->isCollected()) {
                throw new RegistrationException('Only payments that were received can be corrected. Verify or reject a pending payment instead.');
            }
            if ($locked->refund_status === Registration::REFUND_REQUESTED) {
                throw new RegistrationException('A refund request is open for this payment. Process it first, then correct the payment.');
            }

            $old = [];
            $new = [];
            foreach (['amount_paid', 'payment_reference', 'payment_method'] as $field) {
                if (! array_key_exists($field, $values) || $values[$field] === null || $values[$field] === '') {
                    continue;
                }
                $before = $field === 'amount_paid' ? number_format((float) $locked->amount_paid, 2, '.', '') : $locked->{$field};
                $after = $field === 'amount_paid' ? number_format((float) $values[$field], 2, '.', '') : trim((string) $values[$field]);
                if ($before !== $after) {
                    $old[$field] = $before;
                    $new[$field] = $after;
                }
            }

            if ($new === []) {
                throw new RegistrationException('These are the values already recorded. Nothing was changed.');
            }
            if (isset($new['amount_paid']) && (float) $new['amount_paid'] < (float) $locked->refunded_amount) {
                throw new RegistrationException('The amount cannot be less than the $'.number_format((float) $locked->refunded_amount, 2).' already refunded.');
            }

            $locked->forceFill($new);
            if (isset($new['amount_paid']) && $locked->payment_status !== Registration::PAYMENT_VERIFIED) {
                // A refund already paid back stays the same money; whether it was full or partial follows the new amount.
                $locked->payment_status = (float) $locked->refunded_amount < (float) $new['amount_paid'] ? Registration::PAYMENT_PARTIALLY_REFUNDED : Registration::PAYMENT_REFUNDED;
            }
            $locked->save();

            $correction = $locked->corrections()->create([
                'kind' => RegistrationCorrection::PAYMENT,
                'old' => $old,
                'new' => $new,
                'reason' => $reason,
                'corrected_by' => $actor->id,
            ]);

            return [$locked, $correction];
        });

        $registration->load('event');
        AuditLog::record('payment.corrected', 'Corrected the payment for '.$registration->reference_code.' ('.$registration->event->title.'): '.implode('; ', $correction->changes()).'. Reason: '.$reason,
            $actor, subject: $registration, old: $correction->old, new: $correction->new + ['reason' => $reason]);
        $registration->user->notify(new RegistrationRecordCorrected($registration, $correction));

        return $correction;
    }
}
