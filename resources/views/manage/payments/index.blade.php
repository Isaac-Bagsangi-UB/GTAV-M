@extends('layouts.app')

@section('title', 'Payments')
@section('noindex', '1')

@use('App\Models\Registration')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">{{ auth()->user()->isAdmin() ? 'All chapters' : auth()->user()->chapter?->name }}</div>
            <h1>Payments</h1>
            <p class="muted">Attendees pay by bank transfer or purchase order. Check each reference against your records, then verify it to issue the ticket, or reject it to release the seat.</p>
        </div>
    </div>

    <nav class="seg-tabs" aria-label="Payment lists">
        @foreach ($tabs as $value => $label)
            <a @class(['seg-tab', 'is-active' => $tab === $value]) href="{{ route('manage.payments.index', $value === 'pending' ? [] : ['tab' => $value]) }}" @if ($tab === $value) aria-current="page" @endif>
                {{ $label }}
                @if (isset($counts[$value]) && $counts[$value] > 0)<span class="seg-count">{{ number_format($counts[$value]) }}</span>@endif
            </a>
        @endforeach
    </nav>

    @if ($registrations->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'check', 'class' => 'icon-lg'])
            {{ match ($tab) { 'pending' => 'No payments are waiting. New ones appear here as attendees register.', 'refunds' => 'No refund requests are waiting.', default => 'No payment decisions yet.' } }}
        </div>
    @else
        <div class="table-wrap">
            <table class="table payments-table">
                <thead>
                    <tr>
                        <th>Attendee</th><th>Event</th><th>Payment</th><th class="num">Amount</th>
                        <th>{{ $tab === 'refunds' ? 'Requested' : ($tab === 'history' ? 'Status' : 'Submitted') }}</th>
                        <th><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($registrations as $registration)
                        <tr>
                            <td>
                                <strong>{{ $registration->user->name }}</strong>
                                <div class="muted small">{{ $registration->user->company ?? $registration->user->email }}</div>
                            </td>
                            <td>
                                <a class="table-link" href="{{ route('manage.events.show', $registration->event) }}">{{ $registration->event->title }}</a>
                                <div class="muted small">{{ $registration->event->chapter?->code }} · {{ $registration->event->starts_at->format('M j, Y') }}</div>
                            </td>
                            <td>
                                <span class="mono">{{ $registration->payment_reference ?? '-' }}</span>
                                <div class="muted small">{{ $registration->paymentMethodLabel() ?? 'No method recorded' }} · ticket <span class="mono">{{ $registration->reference_code }}</span></div>
                            </td>
                            <td class="num">${{ number_format((float) ($tab === 'refunds' ? $registration->refund_amount : $registration->amount_paid), 2) }}</td>
                            <td class="small">
                                @if ($tab === 'refunds')
                                    <span class="nowrap">{{ $registration->refund_requested_at->format('M j, g:i A') }}</span>
                                    <div class="muted">{{ Str::limit($registration->refund_reason, 90) }}</div>
                                    @if ($registration->event->status === 'cancelled')<div><span class="badge badge-cancelled">Event cancelled</span></div>@endif
                                @elseif ($tab === 'history')
                                    <span @class(['badge', 'signal-badge-'.$registration->transactionState()])>{{ $registration->refund_status ? Registration::REFUND_STATUSES[$registration->refund_status] : $registration->paymentLabel() }}</span>
                                    <div class="muted">{{ ($registration->refundProcessor ?? $registration->verifier ?? $registration->rejecter)?->name }} · {{ $registration->updated_at->diffForHumans() }}</div>
                                @else
                                    <span class="nowrap" title="{{ $registration->updated_at->format('M j, Y g:i A') }}">{{ $registration->updated_at->diffForHumans() }}</span>
                                @endif
                            </td>
                            <td class="right">
                                @if ($tab === 'pending')
                                    <div class="row-actions">
                                        <form method="POST" action="{{ route('manage.payments.verify', $registration) }}"
                                              data-confirm="Verify {{ $registration->user->name }}'s payment of ${{ number_format((float) $registration->amount_paid, 2) }} (ref. {{ $registration->payment_reference }})? Their ticket is issued at once." data-confirm-action="Verify payment">
                                            @csrf
                                            <button class="btn btn-primary btn-sm" type="submit">@include('partials.icon', ['name' => 'check'])Verify</button>
                                        </form>
                                        <details class="row-reject">
                                            <summary class="btn btn-ghost btn-sm">Reject</summary>
                                            <form method="POST" action="{{ route('manage.payments.reject', $registration) }}" class="row-reject-form">
                                                @csrf
                                                <label for="reject-{{ $registration->id }}">Reason (the attendee sees this)</label>
                                                <textarea id="reject-{{ $registration->id }}" name="reason" rows="2" maxlength="500" minlength="5" required></textarea>
                                                <button class="btn btn-danger btn-sm" type="submit">Reject payment</button>
                                            </form>
                                        </details>
                                    </div>
                                @elseif ($tab === 'refunds')
                                    <div class="row-actions">
                                        <form method="POST" action="{{ route('manage.payments.refund', $registration) }}"
                                              data-confirm="Record ${{ number_format((float) $registration->refund_amount, 2) }} as refunded to {{ $registration->user->name }}? Do this once the money has been sent back." data-confirm-action="Mark refunded">
                                            @csrf
                                            <input type="hidden" name="decision" value="approve">
                                            <button class="btn btn-primary btn-sm" type="submit">Mark refunded</button>
                                        </form>
                                        <details class="row-reject">
                                            <summary class="btn btn-ghost btn-sm">Decline</summary>
                                            <form method="POST" action="{{ route('manage.payments.refund', $registration) }}" class="row-reject-form">
                                                @csrf
                                                <input type="hidden" name="decision" value="decline">
                                                <label for="decline-{{ $registration->id }}">Reason (the attendee sees this)</label>
                                                <textarea id="decline-{{ $registration->id }}" name="note" rows="2" maxlength="500" required></textarea>
                                                <button class="btn btn-danger btn-sm" type="submit">Decline refund</button>
                                            </form>
                                        </details>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $registrations->links() }}
    @endif
@endsection
