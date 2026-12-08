@extends('layouts.app')

@section('title', 'Users')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Administration</div>
            <h1>Users and roles</h1>
            <p class="muted">You manage access: roles, chapters and whether an account can sign in. People keep their own names, contact details and passwords up to date from their profile.</p>
        </div>
        <a class="btn btn-primary has-fab" href="{{ route('admin.users.create') }}">@include('partials.icon', ['name' => 'plus'])New account</a>
    </div>
    @include('partials.fab', ['href' => route('admin.users.create'), 'label' => 'New account'])

    <form class="toolbar" method="GET" data-clean-query action="{{ route('admin.users.index') }}" aria-label="Search and filter users">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name, email or company" aria-label="Search users">
        </div>
        @component('partials.filter-more', ['active' => count(array_filter(request()->only(['role', 'status']))), 'inline' => true])
            <select name="role" aria-label="Role">
                <option value="">All roles</option>
                @foreach (\App\Models\User::ROLES as $value => $label)
                    <option value="{{ $value }}" @selected(request('role') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="status" aria-label="Status">
                <option value="">Any status</option>
                @foreach ($statuses as $value => $label)
                    <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="toolbar-actions">
                <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'filter'])Filter</button>
                @if (request()->hasAny(['q', 'role', 'status']))
                    <a class="btn btn-ghost btn-sm" href="{{ route('admin.users.index') }}">Clear</a>
                @endif
            </div>
        @endcomponent
    </form>

    <div class="table-wrap">
        <table class="table users-table">
            <thead>
                <tr><th>Name</th><th>Role</th><th>Chapter</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
                @forelse ($users as $user)
                    <tr @class(['is-deactivated' => ! $user->isActive()])>
                        <td>
                            <strong>{{ $user->name }}</strong>
                            <div class="muted small">{{ $user->email }}</div>
                            @if ($user->company)
                                <div class="muted small">{{ $user->company }}</div>
                            @endif
                        </td>
                        <td><span class="badge">{{ $user->roleLabel() }}</span></td>
                        <td>{{ $user->chapter?->code ?? '-' }}</td>
                        <td>
                            @if ($user->isActive())
                                <span class="badge badge-active">Active</span>
                            @else
                                <span class="badge badge-deactivated">Deactivated</span>
                                <div class="muted small">since {{ $user->deactivated_at->format('M j, Y') }}</div>
                            @endif
                        </td>
                        <td class="right nowrap">
                            <div class="users-actions row-actions">
                                <a class="btn btn-sm" href="{{ route('admin.users.edit', $user) }}" aria-label="Manage access for {{ $user->name }}">@include('partials.icon', ['name' => 'shield'])Manage</a>
                                @if ($user->is(auth()->user()))
                                    <span class="btn-icon-spacer" aria-hidden="true"></span>
                                @else
                                    @if ($user->isActive())
                                        <form class="inline" method="POST" action="{{ route('admin.users.deactivate', $user) }}"
                                              data-confirm="Deactivate {{ $user->name }}? They will be signed out and unable to sign in. Their registrations and history are kept, and you can reactivate them at any time." data-confirm-action="Deactivate">
                                            @csrf
                                            @method('PATCH')
                                            <button class="btn btn-sm btn-icon btn-danger" type="submit" aria-label="Deactivate {{ $user->name }}" data-tip="Deactivate">@include('partials.icon', ['name' => 'lock'])</button>
                                        </form>
                                    @else
                                        <form class="inline" method="POST" action="{{ route('admin.users.reactivate', $user) }}">
                                            @csrf
                                            @method('PATCH')
                                            <button class="btn btn-sm btn-icon btn-success" type="submit" aria-label="Reactivate {{ $user->name }}" data-tip="Reactivate">@include('partials.icon', ['name' => 'refresh'])</button>
                                        </form>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="muted">No accounts match.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $users->links() }}
@endsection
