<?php

namespace App\Services;

use App\Events\EventSeatsChanged;
use App\Exceptions\RegistrationException;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationCorrection;
use App\Models\User;
use App\Notifications\PaymentAwaitingVerification;
use App\Notifications\PaymentSubmitted;
use App\Notifications\RegistrationCancelled;
use App\Notifications\RegistrationConfirmed;
use App\Support\Realtime;
use App\Support\Recipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * The single place where someone gets registered for an event.
 * Used by both the website and the REST API so the rules never drift apart.
 *
 * Free events confirm at once. A paid event needs how the attendee paid and their payment reference; the
 * registration then waits as "pending", holding a seat, until the payment is verified (see PaymentService).
 */
class RegistrationService
{
    public function __construct(private EventLifecycle $lifecycle) {}

    /**
     * @param  array{payment_method?: string|null, payment_reference?: string|null}  $payment
     */
    public function register(User $user, Event $event, array $payment = []): Registration
    {
        // Note the stage first (quietly), so a change caused by this registration is logged afterwards.
        $this->lifecycle->syncPhase($event, log: false);

        $registration = DB::transaction(function () use ($user, $event, $payment) {
            // Lock the event row so two people cannot take the last seat at the same moment.
            $event = Event::whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            $existing = Registration::where('user_id', $user->id)->where('event_id', $event->id)->first();
            if ($existing && $existing->isConfirmed()) {
                throw new RegistrationException('You are already registered for this event.');
            }
            if ($existing && $existing->isPending()) {
                throw new RegistrationException('Your payment for this event is already awaiting verification (reference '.$existing->reference_code.'). You do not need to pay again.');
            }

            $message = match ($event->registrationState()) {
                'open' => null,
                'not_open' => 'Registration opens on '.$event->registration_opens_at->format('M j, Y g:i A').'.',
                'closed' => $event->closedReason(),
                'full' => 'This event has reached its maximum capacity of '.number_format($event->capacity).'.',
                'ended' => 'This event has already ended.',
                default => 'This event is not open for registration.',
            };
            if ($message) {
                throw new RegistrationException($message);
            }

            $paid = (float) $event->ticket_price > 0;
            if ($paid && (blank($payment['payment_method'] ?? null) || blank($payment['payment_reference'] ?? null))) {
                throw new RegistrationException('Choose how you paid and enter your payment reference.');
            }

            $fields = [
                'status' => $paid ? Registration::PENDING : Registration::CONFIRMED,
                'amount_paid' => $event->ticket_price,
                'payment_status' => $paid ? Registration::PAYMENT_PENDING : Registration::PAYMENT_NOT_REQUIRED,
                'payment_method' => $paid ? $payment['payment_method'] : null,
                'payment_reference' => $paid ? trim((string) $payment['payment_reference']) : null,
                'paid_at' => null,
                'qr_token' => self::newToken(),
                'checked_in_at' => null,
                'cancelled_at' => null,
            ];

            // A person who cancelled earlier gets the same record re-activated with a fresh QR code.
            if ($existing) {
                // Money received on the earlier booking is about to be replaced: keep what was paid and refunded in
                // the correction history so the financial trail survives.
                if ($existing->isCollected()) {
                    $existing->corrections()->create([
                        'kind' => RegistrationCorrection::PAYMENT,
                        'old' => array_map(fn ($value) => $value === null ? null : (string) $value, $existing->only([
                            'amount_paid', 'refunded_amount', 'payment_status', 'payment_method', 'payment_reference', 'paid_at', 'refunded_at',
                        ])),
                        'new' => ['amount_paid' => number_format((float) $fields['amount_paid'], 2, '.', ''), 'payment_status' => $fields['payment_status']],
                        'reason' => 'Registered again after cancelling: the earlier payment record was replaced by the new booking.',
                        'corrected_by' => $user->id,
                    ]);
                }
                $existing->forceFill($fields + [
                    'rejected_at' => null, 'rejected_by' => null, 'rejection_reason' => null, 'verified_by' => null,
                    'refund_status' => null, 'refund_reason' => null, 'refund_requested_at' => null, 'refund_amount' => null,
                    'refunded_amount' => 0, 'refunded_at' => null, 'refund_processed_by' => null, 'refund_note' => null,
                ])->save();

                return $existing;
            }

            return Registration::create($fields + [
                'user_id' => $user->id,
                'event_id' => $event->id,
                'reference_code' => self::newReference(),
            ]);
        });

        AuditLog::record('registration.created', $user->email.' registered for "'.$event->title.'" ('.$registration->reference_code.')'
            .($registration->isPending() ? ', payment awaiting verification' : ''), $user, subject: $registration);

        $registration->setRelation('event', $event);
        if ($registration->isPending()) {
            $user->notify(new PaymentSubmitted($registration));
            Notification::send(Recipients::paymentReviewers($event), new PaymentAwaitingVerification($registration));
        } else {
            $user->notify(new RegistrationConfirmed($registration));
        }

        // The last seat closes registration on its own; record that moment in the event's history.
        $fresh = $event->fresh();
        $this->lifecycle->syncPhase($fresh);
        $this->lifecycle->announceMilestones($fresh);
        Realtime::broadcast(new EventSeatsChanged($fresh));

        return $registration;
    }

    public function cancel(Registration $registration): void
    {
        if (! $registration->canCancel()) {
            throw new RegistrationException('This registration can no longer be cancelled.');
        }

        $from = $registration->status;
        $changes = ['status' => Registration::CANCELLED, 'cancelled_at' => now()];
        if ($from === Registration::PENDING) {
            // Nothing was verified, so there is nothing to refund: the payment check simply stops.
            $changes['payment_status'] = Registration::PAYMENT_FAILED;
            $changes['rejection_reason'] = 'Cancelled by the attendee before the payment was verified.';
        }
        $registration->forceFill($changes)->save();

        AuditLog::record(
            'registration.cancelled',
            'Registration '.$registration->reference_code.' for "'.$registration->event->title.'" cancelled',
            subject: $registration,
            old: ['status' => $from],
            new: ['status' => Registration::CANCELLED],
        );

        $registration->user->notify(new RegistrationCancelled($registration));

        $event = $registration->event->fresh();
        $this->lifecycle->syncPhase($event);
        Realtime::broadcast(new EventSeatsChanged($event));
    }

    public static function newReference(): string
    {
        do {
            $code = 'EX-'.strtoupper(Str::random(8));
        } while (Registration::where('reference_code', $code)->exists());

        return $code;
    }

    public static function newToken(): string
    {
        return Str::random(48);
    }
}
