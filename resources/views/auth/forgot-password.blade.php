@extends('layouts.app')

@section('title', 'Forgot password')
@section('noindex', '1')

@section('content')
    <div class="auth-center">
        <div class="card auth-card">
            @if (session('reset_link_requested'))
                {{-- Shown only after the server has handled the request; the same for every address. --}}
                <div class="mail-sent" role="status">
                    <div class="mail-sent-icon" aria-hidden="true">@include('partials.icon', ['name' => 'mail'])</div>
                    <h1>Check your email</h1>
                    <p class="mail-sent-message">If an account exists with the email address you entered, a password reset link has been sent. Please check your inbox and spam folder.</p>
                    <p class="mail-sent-note">@include('partials.icon', ['name' => 'clock'])<span>Your reset link expires after {{ $expiresInMinutes }} minutes and can only be used once.</span></p>
                    <div class="mail-sent-actions">
                        <a class="btn btn-primary" href="{{ route('login') }}">Back to log in</a>
                        <a class="btn" href="{{ route('password.request') }}">Send another link</a>
                    </div>
                </div>
            @else
                <img class="auth-logo" src="{{ asset('images/logo-nav.webp') }}" width="300" height="136" alt="GTAV-M">
                <h1>Forgot your password?</h1>
                <p class="muted">Enter the email address of your account and we will send you a link to choose a new password.</p>

                @error('delivery')
                    <div class="flash flash-error" role="alert">{{ $message }}</div>
                @enderror

                <form method="POST" action="{{ route('password.email') }}" data-live-email>
                    @csrf
                    <div class="field">
                        <label for="email">Email</label>
                        <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="255" autofocus autocomplete="username"
                               @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                        @error('email') <div class="error" id="email-error">{{ $message }}</div> @enderror
                    </div>
                    <button class="btn btn-primary" type="submit">Send reset link</button>
                </form>

                <p class="auth-switch"><a class="link-icon" href="{{ route('login') }}">@include('partials.icon', ['name' => 'back'])Back to log in</a></p>
            @endif
        </div>
    </div>
@endsection
