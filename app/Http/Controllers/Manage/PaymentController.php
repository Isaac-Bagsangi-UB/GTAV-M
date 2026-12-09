<?php

namespace App\Http\Controllers\Manage;

use App\Exceptions\RegistrationException;
use App\Http\Controllers\Controller;
use App\Models\Registration;
use App\Services\PaymentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Payments awaiting verification, refund requests, and received payments.
 * Chapter managers see and verify the payments of their own chapter's events; administrators see every chapter
 * and are the only ones who process refunds (in full or in part) and correct a received payment.
 */
class PaymentController extends Controller
{
    /** @var array<string, string> */
    public const TABS = [
        'pending' => 'Awaiting verification',
        'refunds' => 'Refund requests',
        'history' => 'Recent decisions',
        'received' => 'Received payments',
    ];

    /** Tabs only administrators see. */
    private const ADMIN_TABS = ['refunds', 'received'];

    public function index(Request $request): View
    {
        $user = $request->user();
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'pending';
        if (in_array($tab, self::ADMIN_TABS, true) && ! $user->isAdmin()) {
            $tab = 'pending';
        }

        $scoped = fn (): Builder => Registration::query()
            ->when(! $user->isAdmin(), fn (Builder $q) => $q->whereHas('event', fn (Builder $e) => $e->where('chapter_id', $user->chapter_id)));

        $query = match ($tab) {
            'pending' => $scoped()->where('status', Registration::PENDING)->oldest(),
            'refunds' => $scoped()->where('refund_status', Registration::REFUND_REQUESTED)->oldest('refund_requested_at'),
            'history' => $scoped()->where(fn (Builder $q) => $q->whereNotNull('verified_by')->orWhereNotNull('rejected_by')->orWhereNotNull('refund_processed_by'))
                ->latest('updated_at'),
            // Every payment that was received, searchable by ticket or payment reference, with its corrections.
            'received' => $scoped()->collected()
                ->when(trim((string) $request->query('q')), fn (Builder $q, string $term) => $q->where(fn (Builder $w) => $w
                    ->where('reference_code', 'like', '%'.$term.'%')->orWhere('payment_reference', 'like', '%'.$term.'%')))
                ->with('corrections.corrector')
                ->latest('paid_at'),
        };

        return view('manage.payments.index', [
            'tab' => $tab,
            'tabs' => $user->isAdmin() ? self::TABS : array_diff_key(self::TABS, array_flip(self::ADMIN_TABS)),
            'search' => trim((string) $request->query('q')),
            'registrations' => $query->with(['user', 'event.chapter', 'verifier', 'rejecter', 'refundProcessor'])->paginate(20)->withQueryString(),
            'counts' => [
                'pending' => $scoped()->where('status', Registration::PENDING)->count(),
                'refunds' => $user->isAdmin() ? $scoped()->where('refund_status', Registration::REFUND_REQUESTED)->count() : 0,
            ],
        ]);
    }

    public function verify(Request $request, Registration $registration, PaymentService $payments): RedirectResponse
    {
        Gate::authorize('verify-payment', $registration->event);

        return $this->attempt(fn () => $payments->verify($registration, $request->user()),
            'Payment verified. '.$registration->user->name.' now has a confirmed ticket ('.$registration->reference_code.').');
    }

    public function reject(Request $request, Registration $registration, PaymentService $payments): RedirectResponse
    {
        Gate::authorize('verify-payment', $registration->event);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], [
            'reason.required' => 'Say why the payment was not accepted; the attendee sees this.',
        ]);

        return $this->attempt(fn () => $payments->reject($registration, $request->user(), $data['reason']),
            'Payment rejected. The seat was released and '.$registration->user->name.' was told why.');
    }

    public function refund(Request $request, Registration $registration, PaymentService $payments): RedirectResponse
    {
        Gate::authorize('process-refund', $registration->event);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,decline'],
            'note' => ['nullable', 'string', 'max:500', 'required_if:decision,decline'],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:'.(float) $registration->refund_amount],
        ], [
            'note.required_if' => 'Say why the refund was declined; the attendee sees this.',
            'amount.max' => 'The refund can be at most the $'.number_format((float) $registration->refund_amount, 2).' that was paid.',
            'amount.gt' => 'The refund must be more than $0.00.',
        ]);
        $approve = $data['decision'] === 'approve';
        $amount = $approve && isset($data['amount']) ? (float) $data['amount'] : null;

        return $this->attempt(fn () => $payments->processRefund($registration, $request->user(), $approve, $data['note'] ?? null, $amount),
            $approve ? 'Refund of $'.number_format($amount ?? (float) $registration->refund_amount, 2).' recorded as paid back to '.$registration->user->name.'.' : 'Refund declined. '.$registration->user->name.' was told why.');
    }

    /** An administrator corrects a received payment's amount, reference or method; the old values are kept. */
    public function correct(Request $request, Registration $registration, PaymentService $payments): RedirectResponse
    {
        Gate::authorize('correct-payment', $registration->event);
        $data = $request->validateWithBag('correction'.$registration->id, [
            'amount_paid' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'payment_method' => ['nullable', 'in:'.implode(',', array_keys(Registration::PAYMENT_METHODS))],
            'payment_reference' => ['nullable', ...array_slice(Registration::paymentRules()['payment_reference'], 1)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'reason.required' => 'Say why the payment is being corrected; it is kept with the record.',
        ]);

        return $this->attempt(fn () => $payments->correctPayment($registration, $request->user(), $data, $data['reason']),
            'Payment '.$registration->reference_code.' corrected. The previous values are kept in its history.');
    }

    private function attempt(callable $action, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (RegistrationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }
}
