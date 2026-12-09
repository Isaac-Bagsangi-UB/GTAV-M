@extends('layouts.app')

@section('title', $tab === 'deactivated' ? 'Deactivated accounts' : 'Users')
@section('noindex', '1')

@section('content')
    @include('admin.users.partials.header')

    @php
        $listRoute = $tab === 'deactivated' ? 'admin.users.deactivated' : 'admin.users.index';
        $filters = array_filter(request()->only(['role', 'chapter', 'status']));
    @endphp

    <form class="toolbar" method="GET" data-clean-query action="{{ route($listRoute) }}" aria-label="Search and filter accounts">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name, email or user ID" aria-label="Search by name, email or user ID">
        </div>
        @component('partials.filter-more', ['active' => count($filters), 'inline' => true])
            <select name="role" aria-label="Role">
                <option value="">All roles</option>
                @foreach (\App\Models\User::ROLES as $value => $label)
                    <option value="{{ $value }}" @selected(request('role') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="chapter" aria-label="Chapter">
                <option value="">All chapters</option>
                @foreach ($chapters as $chapter)
                    <option value="{{ $chapter->id }}" @selected((int) request('chapter') === $chapter->id)>{{ $chapter->name }}</option>
                @endforeach
            </select>
            @if ($statuses !== [])
                <select name="status" aria-label="Account status">
                    <option value="">Any status</option>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            @endif
            <div class="toolbar-actions">
                <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'filter'])Filter</button>
                @if (request()->hasAny(['q', 'role', 'chapter', 'status']))
                    <a class="btn btn-ghost btn-sm" href="{{ route($listRoute) }}">Clear filters</a>
                @endif
            </div>
        @endcomponent
    </form>

    <p class="muted small um-count" role="status">
        {{ number_format($users->total()) }} {{ Str::plural('account', $users->total()) }}{{ request()->hasAny(['q', 'role', 'chapter', 'status']) ? ' match these filters' : '' }}
    </p>

    @if ($users->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'users', 'class' => 'icon-lg'])
            {{ $tab === 'deactivated' ? 'No deactivated accounts match.' : 'No accounts match. Try another name, email or user ID, or clear the filters.' }}
        </div>
    @else
        <div class="table-wrap">
            <table class="table users-table um-table">
                <thead>
                    <tr><th>User</th><th>Role</th><th>Chapter</th><th>Account status</th><th>Created</th><th><span class="sr-only">Actions</span></th></tr>
                </thead>
                <tbody>
                    @foreach ($users as $user)
                        <tr @class(['is-deactivated' => $user->isDeactivated()])>
                            <td class="um-user">
                                <a class="um-user-name" href="{{ route('admin.users.show', $user) }}">{{ $user->name }}</a>
                                <div class="um-user-meta"><span class="um-id">#{{ $user->id }}</span><span>{{ $user->email }}</span></div>
                                @if ($user->is(auth()->user()))<span class="um-you">You</span>@endif
                            </td>
                            <td data-label="Role">{{ $user->roleLabel() }}</td>
                            <td data-label="Chapter">{{ $user->chapter?->name ?? '—' }}</td>
                            <td data-label="Account status">
                                @include('admin.users.partials.status-badge')
                                @if ($user->isActive() && ! $user->hasVerifiedEmail())
                                    <div class="muted small um-reason">Email not confirmed yet</div>
                                @endif
                                @if ($user->status_reason && ! $user->isActive())
                                    <div class="muted small um-reason" title="{{ $user->status_reason }}">{{ Str::limit($user->status_reason, 60) }}</div>
                                @endif
                            </td>
                            <td data-label="Created"><span class="nowrap" title="{{ $user->created_at?->format('M j, Y g:i A') }}">{{ $user->created_at?->format('M j, Y') ?? '—' }}</span></td>
                            <td class="right">
                                <div class="row-actions um-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.users.show', $user) }}" aria-label="View details for {{ $user->name }} (#{{ $user->id }})">View</a>
                                    @include('admin.users.partials.status-actions', ['mode' => 'menu'])
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $users->links() }}
    @endif
@endsection
