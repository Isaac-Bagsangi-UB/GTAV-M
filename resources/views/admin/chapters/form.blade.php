@extends('layouts.app')

@section('title', $chapter->exists ? 'Edit chapter' : 'New chapter')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => $chapter->exists
                ? ['Chapters' => route('admin.chapters.index'), $chapter->name => route('admin.chapters.show', $chapter), 'Edit' => null]
                : ['Chapters' => route('admin.chapters.index'), 'New chapter' => null]])
            <h1>{{ $chapter->exists ? 'Edit ' . $chapter->name : 'New chapter' }}</h1>
        </div>
    </div>

    <form class="card" style="max-width:620px" method="POST"
          action="{{ $chapter->exists ? route('admin.chapters.update', $chapter) : route('admin.chapters.store') }}">
        @csrf
        @if ($chapter->exists)
            @method('PUT')
        @endif

        <div class="field">
            <label for="name">Chapter name</label>
            <input id="name" name="name" value="{{ old('name', $chapter->name) }}" required minlength="3" maxlength="120">
            <div class="hint">Must be unique, whatever the letter case.</div>
            @error('name') <div class="error">{{ $message }}</div> @enderror
        </div>
        <div class="field-row">
            <div class="field">
                <label for="code">Short code</label>
                <input id="code" name="code" value="{{ old('code', $chapter->code) }}" required minlength="2" maxlength="8" pattern="[A-Za-z][A-Za-z0-9]{1,7}" autocomplete="off" style="text-transform:uppercase">
                <div class="hint">2 to 8 letters or digits, starting with a letter, for example APAC. Must be unique.</div>
                @error('code') <div class="error">{{ $message }}</div> @enderror
            </div>
            <div class="field">
                <label for="region">Region</label>
                <input id="region" name="region" value="{{ old('region', $chapter->region) }}" required minlength="2" maxlength="120" list="known-regions">
                <div class="hint">The area the chapter covers, for example South East Asia.</div>
                @error('region') <div class="error">{{ $message }}</div> @enderror
            </div>
        </div>

        @if (! $chapter->exists)
            <div class="field">
                <label for="manager_id">Chapter manager (optional)</label>
                <select id="manager_id" name="manager_id">
                    <option value="">Assign later</option>
                    @foreach ($managerOptions as $option)
                        <option value="{{ $option->id }}" @selected((int) old('manager_id') === $option->id)>{{ $option->name }} ({{ $option->chapter ? 'now '.$option->chapter->code : 'no chapter' }})</option>
                    @endforeach
                </select>
                <div class="hint">An active account with the Chapter Manager role. They move to the new chapter. To give someone that role, use User management.</div>
                @error('manager_id') <div class="error">{{ $message }}</div> @enderror
            </div>
            <p class="muted small">New chapters start as active.</p>
        @elseif (($impact['events'] ?? 0) + ($impact['users'] ?? 0) > 0)
            <div class="notice notice-info" role="note">
                @include('partials.icon', ['name' => 'alert'])
                <div>
                    <strong>{{ number_format($impact['events']) }} {{ Str::plural('event', $impact['events']) }} and {{ number_format($impact['users']) }} {{ Str::plural('account', $impact['users']) }} belong to this chapter.</strong>
                    <div class="small">They stay linked to it by ID, so nothing is moved or changed. A new name or code shows everywhere the chapter is named: event lists, reports, the API and the speaker region filter. The old values are kept in the audit log.</div>
                </div>
            </div>
        @endif

        <div class="form-footer">
            <div class="form-footer-actions">
                <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'check']){{ $chapter->exists ? 'Save changes' : 'Create chapter' }}</button>
                <a class="btn btn-ghost" href="{{ $chapter->exists ? route('admin.chapters.show', $chapter) : route('admin.chapters.index') }}">Cancel</a>
            </div>
        </div>
    </form>

    <datalist id="known-regions">
        @foreach (\App\Models\Chapter::query()->distinct()->orderBy('region')->pluck('region') as $known)
            <option value="{{ $known }}">
        @endforeach
    </datalist>
@endsection
