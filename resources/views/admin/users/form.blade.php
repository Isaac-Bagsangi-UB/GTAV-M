@extends('layouts.app')

@section('title', $user->exists ? 'Manage access' : 'New account')
@section('noindex', '1')

@php
    $isSelf = $user->exists && $user->is(auth()->user());
@endphp

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Users' => route('admin.users.index'), ($user->exists ? $user->name : 'New account') => null]])
            <h1>{{ $user->exists ? $user->name : 'New account' }}</h1>
            @if ($user->exists)
                @if ($user->isActive())
                    <span class="badge badge-active">Active</span>
                @else
                    <span class="badge badge-deactivated">Deactivated {{ $user->deactivated_at->format('M j, Y') }}</span>
                @endif
            @endif
        </div>
    </div>

    <div class="ua-layout">
        <div class="ua-main">
            @if ($user->exists)
                {{-- Personal details belong to the account holder: shown for reference, changed only from their own profile. --}}
                <section class="card ua-card" aria-labelledby="ua-details">
                    <header class="ua-card-head">
                        <h2 id="ua-details">@include('partials.icon', ['name' => 'user'])Account holder</h2>
                        <span class="ua-lock">@include('partials.icon', ['name' => 'shield'])Managed by {{ $isSelf ? 'you' : $user->first_name }}</span>
                    </header>
                    <dl class="ua-details">
                        <div><dt>Name</dt><dd>{{ $user->name }}</dd></div>
                        <div><dt>Email</dt><dd>{{ $user->email }}</dd></div>
                        <div><dt>Company</dt><dd>{{ $user->company ?: '-' }}</dd></div>
                        <div><dt>Job title</dt><dd>{{ $user->job_title ?: '-' }}</dd></div>
                        <div><dt>Phone</dt><dd>{{ $user->phone ?: '-' }}</dd></div>
                        <div><dt>Member since</dt><dd>{{ $user->created_at?->format('M j, Y') ?? '-' }}</dd></div>
                    </dl>
                    <p class="hint">
                        @if ($isSelf)
                            Change these from <a href="{{ route('profile.edit') }}">your profile</a>.
                        @else
                            Only {{ $user->first_name }} can change these, from their profile. This keeps contact details accurate and stops accounts being taken over by changing the email address.
                        @endif
                    </p>
                </section>
            @endif

            <form class="card ua-card" method="POST"
                  action="{{ $user->exists ? route('admin.users.update', $user) : route('admin.users.store') }}">
                @csrf
                @if ($user->exists)
                    @method('PUT')
                @endif

                @unless ($user->exists)
                    <header class="ua-card-head">
                        <h2>@include('partials.icon', ['name' => 'user'])Who is it for</h2>
                    </header>
                    <div class="field-row">
                        <div class="field">
                            <label for="first_name">First name</label>
                            <input id="first_name" name="first_name" value="{{ old('first_name') }}" required maxlength="120" autocomplete="off">
                            @error('first_name') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="last_name">Last name</label>
                            <input id="last_name" name="last_name" value="{{ old('last_name') }}" required maxlength="120" autocomplete="off">
                            @error('last_name') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </div>
                    <div class="field">
                        <label for="email">Email</label>
                        <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="off">
                        <div class="hint">They are emailed a link to set their own password. You never choose or see it.</div>
                        @error('email') <div class="error">{{ $message }}</div> @enderror
                    </div>
                @endunless

                <header class="ua-card-head">
                    <h2>@include('partials.icon', ['name' => 'shield'])Access</h2>
                </header>
                <div class="field-row">
                    <div class="field">
                        <label for="role">Role</label>
                        <select id="role" name="role" required>
                            @foreach (\App\Models\User::ROLES as $value => $label)
                                <option value="{{ $value }}" @selected(old('role', $user->role) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @if ($isSelf)
                            <div class="hint">You cannot remove your own administrator role.</div>
                        @endif
                        @error('role') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="chapter_id">Chapter</label>
                        <select id="chapter_id" name="chapter_id">
                            <option value="">No chapter</option>
                            @foreach ($chapters as $chapter)
                                <option value="{{ $chapter->id }}" @selected((int) old('chapter_id', $user->chapter_id) === $chapter->id)>{{ $chapter->name }}</option>
                            @endforeach
                        </select>
                        <div class="hint">Required for chapter managers and gate staff. It limits what they can see and scan.</div>
                        @error('chapter_id') <div class="error">{{ $message }}</div> @enderror
                    </div>
                </div>

                <div class="actions">
                    <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'check']){{ $user->exists ? 'Save access' : 'Create and send invite' }}</button>
                    <a class="btn btn-ghost" href="{{ route('admin.users.index') }}">Cancel</a>
                </div>
            </form>
        </div>

        @if ($user->exists && ! $isSelf)
            <aside class="ua-side">
                <section class="card ua-card" aria-labelledby="ua-password">
                    <header class="ua-card-head">
                        <h2 id="ua-password">@include('partials.icon', ['name' => 'mail'])Password</h2>
                    </header>
                    <p class="muted small">Locked out? Send {{ $user->first_name }} the same single-use link as "Forgot password". It expires after 60 minutes.</p>
                    <form method="POST" action="{{ route('admin.users.password-reset', $user) }}">
                        @csrf
                        <button class="btn btn-sm" type="submit" @disabled(! $user->isActive())>@include('partials.icon', ['name' => 'mail'])Send reset link</button>
                    </form>
                </section>

                <section @class(['card', 'ua-card', 'ua-danger' => $user->isActive()]) aria-labelledby="ua-status">
                    <header class="ua-card-head">
                        <h2 id="ua-status">@include('partials.icon', ['name' => $user->isActive() ? 'close' : 'check'])Account status</h2>
                    </header>
                    @if ($user->isActive())
                        <p class="muted small">Deactivating signs {{ $user->first_name }} out everywhere and stops them signing in. Their registrations, certificates and history are kept, and you can reactivate them at any time.</p>
                        <form method="POST" action="{{ route('admin.users.deactivate', $user) }}"
                              data-confirm="Deactivate {{ $user->name }}? They will be signed out and unable to sign in." data-confirm-action="Deactivate">
                            @csrf
                            @method('PATCH')
                            <button class="btn btn-sm btn-danger" type="submit">@include('partials.icon', ['name' => 'lock'])Deactivate account</button>
                        </form>
                    @else
                        <p class="muted small">This account cannot sign in. Reactivating restores access with the same role, chapter and history.</p>
                        <form method="POST" action="{{ route('admin.users.reactivate', $user) }}">
                            @csrf
                            @method('PATCH')
                            <button class="btn btn-sm btn-success" type="submit">@include('partials.icon', ['name' => 'check'])Reactivate account</button>
                        </form>
                    @endif
                </section>
            </aside>
        @endif
    </div>
@endsection
