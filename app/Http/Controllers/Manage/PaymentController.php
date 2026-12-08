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
 * Payments awaiting verification, and refund requests.
 * Chapter managers see and verify the payments of their own chapter's events; administrators see every chapter
 * and are the only ones who process refunds.
 */
class PaymentController extends Controller
{
    /** @var array<string, string> */
    public const TABS = [
        'pending' => 'Awaiting verification',
        'refunds' => 'Refund requests',
        'history' => 'Recent decisions',
    ];

    public function index(Request $request): View
    {
        $user = $request->user();
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'pending';
        if ($tab === 'refunds' && ! $user->isAdmin()) {
            $tab = 'pending';
        }

        $scoped = fn (): Builder => Registration::query()
            ->when(! $user->isAdmin(), fn (Builder $q) => $q->whereHas('event', fn (Builder $e) => $e->where('chapter_id', $user->chapter_id)));

        $query = match ($tab) {
            'pending' => $scoped()->where('status', Registration::PENDING)->oldest(),
            'refunds' => $scoped()->where('refund_status', Registration::REFUND_REQUESTED)->oldest('refund_requested_at'),
            'history' => $scoped()->where(fn (Builder $q) => $q->whereNotNull('verified_by')->orWhereNotNull('rejected_by')->orWhereNotNull('refund_processed_by'))
                ->latest('updated_at'),
        };

        return view('manage.payments.index', [
            'tab' => $tab,
            'tabs' => $user->isAdmin() ? self::TABS : array_diff_key(self::TABS, ['refunds' => true]),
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
        ], [
            'note.required_if' => 'Say why the refund was declined; the attendee sees this.',
        ]);
        $approve = $data['decision'] === 'approve';

        return $this->attempt(fn () => $payments->processRefund($registration, $request->user(), $approve, $data['note'] ?? null),
            $approve ? 'Refund recorded as paid back to '.$registration->user->name.'.' : 'Refund declined. '.$registration->user->name.' was told why.');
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
