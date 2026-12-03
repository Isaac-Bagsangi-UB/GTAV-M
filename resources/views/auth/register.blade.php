@extends('layouts.app')

@section('title', 'Create account')
@section('noindex', '1')

@section('content')
    <div class="card auth-card wide">
        <img class="auth-logo" src="{{ asset('images/logo-nav.webp') }}" width="300" height="136" alt="GTAV-M">
        <h1>Create an account</h1>
        <p class="muted">One account covers every event you attend, across all chapters.</p>

        <form method="POST" action="{{ route('register') }}">
            @csrf
            <div class="field">
                <label for="role">I am joining as</label>
                <select id="role" name="role" required>
                    <option value="attendee" @selected(old('role', 'attendee') === 'attendee')>Corporate Attendee</option>
                    <option value="speaker" @selected(old('role') === 'speaker')>Guest Speaker</option>
                </select>
                <div class="hint">Speakers are assigned to their sessions by a chapter manager after signing up.</div>
                @error('role') <div class="error">{{ $message }}</div> @enderror
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="first_name">First name</label>
                    <input id="first_name" name="first_name" value="{{ old('first_name') }}" required maxlength="120" autocomplete="given-name">
                    @error('first_name') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="last_name">Last name</label>
                    <input id="last_name" name="last_name" value="{{ old('last_name') }}" required maxlength="120" autocomplete="family-name">
                    @error('last_name') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>
            <div class="field">
                <label for="email">Work email</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email">
                @error('email') <div class="error">{{ $message }}</div> @enderror
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="company">Company</label>
                    <input id="company" name="company" value="{{ old('company') }}" required autocomplete="organization">
                    @error('company') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="job_title">Job title (optional)</label>
                    <input id="job_title" name="job_title" value="{{ old('job_title') }}" autocomplete="organization-title">
                    @error('job_title') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>
            <div class="field">
                <label for="phone">Phone (optional)</label>
                <input id="phone" name="phone" value="{{ old('phone') }}" autocomplete="tel">
                @error('phone') <div class="error">{{ $message }}</div> @enderror
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" type="password" name="password" required autocomplete="new-password">
                    <div class="hint">At least 8 characters, with letters and numbers.</div>
                    @error('password') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirm password</label>
                    <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
                </div>
            </div>
            <div class="field">
                <label class="check" for="terms">
                    <input id="terms" type="checkbox" name="terms" value="1" @checked(old('terms')) required>
                    I agree to the Terms &amp; Conditions and the Privacy Policy.
                </label>
                <div class="hint"><a href="{{ route('terms') }}">Read the Terms &amp; Conditions</a> · <a href="{{ route('privacy') }}">Read the Privacy Policy</a></div>
                @error('terms') <div class="error">{{ $message }}</div> @enderror
            </div>
            <button class="btn btn-primary" type="submit">Create account</button>
        </form>

        <p class="small" style="margin-top:16px">Already registered? <a href="{{ route('login') }}">Log in</a></p>
    </div>
@endsection
