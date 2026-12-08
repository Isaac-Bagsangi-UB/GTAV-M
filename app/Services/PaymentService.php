<?php

namespace App\Services;

use App\Exceptions\RegistrationException;
use App\Models\AuditLog;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\PaymentRejected;
use App\Notifications\RefundProcessed;
use App\Notifications\RefundRequested;
use App\Notifications\RegistrationConfirmed;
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

    /** An administrator pays the refund back, or declines it with a note. */
    public function processRefund(Registration $registration, User $actor, bool $approve, ?string $note = null): Registration
    {
        $registration = DB::transaction(function () use ($registration, $actor, $approve, $note) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if ($locked->refund_status !== Registration::REFUND_REQUESTED) {
                throw new RegistrationException('This refund was already processed. Nothing was changed.');
            }

            $locked->forceFill([
                'refund_status' => $approve ? Registration::REFUND_REFUNDED : Registration::REFUND_DECLINED,
                'refunded_at' => $approve ? now() : null,
                'refund_processed_by' => $actor->id,
                'refund_note' => $note,
            ]);

            if ($approve) {
                // The money is returned, so the ticket is void and no longer counts as revenue.
                $locked->forceFill([
                    'payment_status' => Registration::PAYMENT_REFUNDED,
                    'status' => Registration::CANCELLED,
                    'cancelled_at' => $locked->cancelled_at ?? now(),
                ]);
            }
            $locked->save();

            return $locked;
        });

        $registration->load(['user', 'event']);
        AuditLog::record($approve ? 'refund.processed' : 'refund.declined',
            ($approve ? 'Refunded $'.number_format((float) $registration->refund_amount, 2).' for ' : 'Declined the refund for ').$registration->reference_code.($note ? ': '.$note : ''),
            $actor, subject: $registration, old: ['refund' => 'Requested'], new: array_filter(['refund' => $approve ? 'Refunded' : 'Declined', 'note' => $note]));
        $registration->user->notify(new RefundProcessed($registration));

        return $registration;
    }
}
