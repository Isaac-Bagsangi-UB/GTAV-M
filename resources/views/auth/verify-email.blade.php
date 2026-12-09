@extends('layouts.app')

@section('title', 'Confirm your email')
@section('noindex', '1')

@section('content')
    <div class="auth-center">
        <div class="card auth-card">
            <div class="mail-sent">
                <div class="mail-sent-icon" aria-hidden="true">@include('partials.icon', ['name' => 'mail'])</div>
                <span class="badge verify-status">@include('partials.icon', ['name' => 'alert'])Email not confirmed</span>
                <h1>Confirm your email</h1>
                <p class="mail-sent-message">To open your account, select the link in the confirmation email sent to <strong>{{ $maskedEmail }}</strong>. Until then you can browse public events, but not use your dashboard.</p>
                <p class="mail-sent-note">@include('partials.icon', ['name' => 'clock'])<span>Each link works for {{ $expiresInMinutes }} minutes and only for this account. Check your spam folder if it has not arrived.</span></p>

                <div class="mail-sent-actions">
                    <form method="POST" action="{{ route('verification.send') }}">
                        @csrf
                        <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'mail'])Send a new link</button>
                    </form>
                    <a class="btn" href="{{ route('profile.edit') }}">Wrong address? Change it</a>
                </div>
            </div>

            <form class="auth-switch" method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn btn-ghost btn-sm" type="submit">@include('partials.icon', ['name' => 'logout'])Log out</button>
            </form>
        </div>
    </div>
@endsection
