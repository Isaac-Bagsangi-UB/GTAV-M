@extends('layouts.app')

@section('title', 'Invitation')
@section('noindex', '1')

@use('App\Models\AccountInvitation')

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Users' => route('admin.users.index'), 'Invitations' => route('admin.invitations.index'), $invitation->email => null]])
            <h1>Invitation for {{ $invitation->name }}</h1>
            <p class="muted um-identity">{{ $invitation->email }} · {{ $invitation->roleLabel() }}{{ $invitation->chapter ? ' · '.$invitation->chapter->name : '' }}</p>
            <span class="badge um-invite um-invite-{{ $invitation->currentStatus() }}">{{ $invitation->statusLabel() }}</span>
        </div>
        <div class="row-actions">@include('admin.invitations.partials.actions')</div>
    </div>

    @include('admin.users.partials.action-errors')
    @if ($invitation->awaitingDelivery())
        <div class="flash flash-error" role="status">The email could not be sent, so there is no working link yet. Check the mail settings, then use Resend.</div>
    @endif
    @if ($existingAccount && $existingAccount->id !== $invitation->user_id && $invitation->canBeResent())
        <div class="flash flash-error" role="status">An account with this address already exists (<a href="{{ route('admin.users.show', $existingAccount) }}">#{{ $existingAccount->id }}</a>). This invitation cannot be resent; change the account's access instead.</div>
    @endif

    <div class="ua-layout">
        <div class="ua-main">
            <section class="card ua-card" aria-labelledby="inv-details">
                <header class="ua-card-head"><h2 id="inv-details">@include('partials.icon', ['name' => 'mail'])Invitation</h2></header>
                <dl class="ua-details">
                    <div><dt>Invited by</dt><dd>{{ $invitation->inviter?->name ?? '—' }}</dd></div>
                    <div><dt>First sent</dt><dd>{{ $invitation->created_at->format('M j, Y g:i A') }}</dd></div>
                    <div><dt>Last sent</dt><dd>{{ $invitation->last_sent_at?->format('M j, Y g:i A') ?? 'Not sent' }}{{ $invitation->sent_count > 1 ? ' ('.$invitation->sent_count.' times)' : '' }}</dd></div>
                    <div><dt>Link expires</dt><dd>{{ $invitation->expires_at ? $invitation->expires_at->format('M j, Y g:i A') : '—' }}</dd></div>
                    @if ($invitation->accepted_at)
                        <div><dt>Accepted</dt><dd>{{ $invitation->accepted_at->format('M j, Y g:i A') }}</dd></div>
                    @endif
                    @if ($invitation->user)
                        <div><dt>Account</dt><dd><a href="{{ route('admin.users.show', $invitation->user) }}">#{{ $invitation->user->id }} {{ $invitation->user->name }}</a> ({{ $invitation->user->statusLabel() }})</dd></div>
                    @endif
                    @if ($invitation->closed_at || $invitation->closed_reason)
                        <div><dt>{{ $invitation->currentStatus() === AccountInvitation::CANCELLED ? 'Cancelled' : 'Closed' }}</dt><dd>{{ $invitation->closed_at?->format('M j, Y') }}{{ $invitation->closer ? ' by '.$invitation->closer->name : '' }}{{ $invitation->closed_reason ? ': '.$invitation->closed_reason : '' }}</dd></div>
                    @endif
                </dl>
                <p class="hint">The link itself is never shown here or stored in readable form: only the person who received the email can use it.</p>
            </section>

            <section class="card ua-card" aria-labelledby="inv-history">
                <header class="ua-card-head"><h2 id="inv-history">@include('partials.icon', ['name' => 'clock'])History</h2></header>
                @if ($history->isEmpty())
                    <p class="muted small">Nothing recorded yet.</p>
                @else
                    <ol class="um-history">
                        @foreach ($history as $entry)
                            <li><span class="um-history-when" title="{{ $entry->created_at->format('M j, Y g:i A') }}">{{ $entry->created_at->format('M j, Y') }}</span>
                                <span><strong>{{ \App\Models\AuditLog::ACTIONS[$entry->action] ?? $entry->action }}</strong> <span class="muted small">by {{ $entry->user?->name ?? 'the system' }}</span>
                                    @if ($entry->new_values['reason'] ?? null)<span class="muted small">: {{ $entry->new_values['reason'] }}</span>@endif</span></li>
                        @endforeach
                    </ol>
                @endif
            </section>
        </div>

        <aside class="ua-side">
            <section class="card ua-card" aria-labelledby="inv-others">
                <header class="ua-card-head"><h2 id="inv-others">@include('partials.icon', ['name' => 'list'])Other invitations to this address</h2></header>
                @if ($otherInvitations->isEmpty())
                    <p class="muted small">None.</p>
                @else
                    <ul class="um-mini-list">
                        @foreach ($otherInvitations as $other)
                            <li><a href="{{ route('admin.invitations.show', $other) }}">{{ $other->created_at->format('M j, Y') }}</a>
                                <span class="badge um-invite um-invite-{{ $other->currentStatus() }}">{{ $other->statusLabel() }}</span></li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </aside>
    </div>
@endsection
