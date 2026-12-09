@extends('layouts.app')

@section('title', $user->name)
@section('noindex', '1')

@section('content')
    @php
        $isSelf = $user->is(auth()->user());
        $openInvitation = $invitations->first(fn ($invitation) => $invitation->canBeResent());
    @endphp
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Users' => route('admin.users.index'), $user->name => null]])
            <h1>{{ $user->name }}</h1>
            <p class="muted um-identity"><span class="um-id">#{{ $user->id }}</span> {{ $user->email }} · {{ $user->roleLabel() }}{{ $user->chapter ? ' · '.$user->chapter->name : '' }}</p>
            @include('admin.users.partials.status-badge')
        </div>
        <div class="row-actions">
            @include('admin.users.partials.status-actions')
        </div>
    </div>

    @include('admin.users.partials.action-errors')
    @if ($user->status_reason && ! $user->isActive())
        <div class="flash flash-error" role="status"><strong>{{ $user->statusLabel() }}:</strong> {{ $user->status_reason }}</div>
    @endif
    @if ($duplicates->where('classification', 'possible')->isNotEmpty())
        <div class="flash um-flag" role="status">
            @include('partials.icon', ['name' => 'alert'])
            This account may be a duplicate. <a href="#um-duplicates">See why</a>.
        </div>
    @endif

    <div class="ua-layout">
        <div class="ua-main">
            <section class="card ua-card" aria-labelledby="um-details">
                <header class="ua-card-head">
                    <h2 id="um-details">@include('partials.icon', ['name' => 'user'])Account</h2>
                    <span class="ua-lock">@include('partials.icon', ['name' => 'shield'])Personal details are managed by {{ $isSelf ? 'you' : $user->first_name }}</span>
                </header>
                <dl class="ua-details">
                    <div><dt>User ID</dt><dd>#{{ $user->id }}</dd></div>
                    <div><dt>Email</dt><dd>{{ $user->email }}</dd></div>
                    <div><dt>Email verified</dt><dd>{{ $user->email_verified_at ? $user->email_verified_at->format('M j, Y') : 'Not yet' }}</dd></div>
                    <div><dt>Role</dt><dd>{{ $user->roleLabel() }}</dd></div>
                    <div><dt>Chapter</dt><dd>{{ $user->chapter?->name ?? '—' }}</dd></div>
                    <div><dt>Company</dt><dd>{{ $user->company ?: '—' }}</dd></div>
                    <div><dt>Phone</dt><dd>{{ $user->phone ?: '—' }}</dd></div>
                    <div><dt>Created</dt><dd>{{ $user->created_at?->format('M j, Y') ?? '—' }}{{ $user->inviter ? ', invited by '.$user->inviter->name : '' }}</dd></div>
                    <div><dt>Last sign-in</dt><dd>{{ $lastSignIn ? \Illuminate\Support\Carbon::parse($lastSignIn)->diffForHumans() : 'Never' }}</dd></div>
                </dl>
            </section>

            @if ($duplicates->isNotEmpty())
                <section class="card ua-card" id="um-duplicates" aria-labelledby="um-dup-title">
                    <header class="ua-card-head"><h2 id="um-dup-title">@include('partials.icon', ['name' => 'users'])Possible duplicates</h2></header>
                    @foreach ($duplicates as $pair)
                        @php($other = $pair['first']->is($user) ? $pair['second'] : $pair['first'])
                        <div class="um-dup-row">
                            <div>
                                <strong>{{ $other->name }}</strong> <span class="um-id">#{{ $other->id }}</span> · {{ $other->email }}
                                <ul class="um-reasons">@foreach ($pair['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
                            </div>
                            <div class="row-actions">
                                <span class="badge um-class um-class-{{ $pair['classification'] }}">{{ \App\Support\DuplicateAccounts::CLASSIFICATIONS[$pair['classification']] }}</span>
                                <a class="btn btn-sm" href="{{ route('admin.users.duplicates.compare', [$pair['first'], $pair['second']]) }}">Compare</a>
                            </div>
                        </div>
                    @endforeach
                </section>
            @endif

            <section class="card ua-card" aria-labelledby="um-history">
                <header class="ua-card-head"><h2 id="um-history">@include('partials.icon', ['name' => 'clock'])Account history</h2>
                    <a class="small" href="{{ route('admin.audit-log', ['q' => $user->email]) }}">Full audit log</a></header>
                @if ($history->isEmpty())
                    <p class="muted small">Nothing recorded yet.</p>
                @else
                    <ol class="um-history">
                        @foreach ($history as $entry)
                            <li>
                                <span class="um-history-when" title="{{ $entry->created_at->format('M j, Y g:i A') }}">{{ $entry->created_at->format('M j, Y') }}</span>
                                <span><strong>{{ \App\Models\AuditLog::ACTIONS[$entry->action] ?? $entry->action }}</strong> · {{ $entry->description }}
                                    <span class="muted small">by {{ $entry->user?->name ?? 'the system' }}</span></span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        </div>

        <aside class="ua-side">
            <section class="card ua-card" aria-labelledby="um-footprint">
                <header class="ua-card-head"><h2 id="um-footprint">@include('partials.icon', ['name' => 'layers'])Records kept</h2></header>
                <p class="muted small">Everything linked to this account. None of it is removed by suspending or deactivating.</p>
                <dl class="um-footprint">
                    @foreach ($footprint as $label => $count)
                        <div @class(['is-zero' => $count === 0])><dt>{{ $label }}</dt><dd>{{ number_format($count) }}</dd></div>
                    @endforeach
                </dl>
            </section>

            <section class="card ua-card" aria-labelledby="um-access">
                <header class="ua-card-head"><h2 id="um-access">@include('partials.icon', ['name' => 'mail'])Sign-in help</h2></header>
                @if ($user->accountStatus() === \App\Models\User::STATUS_PENDING)
                    <p class="muted small">{{ $user->first_name }} has not set a password yet.</p>
                    @if ($openInvitation)
                        <a class="btn btn-sm" href="{{ route('admin.invitations.show', $openInvitation) }}">Open the invitation</a>
                    @endif
                @elseif ($user->isActive() && ! $isSelf)
                    <p class="muted small">Locked out? Send the same single-use link as "Forgot password". It expires after 60 minutes.</p>
                    <form method="POST" action="{{ route('admin.users.password-reset', $user) }}">
                        @csrf
                        <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'mail'])Send reset link</button>
                    </form>
                @else
                    <p class="muted small">{{ $isSelf ? 'Change your password from your profile.' : 'Reactivate the account before sending a reset link.' }}</p>
                @endif
            </section>

            @if ($invitations->isNotEmpty())
                <section class="card ua-card" aria-labelledby="um-invites">
                    <header class="ua-card-head"><h2 id="um-invites">@include('partials.icon', ['name' => 'mail'])Invitations</h2></header>
                    <ul class="um-mini-list">
                        @foreach ($invitations as $invitation)
                            <li><a href="{{ route('admin.invitations.show', $invitation) }}">{{ $invitation->created_at->format('M j, Y') }}</a>
                                <span class="badge um-invite um-invite-{{ $invitation->currentStatus() }}">{{ $invitation->statusLabel() }}</span></li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </aside>
    </div>
@endsection
