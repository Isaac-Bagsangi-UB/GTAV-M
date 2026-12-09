@extends('layouts.app')

@section('title', 'Invitations')
@section('noindex', '1')

@use('App\Models\AccountInvitation')

@section('content')
    @include('admin.users.partials.header')

    <p class="muted um-intro">An invitation is not an account. The account is created only when the person opens the emailed link and chooses a password. Links work once and expire after {{ intdiv((int) config('auth.invitations.expire'), 60) }} hours.</p>

    <form class="toolbar" method="GET" data-clean-query action="{{ route('admin.invitations.index') }}" aria-label="Search and filter invitations">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or email" aria-label="Search invitations by name or email">
        </div>
        @component('partials.filter-more', ['active' => count(array_filter(request()->only(['status', 'role']))), 'inline' => true])
            <select name="status" aria-label="Invitation status">
                <option value="">Any status</option>
                @foreach (AccountInvitation::STATUSES as $value => $label)
                    <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="role" aria-label="Role">
                <option value="">All roles</option>
                @foreach (\App\Models\User::ROLES as $value => $label)
                    <option value="{{ $value }}" @selected(request('role') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="toolbar-actions">
                <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'filter'])Filter</button>
                @if (request()->hasAny(['q', 'status', 'role']))
                    <a class="btn btn-ghost btn-sm" href="{{ route('admin.invitations.index') }}">Clear filters</a>
                @endif
            </div>
        @endcomponent
    </form>

    @if ($invitations->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'mail', 'class' => 'icon-lg'])
            No invitations match. Use “Invite user” to send one.
        </div>
    @else
        <div class="table-wrap">
            <table class="table um-table">
                <thead><tr><th>Invited person</th><th>Role</th><th>Chapter</th><th>Invitation status</th><th>Sent</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    @foreach ($invitations as $invitation)
                        <tr>
                            <td class="um-user">
                                <a class="um-user-name" href="{{ route('admin.invitations.show', $invitation) }}">{{ $invitation->name }}</a>
                                <div class="um-user-meta"><span>{{ $invitation->email }}</span></div>
                            </td>
                            <td data-label="Role">{{ $invitation->roleLabel() }}</td>
                            <td data-label="Chapter">{{ $invitation->chapter?->name ?? '—' }}</td>
                            <td data-label="Invitation status">
                                <span class="badge um-invite um-invite-{{ $invitation->currentStatus() }}">{{ $invitation->statusLabel() }}</span>
                                @if ($invitation->awaitingDelivery())
                                    <div class="muted small">Email not sent yet</div>
                                @elseif ($invitation->isPending())
                                    <div class="muted small">Expires {{ $invitation->expires_at->diffForHumans() }}</div>
                                @elseif ($invitation->currentStatus() === AccountInvitation::ACCEPTED && $invitation->user)
                                    <div class="muted small"><a href="{{ route('admin.users.show', $invitation->user) }}">Account #{{ $invitation->user->id }}</a></div>
                                @endif
                            </td>
                            <td data-label="Sent"><span class="nowrap" title="{{ $invitation->last_sent_at?->format('M j, Y g:i A') }}">{{ $invitation->last_sent_at?->format('M j, Y') ?? '—' }}</span>
                                @if ($invitation->sent_count > 1)<div class="muted small">{{ $invitation->sent_count }} times</div>@endif
                                <div class="muted small">by {{ $invitation->inviter?->name ?? '—' }}</div></td>
                            <td class="right">
                                <div class="row-actions um-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.invitations.show', $invitation) }}" aria-label="View the invitation to {{ $invitation->email }}">View</a>
                                    @include('admin.invitations.partials.actions', ['mode' => 'menu'])
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $invitations->links() }}
    @endif
@endsection
