@extends('layouts.app')

@section('title', 'Log in')
@section('noindex', '1')

@section('content')
    <div class="auth-center">
        <div class="card auth-card">
            <img class="auth-logo" src="{{ asset('images/logo-nav.webp') }}" width="300" height="136" alt="GTAV-M">
            <h1>Welcome back</h1>
            <p class="muted">Log in to manage your passes, sessions and events.</p>

            <form method="POST" action="{{ route('login') }}">
                @csrf
                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
                    @error('email') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <div class="password-field">
                        <input id="password" type="password" name="password" required autocomplete="current-password">
                        {{-- Shown by app.js; without it the field is an ordinary password field. --}}
                        <button class="password-toggle" type="button" data-password-toggle="password" aria-controls="password" aria-pressed="false" aria-label="Show password" hidden>
                            @include('partials.icon', ['name' => 'eye'])
                            <span data-password-toggle-label>Show</span>
                        </button>
                    </div>
                    @error('password') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="form-split">
                    <label class="check"><input type="checkbox" name="remember" value="1"> Remember me</label>
                    <a class="small" href="{{ route('password.request') }}">Forgot password?</a>
                </div>
                <button class="btn btn-primary" type="submit">Log in</button>
            </form>

            <p class="auth-switch">Don't have an account? <a href="{{ route('register') }}">Create an account</a></p>
        </div>

        {{-- Fills the space under the card, so opening the demo list does not push the card up. --}}
        <div class="auth-below">
            @if (app()->environment('local'))
                @include('partials.demo-accounts')
            @endif
        </div>
    </div>
@endsection
