@extends('layouts.app')

@section('title', 'Choose a new password')
@section('noindex', '1')

@section('content')
    <div class="auth-center">
        <div class="card auth-card">
            <img class="auth-logo" src="{{ asset('images/logo-nav.webp') }}" width="300" height="136" alt="GTAV-M">

            @if ($linkIsValid)
                <h1>Choose a new password</h1>
                <p class="muted">Set the password you will use to log in. This link works only once.</p>

                <form method="POST" action="{{ route('password.update') }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <div class="field">
                        <label for="email">Account email</label>
                        <input id="email" type="email" name="email" value="{{ $email }}" readonly autocomplete="username">
                    </div>
                    <div class="field">
                        <label for="password">New password</label>
                        <div class="password-field">
                            <input id="password" type="password" name="password" required autofocus autocomplete="new-password" aria-describedby="password-hint"
                                   @error('password') aria-invalid="true" @enderror>
                            {{-- Shown by app.js; without it the field is an ordinary password field. --}}
                            <button class="password-toggle" type="button" data-password-toggle="password" aria-controls="password" aria-pressed="false" aria-label="Show password" hidden>
                                @include('partials.icon', ['name' => 'eye'])
                                <span data-password-toggle-label>Show</span>
                            </button>
                        </div>
                        <div class="hint" id="password-hint">At least 8 characters, with letters and numbers.</div>
                        @error('password') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="password_confirmation">Confirm new password</label>
                        <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
                    </div>
                    <button class="btn btn-primary" type="submit">Save new password</button>
                </form>
            @else
                <h1>This reset link no longer works</h1>
                <p class="muted">Reset links expire after {{ $expiresInMinutes }} minutes and work only once. Asking for a new link also replaces any earlier one.</p>
                <a class="btn btn-primary" href="{{ route('password.request') }}">Request a new link</a>
                <p class="auth-switch"><a class="link-icon" href="{{ route('login') }}">@include('partials.icon', ['name' => 'back'])Back to log in</a></p>
            @endif
        </div>
    </div>
@endsection
