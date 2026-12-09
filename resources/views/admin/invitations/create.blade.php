@extends('layouts.app')

@section('title', 'Invite user')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Users' => route('admin.users.index'), 'Invitations' => route('admin.invitations.index'), 'Invite user' => null]])
            <h1>Invite user</h1>
            <p class="muted">The person gets an email with a single-use link to choose their own password. Their account is created only when they accept; you never choose or see the password.</p>
        </div>
    </div>

    <form class="card ua-card um-form" method="POST" action="{{ route('admin.invitations.store') }}">
        @csrf
        <header class="ua-card-head"><h2>@include('partials.icon', ['name' => 'user'])Who is it for</h2></header>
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
            <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="255" autocomplete="off" aria-describedby="email-hint">
            <div class="hint" id="email-hint">Letter case does not matter. An address that already has an account or a pending invitation cannot be invited again.</div>
            @error('email') <div class="error">{{ $message }}</div> @enderror
        </div>

        <header class="ua-card-head"><h2>@include('partials.icon', ['name' => 'shield'])Access</h2></header>
        @include('admin.users.partials.access-fields', ['role' => old('role'), 'chapterId' => old('chapter_id')])

        <div class="actions">
            <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'mail'])Send invitation</button>
            <a class="btn btn-ghost" href="{{ route('admin.invitations.index') }}">Cancel</a>
        </div>
    </form>
@endsection
