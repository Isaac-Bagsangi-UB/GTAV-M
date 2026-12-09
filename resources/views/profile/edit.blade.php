@extends('layouts.app')

@section('title', 'My profile')
@section('noindex', '1')

@section('content')
    <div class="page-head feed-head">
        <div>
            <div class="eyebrow">Account</div>
            <h1>My profile</h1>
        </div>
    </div>

    <div class="profile-layout">
        {{-- Who you are: picture, name, role and chapter. Role and chapter are set by an administrator. --}}
        <aside class="card profile-card">
            @include('partials.avatar', ['user' => $user, 'size' => 'lg'])
            <h2 class="profile-name">{{ $user->name }}</h2>
            <span class="badge badge-type">{{ $user->roleLabel() }}</span>

            <form class="profile-photo-form" method="POST" action="{{ route('profile.photo.update') }}" enctype="multipart/form-data">
                @csrf
                <label class="btn btn-primary btn-sm profile-photo-pick">
                    {{ $user->photo_path ? 'Change picture' : 'Add a picture' }}
                    <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required data-autosubmit>
                </label>
                <noscript><button class="btn btn-sm" type="submit">Upload</button></noscript>
                <div class="hint">JPG, PNG or WebP, at least 96 × 96 pixels, up to 2 MB.</div>
                @error('photo', 'photo') <div class="error">{{ $message }}</div> @enderror
            </form>
            @if ($user->photo_path)
                <form method="POST" action="{{ route('profile.photo.destroy') }}" data-confirm="Remove your profile picture?" data-confirm-action="Remove picture">
                    @csrf
                    @method('DELETE')
                    <button class="link-button" type="submit">Remove picture</button>
                </form>
            @endif

            <dl class="profile-facts">
                <div><dt>Email</dt><dd>{{ $user->email }}
                    @if ($user->hasVerifiedEmail())
                        <span class="badge verify-ok">@include('partials.icon', ['name' => 'check'])Confirmed</span>
                    @else
                        <a class="badge verify-status" href="{{ route('verification.notice') }}">@include('partials.icon', ['name' => 'alert'])Not confirmed</a>
                    @endif
                </dd></div>
                @if ($user->company)<div><dt>Company</dt><dd>{{ $user->company }}</dd></div>@endif
                @if ($user->chapter)<div><dt>Chapter</dt><dd>{{ $user->chapter->name }}</dd></div>@endif
                <div><dt>Member since</dt><dd>{{ $user->created_at?->format('M j, Y') }}</dd></div>
            </dl>
            @unless ($user->isAdmin())
                <p class="muted small">Your role and chapter can only be changed by an administrator.</p>
            @endunless
        </aside>

        <div class="profile-forms">
            <form class="card" method="POST" action="{{ route('profile.update') }}">
                @csrf
                @method('PUT')
                <fieldset class="form-section">
                    <legend>Your details</legend>
                    <div class="field-row">
                        <div class="field">
                            <label for="first_name">First name</label>
                            <input id="first_name" name="first_name" value="{{ old('first_name', $user->first_name) }}" required maxlength="120" autocomplete="given-name">
                            @error('first_name', 'details') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="last_name">Last name</label>
                            <input id="last_name" name="last_name" value="{{ old('last_name', $user->last_name) }}" required maxlength="120" autocomplete="family-name">
                            @error('last_name', 'details') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </div>
                    <div class="field-row">
                        <div class="field">
                            <label for="company">Company{{ $user->hasRole('attendee', 'speaker') ? '' : ' (optional)' }}</label>
                            <input id="company" name="company" value="{{ old('company', $user->company) }}" maxlength="160" autocomplete="organization" @required($user->hasRole('attendee', 'speaker'))>
                            @error('company', 'details') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="job_title">Job title (optional)</label>
                            <input id="job_title" name="job_title" value="{{ old('job_title', $user->job_title) }}" maxlength="120" autocomplete="organization-title">
                            @error('job_title', 'details') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="phone">Phone (optional)</label>
                            <input id="phone" type="tel" name="phone" value="{{ old('phone', $user->phone) }}" maxlength="40" autocomplete="tel">
                            @error('phone', 'details') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </div>
                </fieldset>

                <fieldset class="form-section">
                    <legend>Sign-in email</legend>
                    <div class="field-row">
                        <div class="field">
                            <label for="email">Email</label>
                            <input id="email" type="email" name="email" value="{{ old('email', $user->email) }}" required autocomplete="email">
                            @error('email', 'details') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="details_current_password">Current password</label>
                            <input id="details_current_password" type="password" name="current_password" autocomplete="current-password">
                            <div class="hint">Only needed when you change your email.</div>
                            @error('current_password', 'details') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </div>
                </fieldset>
                <div class="actions">
                    <button class="btn btn-primary" type="submit">Save details</button>
                </div>
            </form>

            <form class="card" method="POST" action="{{ route('profile.password') }}">
                @csrf
                @method('PUT')
                <fieldset class="form-section">
                    <legend>Change password</legend>
                    <div class="field-row">
                        <div class="field">
                            <label for="current_password">Current password</label>
                            <input id="current_password" type="password" name="current_password" required autocomplete="current-password">
                            @error('current_password', 'password') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="password">New password</label>
                            <div class="password-field">
                                <input id="password" type="password" name="password" required autocomplete="new-password">
                                <button class="password-toggle" type="button" data-password-toggle="password" aria-controls="password" aria-pressed="false" aria-label="Show password" hidden>
                                    @include('partials.icon', ['name' => 'eye'])
                                    <span data-password-toggle-label>Show</span>
                                </button>
                            </div>
                            <div class="hint">At least 8 characters, with letters and numbers.</div>
                            @error('password', 'password') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field">
                            <label for="password_confirmation">Confirm new password</label>
                            <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
                        </div>
                    </div>
                </fieldset>
                <div class="actions">
                    <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'lock'])Change password</button>
                </div>
            </form>

            @php($prefs = \App\Support\NotificationPreferences::for($user))
            <form class="card" id="notification-settings" method="POST" action="{{ route('notifications.preferences') }}" data-notification-settings>
                @csrf
                @method('PUT')
                <fieldset class="form-section">
                    <legend>Notifications</legend>
                    <p class="hint">Account, ticket, event-change and assignment notifications always reach you. You can turn off the optional ones below.</p>
                    <div class="pref-list">
                        @foreach (\App\Support\NotificationPreferences::optionalCategories() as $key => $info)
                            <label class="pref-item">
                                <input type="checkbox" name="muted[]" value="{{ $key }}" @checked(in_array($key, $prefs['muted'], true)) data-pref-mute>
                                <span><strong>Turn off {{ strtolower($info['label']) }}</strong><span class="hint">{{ $info['description'] }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    <div class="pref-list">
                        <label class="pref-item">
                            <input type="hidden" name="sound" value="0">
                            <input type="checkbox" name="sound" value="1" @checked($prefs['sound'])>
                            <span><strong>Play a sound</strong><span class="hint">A short chime when a notification arrives while GTAV-M is open.</span></span>
                        </label>
                        <label class="pref-item">
                            <input type="hidden" name="desktop" value="0">
                            <input type="checkbox" name="desktop" value="1" @checked($prefs['desktop']) data-pref-desktop>
                            <span><strong>Desktop alerts</strong><span class="hint">Also show notifications outside the browser tab. Your browser asks for permission once.</span></span>
                        </label>
                        <label class="pref-item">
                            <input type="hidden" name="email" value="0">
                            <input type="checkbox" name="email" value="1" @checked($prefs['email'])>
                            <span><strong>Emails for optional notifications</strong><span class="hint">Emails about your account, tickets and events are always sent.</span></span>
                        </label>
                    </div>
                    @error('muted.*') <div class="error">{{ $message }}</div> @enderror
                </fieldset>
                <div class="actions">
                    <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'bell'])Save notification settings</button>
                </div>
            </form>
        </div>
    </div>
@endsection
