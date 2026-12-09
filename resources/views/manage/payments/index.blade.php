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

    @if ($tab === 'received')
        <form class="payments-search" method="GET" action="{{ route('manage.payments.index') }}" role="search">
            <input type="hidden" name="tab" value="received">
            <label class="sr-only" for="payments-q">Find a payment</label>
            <input id="payments-q" type="search" name="q" value="{{ $search }}" placeholder="Ticket or payment reference" maxlength="120">
            <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'search'])Search</button>
            @if ($search !== '')<a class="btn btn-ghost btn-sm" href="{{ route('manage.payments.index', ['tab' => 'received']) }}">Clear</a>@endif
        </form>
    @endif

    @if ($registrations->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'check', 'class' => 'icon-lg'])
            {{ match ($tab) { 'pending' => 'No payments are waiting. New ones appear here as attendees register.', 'refunds' => 'No refund requests are waiting.', 'received' => $search !== '' ? 'No received payment matches "'.$search.'".' : 'No payments have been received yet.', default => 'No payment decisions yet.' } }}
        </div>
    @else
        <div class="table-wrap">
            <table class="table payments-table">
                <thead>
                    <tr>
                        <th>Attendee</th><th>Event</th><th>Payment</th><th class="num">Amount</th>
                        <th>{{ match ($tab) { 'refunds' => 'Requested', 'history', 'received' => 'Status', default => 'Submitted' } }}</th>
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
                                @if ($tab === 'received' && $registration->corrections->isNotEmpty())
                                    <details class="correction-history">
                                        <summary>Corrected {{ $registration->corrections->count() }} {{ Str::plural('time', $registration->corrections->count()) }}</summary>
                                        <ol>
                                            @foreach ($registration->corrections as $correction)
                                                <li>
                                                    <strong>{{ implode('; ', $correction->changes()) }}</strong>
                                                    <div class="muted">{{ $correction->reason }}</div>
                                                    <div class="muted">{{ $correction->corrector?->name ?? 'Former user' }} · {{ $correction->created_at->format('M j, Y g:i A') }}</div>
                                                </li>
                                            @endforeach
                                        </ol>
                                    </details>
                                @endif
                            </td>
                            <td class="num">
                                ${{ number_format((float) ($tab === 'refunds' ? $registration->refund_amount : $registration->amount_paid), 2) }}
                                @if ((float) $registration->refunded_amount > 0)
                                    <div class="muted small nowrap">${{ number_format((float) $registration->refunded_amount, 2) }} refunded</div>
                                @endif
                            </td>
                            <td class="small">
                                @if ($tab === 'refunds')
                                    <span class="nowrap">{{ $registration->refund_requested_at->format('M j, g:i A') }}</span>
                                    <div class="muted">{{ Str::limit($registration->refund_reason, 90) }}</div>
                                    @if ($registration->event->status === 'cancelled')<div><span class="badge badge-cancelled">Event cancelled</span></div>@endif
                                @elseif ($tab === 'received')
                                    <span @class(['badge', 'signal-badge-'.($registration->payment_status === Registration::PAYMENT_VERIFIED ? 'successful' : 'cancelled')])>{{ $registration->paymentLabel() }}</span>
                                    <div class="muted">{{ $registration->paid_at?->format('M j, Y') }}</div>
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
                                        <details class="row-reject" @if ($errors->has('amount') && old('refund_for') == $registration->id) open @endif>
                                            <summary class="btn btn-primary btn-sm">Mark refunded</summary>
                                            <form method="POST" action="{{ route('manage.payments.refund', $registration) }}" class="row-reject-form"
                                                  data-confirm="Record this refund to {{ $registration->user->name }}? Do this once the money has been sent back." data-confirm-action="Record refund">
                                                @csrf
                                                <input type="hidden" name="decision" value="approve">
                                                <input type="hidden" name="refund_for" value="{{ $registration->id }}">
                                                <label for="refund-amount-{{ $registration->id }}">Amount paid back ($)</label>
                                                <input id="refund-amount-{{ $registration->id }}" type="number" name="amount" step="0.01" min="0.01" max="{{ $registration->refund_amount }}"
                                                       value="{{ old('refund_for') == $registration->id ? old('amount') : $registration->refund_amount }}" required>
                                                <div class="hint">Up to ${{ number_format((float) $registration->refund_amount, 2) }}. Enter less to keep part of the payment, such as a cancellation fee.</div>
                                                @if (old('refund_for') == $registration->id) @error('amount') <div class="error">{{ $message }}</div> @enderror @endif
                                                <label for="refund-note-{{ $registration->id }}">Note for the attendee (optional)</label>
                                                <textarea id="refund-note-{{ $registration->id }}" name="note" rows="2" maxlength="500"></textarea>
                                                <button class="btn btn-primary btn-sm" type="submit">Record refund</button>
                                            </form>
                                        </details>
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
                                @elseif ($tab === 'received')
                                    @php($bag = $errors->getBag('correction'.$registration->id))
                                    <details class="row-reject" @if ($bag->any()) open @endif>
                                        <summary class="btn btn-sm">Correct…</summary>
                                        <form method="POST" action="{{ route('manage.payments.correct', $registration) }}" class="row-reject-form"
                                              data-confirm="Save this correction to {{ $registration->reference_code }}? The current values are kept in its history." data-confirm-action="Save correction">
                                            @csrf
                                            <label for="correct-amount-{{ $registration->id }}">Amount received ($)</label>
                                            <input id="correct-amount-{{ $registration->id }}" type="number" name="amount_paid" step="0.01" min="0" value="{{ $bag->any() ? old('amount_paid') : $registration->amount_paid }}">
                                            @if ($bag->has('amount_paid'))<div class="error">{{ $bag->first('amount_paid') }}</div>@endif
                                            <label for="correct-method-{{ $registration->id }}">Method</label>
                                            <select id="correct-method-{{ $registration->id }}" name="payment_method">
                                                @foreach (Registration::PAYMENT_METHODS as $value => $label)
                                                    <option value="{{ $value }}" @selected(($bag->any() ? old('payment_method') : $registration->payment_method) === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            <label for="correct-reference-{{ $registration->id }}">Payment reference</label>
                                            <input id="correct-reference-{{ $registration->id }}" type="text" name="payment_reference" maxlength="120" value="{{ $bag->any() ? old('payment_reference') : $registration->payment_reference }}">
                                            @if ($bag->has('payment_reference'))<div class="error">{{ $bag->first('payment_reference') }}</div>@endif
                                            <label for="correct-reason-{{ $registration->id }}">Reason (kept with the record)</label>
                                            <textarea id="correct-reason-{{ $registration->id }}" name="reason" rows="2" minlength="5" maxlength="500" required>{{ $bag->any() ? old('reason') : '' }}</textarea>
                                            @if ($bag->has('reason'))<div class="error">{{ $bag->first('reason') }}</div>@endif
                                            <button class="btn btn-primary btn-sm" type="submit">Save correction</button>
                                        </form>
                                    </details>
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
