@extends('layouts.app')

@section('title', 'Users')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Administration</div>
            <h1>Users and roles</h1>
        </div>
        <a class="btn btn-primary" href="{{ route('admin.users.create') }}">New account</a>
    </div>

    <form class="toolbar" method="GET" data-clean-query action="{{ route('admin.users.index') }}" aria-label="Search and filter users">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name, email or company" aria-label="Search users">
        </div>
        @component('partials.filter-more', ['active' => count(array_filter(request()->only(['role']))), 'inline' => true])
            <select name="role" aria-label="Role">
                <option value="">All roles</option>
                @foreach (\App\Models\User::ROLES as $value => $label)
                    <option value="{{ $value }}" @selected(request('role') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="toolbar-actions">
                <button class="btn btn-dark btn-sm" type="submit">Filter</button>
                @if (request()->hasAny(['q', 'role']))
                    <a href="{{ route('admin.users.index') }}">Clear</a>
                @endif
            </div>
        @endcomponent
    </form>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Name</th><th>Role</th><th>Chapter</th><th>Company</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($users as $user)
                    <tr>
                        <td>
                            <strong>{{ $user->name }}</strong>
                            <div class="muted small">{{ $user->email }}</div>
                        </td>
                        <td><span class="badge">{{ $user->roleLabel() }}</span></td>
                        <td>{{ $user->chapter?->code ?? '-' }}</td>
                        <td>{{ $user->company ?? '-' }}</td>
                        <td class="right nowrap">
                            <a href="{{ route('admin.users.edit', $user) }}">Edit</a>
                            @unless ($user->is(auth()->user()))
                                ·
                                <form class="inline" method="POST" action="{{ route('admin.users.destroy', $user) }}"
                                      data-confirm="Delete this account and its registrations?">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                </form>
                            @endunless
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
