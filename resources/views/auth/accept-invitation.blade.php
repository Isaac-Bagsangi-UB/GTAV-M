@extends('layouts.app')

@section('title', 'Set up your account')
@section('noindex', '1')

@section('content')
    <div class="auth-center">
        <div class="card auth-card">
            <img class="auth-logo" src="{{ asset('images/logo-nav.webp') }}" width="300" height="136" alt="GTAV-M">

            @if ($invitation && $signedInAs)
                <h1>Set up your account</h1>
                <p class="muted">This invitation is for <strong>{{ $invitation->email }}</strong>, but this browser is signed in as <strong>{{ $signedInAs->email }}</strong>.</p>
                <p class="muted">Log out to set up the new account here, or open the link in a private window.</p>
                <form method="POST" action="{{ route('invitation.sign-out', $token) }}" data-logout>
                    @csrf
                    <button class="btn btn-primary" type="submit">Log out and continue</button>
                </form>
            @elseif ($invitation)
                <h1>Set up your account</h1>
                <p class="muted">Welcome, {{ $invitation->first_name }}. You have been invited with <strong>{{ $invitation->roleLabel() }}</strong> access{{ $invitation->chapter ? ' for '.$invitation->chapter->name : '' }}. Choose a password to create your account.</p>

                @error('token')<div class="flash flash-error" role="alert">{{ $message }}</div>@enderror

                <form method="POST" action="{{ route('invitation.accept') }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <div class="field">
                        <label for="email">Sign-in email</label>
                        <input id="email" type="email" value="{{ $invitation->email }}" readonly autocomplete="username">
                    </div>
                    <div class="field">
                        <label for="password">Password</label>
                        <div class="password-field">
                            <input id="password" type="password" name="password" required autocomplete="new-password" aria-describedby="password-hint" @error('password') aria-invalid="true" @enderror>
                            <button class="password-toggle" type="button" data-password-toggle="password" aria-controls="password" aria-pressed="false" aria-label="Show password" hidden>
                                @include('partials.icon', ['name' => 'eye'])
                                <span data-password-toggle-label>Show</span>
                            </button>
                        </div>
                        <div class="hint" id="password-hint">At least 8 characters, with letters and numbers.</div>
                        @error('password') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="password_confirmation">Confirm password</label>
                        <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
                    </div>
                    <button class="btn btn-primary" type="submit">Create my account</button>
                </form>
            @else
                <h1>This invitation link no longer works</h1>
                @error('token')<div class="flash flash-error" role="alert">{{ $message }}</div>@enderror
                <p class="muted">It may have expired, been cancelled, been replaced by a newer invitation, or already been used to set up the account.</p>
                <p class="muted">If you already chose a password, log in. Otherwise ask your administrator to send a new invitation.</p>
                <a class="btn btn-primary" href="{{ route('login') }}">Go to log in</a>
            @endif
        </div>
    </div>
@endsection
