@extends('layouts.app')

@section('title', 'Create account')
@section('noindex', '1')

@section('content')
    <div class="auth-center auth-center-wide">
        <div class="card auth-card">
            <img class="auth-logo" src="{{ asset('images/logo-nav.webp') }}" width="300" height="136" alt="GTAV-M">
            <h1>Create your account</h1>
            <p class="muted">Register once to access GTAV-M events across all chapters.</p>

            <form method="POST" action="{{ route('register') }}">
                @csrf
                <fieldset class="form-section">
                    <legend>Account</legend>
                    <div class="field-row">
                        <div class="field">
                            <label for="role">I am joining as</label>
                            <select id="role" name="role" required>
                                <option value="attendee" @selected(old('role', 'attendee') === 'attendee')>Corporate Attendee</option>
                                <option value="speaker" @selected(old('role') === 'speaker')>Guest Speaker</option>
                            </select>
                            <div class="hint">Speakers are assigned to sessions by a chapter manager, or apply where an event has a call for speakers open.</div>
                            @error('role') <div class="error">{{ $message }}</div> @enderror
                        </div>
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
                </fieldset>

                <fieldset class="form-section">
                    <legend>Contact and work</legend>
                    <div class="field-row field-row-4">
                        <div class="field">
                            <label for="email">Work email</label>
                            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email">
                            @error('email') <div class="error">{{ $message }}</div> @enderror
                        </div>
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
                        <div class="field">
                            <label for="phone">Phone (optional)</label>
                            <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" autocomplete="tel">
                            @error('phone') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </div>
                </fieldset>

                <fieldset class="form-section">
                    <legend>Password</legend>
                    <div class="field-row">
                        <div class="field">
                            <label for="password">Password</label>
                            <div class="password-field">
                                <input id="password" type="password" name="password" required autocomplete="new-password">
                                <button class="password-toggle" type="button" data-password-toggle="password" aria-controls="password" aria-pressed="false" aria-label="Show password" hidden>
                                    @include('partials.icon', ['name' => 'eye'])
                                    <span data-password-toggle-label>Show</span>
                                </button>
                            </div>
                            <div class="hint">At least 8 characters, with letters and numbers.</div>
                            @error('password') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="password_confirmation">Confirm password</label>
                            <div class="password-field">
                                <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
                                <button class="password-toggle" type="button" data-password-toggle="password_confirmation" aria-controls="password_confirmation" aria-pressed="false" aria-label="Show password" hidden>
                                    @include('partials.icon', ['name' => 'eye'])
                                    <span data-password-toggle-label>Show</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </fieldset>

                <div class="auth-submit">
                    <div class="field auth-terms">
                        <label class="check" for="terms">
                            <input id="terms" type="checkbox" name="terms" value="1" @checked(old('terms')) required>
                            <span>I agree to the <a href="{{ route('terms') }}">Terms &amp; Conditions</a> and the <a href="{{ route('privacy') }}">Privacy Policy</a>.</span>
                        </label>
                        @error('terms') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <button class="btn btn-primary" type="submit">Create account</button>
                </div>
            </form>

            <p class="auth-switch">Already have an account? <a href="{{ route('login') }}">Log in</a></p>
        </div>
    </div>
@endsection
