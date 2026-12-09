@extends('layouts.app')

@section('title', 'Change access')
@section('noindex', '1')

@php
    $isSelf = $user->is(auth()->user());
@endphp

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Users' => route('admin.users.index'), $user->name => route('admin.users.show', $user), 'Change access' => null]])
            <h1>Change access</h1>
            <p class="muted um-identity"><span class="um-id">#{{ $user->id }}</span> {{ $user->name }} · {{ $user->email }}</p>
            @include('admin.users.partials.status-badge')
        </div>
    </div>

    <form class="card ua-card um-form" method="POST" action="{{ route('admin.users.update', $user) }}">
        @csrf
        @method('PUT')

        <header class="ua-card-head">
            <h2>@include('partials.icon', ['name' => 'shield'])Role and chapter</h2>
            <span class="ua-lock">Now: {{ $user->roleLabel() }}{{ $user->chapter ? ' · '.$user->chapter->name : '' }}</span>
        </header>

        @include('admin.users.partials.access-fields', ['role' => old('role', $user->role), 'chapterId' => old('chapter_id', $user->chapter_id), 'roleLocked' => $isSelf])

        <div class="field">
            <label for="reason">Reason for the change</label>
            <textarea id="reason" name="reason" rows="2" maxlength="500" placeholder="For example: moved to the Visayas chapter from January" aria-describedby="reason-hint">{{ old('reason') }}</textarea>
            <div class="hint" id="reason-hint">Required when the role or chapter changes. It is kept in the audit log with your name.</div>
            @error('reason') <div class="error">{{ $message }}</div> @enderror
        </div>

        <div class="actions">
            <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'check'])Save access</button>
            <a class="btn btn-ghost" href="{{ route('admin.users.show', $user) }}">Cancel</a>
        </div>
    </form>
@endsection
