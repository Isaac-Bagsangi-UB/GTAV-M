@extends('layouts.app')

@section('title', $event->exists ? 'Edit event' : 'New event')
@section('noindex', '1')

@section('content')
    @php
        $dt = fn ($field) => old($field, $event->{$field}?->format('Y-m-d\TH:i'));
        $locked ??= [];
        $ticketHolders ??= 0;
        $phase = $event->exists ? $event->phase() : 'draft';
    @endphp

    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => $event->exists
                ? ['Events' => route('manage.events.index'), $event->title => route('manage.events.show', $event), 'Edit' => null]
                : ['Events' => route('manage.events.index'), 'New event' => null]])
            <h1>{{ $event->exists ? 'Edit ' . $event->title : 'New event' }}</h1>
            <span class="badge badge-phase-{{ $phase }}">{{ \App\Models\Event::PHASES[$phase] }}</span>
        </div>
    </div>

    @if ($locked)
        <div class="notice notice-info" role="note">
            @include('partials.icon', ['name' => 'lock'])
            <div>
                <strong>Some details are locked while the event is {{ mb_strtolower(\App\Models\Event::PHASES[$phase]) }}.</strong>
                <div class="small">Locked fields show why. Everything else can still change, and every change is recorded in the event history.</div>
            </div>
        </div>
    @endif

    @if ($chapters->isEmpty())
        @error('chapter_id')
            <div class="notice notice-danger" role="alert">
                @include('partials.icon', ['name' => 'alert'])
                <div><strong>{{ $message }}</strong></div>
            </div>
        @enderror
    @endif

    <form class="card" method="POST" action="{{ $event->exists ? route('manage.events.update', $event) : route('manage.events.store') }}" enctype="multipart/form-data">
        @csrf
        @if ($event->exists)
            @method('PUT')
        @endif

        <fieldset>
            <legend>Basics</legend>
            <div class="field">
                <label for="title">Title</label>
                <input id="title" name="title" value="{{ old('title', $event->title) }}" required maxlength="160" @disabled(isset($locked['title']))>
                @isset($locked['title']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['title'] }}</div> @endisset
                @error('title') <div class="error">{{ $message }}</div> @enderror
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="type">Type</label>
                    <select id="type" name="type" required @disabled(isset($locked['type']))>
                        @foreach (\App\Models\Event::TYPES as $value => $label)
                            <option value="{{ $value }}" @selected(old('type', $event->type) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @isset($locked['type']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['type'] }}</div> @endisset
                    @error('type') <div class="error">{{ $message }}</div> @enderror
                </div>
                @if ($chapters->isNotEmpty())
                    <div class="field">
                        <label for="chapter_id">Chapter</label>
                        <select id="chapter_id" name="chapter_id" required @disabled(isset($locked['chapter_id']))>
                            <option value="">Choose a chapter</option>
                            @foreach ($chapters as $chapter)
                                <option value="{{ $chapter->id }}" @selected((int) old('chapter_id', $event->chapter_id) === $chapter->id)>{{ $chapter->name }}</option>
                            @endforeach
                        </select>
                        @isset($locked['chapter_id']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['chapter_id'] }}</div> @endisset
                        @error('chapter_id') <div class="error">{{ $message }}</div> @enderror
                    </div>
                @endif
            </div>
            <div class="field">
                <label for="parent_id">Part of (optional)</label>
                <select id="parent_id" name="parent_id" @disabled(isset($locked['parent_id']))>
                    <option value="">Stand-alone event</option>
                    @foreach ($parents as $parent)
                        <option value="{{ $parent->id }}" @selected((int) old('parent_id', $event->parent_id) === $parent->id)>
                            {{ $parent->chapter->code }} · {{ $parent->title }}
                        </option>
                    @endforeach
                </select>
                <div class="hint">Pick a parent to make this a sub-event, such as a workshop inside an expo.</div>
                @isset($locked['parent_id']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['parent_id'] }}</div> @endisset
                @error('parent_id') <div class="error">{{ $message }}</div> @enderror
            </div>
            <div class="field">
                <label for="description">Description</label>
                <textarea id="description" name="description" maxlength="5000" @disabled(isset($locked['description']))>{{ old('description', $event->description) }}</textarea>
                @isset($locked['description']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['description'] }}</div> @endisset
                @error('description') <div class="error">{{ $message }}</div> @enderror
            </div>
        </fieldset>

        <fieldset>
            <legend>Where and when</legend>
            <div class="field-row">
                <div class="field">
                    <label for="venue">Venue</label>
                    <input id="venue" name="venue" value="{{ old('venue', $event->venue) }}" required maxlength="160" @disabled(isset($locked['venue']))>
                    @isset($locked['venue']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['venue'] }}</div> @endisset
                    @error('venue') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="city">City</label>
                    <input id="city" name="city" value="{{ old('city', $event->city) }}" maxlength="100" @disabled(isset($locked['city']))>
                    @isset($locked['city']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['city'] }}</div> @endisset
                    @error('city') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="starts_at">Starts</label>
                    <input id="starts_at" type="datetime-local" name="starts_at" value="{{ $dt('starts_at') }}" required @disabled(isset($locked['starts_at']))>
                    @isset($locked['starts_at']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['starts_at'] }}</div> @endisset
                    @error('starts_at') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="ends_at">Ends</label>
                    <input id="ends_at" type="datetime-local" name="ends_at" value="{{ $dt('ends_at') }}" required @disabled(isset($locked['ends_at']))>
                    @isset($locked['ends_at']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['ends_at'] }}</div> @endisset
                    @error('ends_at') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>
        </fieldset>

        <fieldset>
            <legend>Cover photo</legend>
            <div class="cover-field">
                <div class="cover-field-preview">
                    @if ($event->exists)
                        @include('partials.event-cover', ['event' => $event, 'variant' => 'card'])
                    @endif
                </div>
                <div>
                    <div class="field">
                        <label for="cover">Venue photo (optional)</label>
                        <input id="cover" type="file" name="cover" accept="image/jpeg,image/png,image/webp">
                        <div class="hint">JPG, PNG or WebP, landscape, at least 800 × 450 pixels, up to 4 MB. Shown on the event card and as the banner of the event page. Without a photo, a gold drawing of the venue type is used.</div>
                        @error('cover') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="cover_credit">Photo credit (optional)</label>
                        <input id="cover_credit" name="cover_credit" value="{{ old('cover_credit', $event->cover_credit) }}" maxlength="255" placeholder="e.g. Photo: Jane Cruz, CC BY 4.0">
                        @error('cover_credit') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    @if ($event->cover_path)
                        <label class="check"><input type="checkbox" name="remove_cover" value="1"> Remove the current photo</label>
                    @endif
                </div>
            </div>
        </fieldset>

        <fieldset>
            <legend>Capacity and registration rules</legend>
            <div class="field-row">
                <div class="field">
                    <label for="capacity">Maximum headcount</label>
                    <input id="capacity" type="number" name="capacity" min="1" value="{{ old('capacity', $event->capacity) }}" required @disabled(isset($locked['capacity']))>
                    <div class="hint">Registration stops automatically when this is reached.@if ($ticketHolders > 0) It cannot go below the {{ $ticketHolders }} tickets already issued.@endif</div>
                    @isset($locked['capacity']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['capacity'] }}</div> @endisset
                    @error('capacity') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="ticket_price">Ticket price (USD)</label>
                    <input id="ticket_price" type="number" name="ticket_price" min="0" step="0.01" value="{{ old('ticket_price', $event->ticket_price) }}" required @disabled(isset($locked['ticket_price']))>
                    <div class="hint">Use 0 for a free event.@if ($ticketHolders > 0) A new price applies to new registrations only; the {{ $ticketHolders }} existing tickets keep what was paid.@endif</div>
                    @isset($locked['ticket_price']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['ticket_price'] }}</div> @endisset
                    @error('ticket_price') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="registration_opens_at">Registration opens</label>
                    <input id="registration_opens_at" type="datetime-local" name="registration_opens_at" value="{{ $dt('registration_opens_at') }}" required @disabled(isset($locked['registration_opens_at']))>
                    @isset($locked['registration_opens_at']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['registration_opens_at'] }}</div> @endisset
                    @error('registration_opens_at') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="registration_closes_at">Registration cutoff</label>
                    <input id="registration_closes_at" type="datetime-local" name="registration_closes_at" value="{{ $dt('registration_closes_at') }}" required @disabled(isset($locked['registration_closes_at']))>
                    @isset($locked['registration_closes_at']) <div class="hint hint-locked">@include('partials.icon', ['name' => 'lock']){{ $locked['registration_closes_at'] }}</div> @endisset
                    <div class="hint">No later than the start of the event. Registration also closes when every seat is taken.</div>
                    @error('registration_closes_at') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>
        </fieldset>

        @if ($ticketHolders > 0 && $phase !== 'draft')
            <div class="notice notice-warn" role="note">
                @include('partials.icon', ['name' => 'alert'])
                <div>
                    <strong>{{ $ticketHolders }} people hold tickets for this event.</strong>
                    <div class="small">If you change the date, time, venue or city, they are emailed the new details. Their registrations are never removed.</div>
                    <label class="check"><input type="checkbox" name="notify_registrants" value="1" @checked(old('notify_registrants'))> I have checked the changes; email the ticket holders if the date, time or venue changed</label>
                    @error('notify_registrants') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>
        @endif

        <div class="form-footer">
            <div class="form-footer-actions">
                <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'check']){{ $event->exists ? 'Save changes' : 'Create draft' }}</button>
                <a class="btn btn-ghost" href="{{ $event->exists ? route('manage.events.show', $event) : route('manage.events.index') }}">Cancel</a>
            </div>
            <p class="form-footer-note muted small">
                @if ($event->exists)
                    Publishing, closing registration, cancelling and deleting are on the event's page, under Lifecycle.
                @else
                    New events start as drafts. Publish from the event's page once the checklist is complete.
                @endif
            </p>
        </div>
    </form>
@endsection
