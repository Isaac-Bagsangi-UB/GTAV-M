{{--
    One of a guest speaker's sessions: the venue photo with the date, the event details and the speaker's topic,
    how full the room is, the next action (open the event or download the certificate), and the session's materials,
    folded underneath, with a one-line upload form.
    Expects: $session (an Event loaded through the speaker's sessions, with chapter, materials and confirmed_registrations_count).
--}}
@php
    $fill = $session->capacity > 0 ? min(100, (int) round($session->confirmed_registrations_count / $session->capacity * 100)) : 0;
    $isPast = $session->ends_at->isPast();
    [$stateClass, $stateLabel] = match (true) {
        $isPast => ['missed', 'Finished'],
        $session->starts_at->isPast() => ['live', 'Happening now'],
        $session->starts_at->isToday() => ['upcoming', 'Today'],
        default => ['upcoming', 'In '.(int) now()->startOfDay()->diffInDays($session->starts_at->copy()->startOfDay()).' days'],
    };
    $place = $session->venue.($session->city ? ', '.$session->city : '');
    $materials = $session->materials;
@endphp
<li class="session-card">
    <a class="session-card-media" href="{{ route('events.show', $session) }}" tabindex="-1" aria-hidden="true">
        @include('partials.event-cover', ['event' => $session, 'variant' => 'card'])
        <div class="ticket-card-date">
            <span>{{ $session->starts_at->format('M') }}</span>
            <strong>{{ $session->starts_at->format('j') }}</strong>
        </div>
        <span class="ticket-card-state pass-state-{{ $stateClass }}">{{ $stateLabel }}</span>
    </a>

    <div class="session-card-body">
        <p class="ticket-card-eyebrow"><span>{{ $session->typeLabel() }} · {{ $session->chapter->name }}</span></p>
        <h3><a href="{{ route('events.show', $session) }}">{{ $session->title }}</a></h3>
        <ul class="ticket-card-meta">
            <li class="meta">@include('partials.icon', ['name' => 'calendar'])<span>{{ $session->dateRange() }}</span></li>
            <li class="meta">@include('partials.icon', ['name' => 'pin'])<span title="{{ $place }}">{{ $place }}</span></li>
        </ul>
        @if ($session->pivot->topic)
            <p class="session-topic">@include('partials.icon', ['name' => 'mic'])<span>{{ $session->pivot->topic }}</span></p>
        @endif

        <div class="session-card-foot">
            <div class="session-seats">
                <span class="ticket-card-label">{{ number_format($session->confirmed_registrations_count) }} of {{ number_format($session->capacity) }} registered</span>
                <span class="meter {{ $fill >= 75 ? 'hot' : '' }}" role="img" aria-label="{{ $fill }}% of seats taken"><span style="width: {{ $fill }}%"></span></span>
            </div>
            @if ($isPast)
                <a class="btn btn-primary btn-sm" data-download href="{{ route('speaker.certificate', $session) }}">@include('partials.icon', ['name' => 'download'])Certificate</a>
            @else
                <a class="btn btn-sm" href="{{ route('events.show', $session) }}">View event</a>
            @endif
        </div>
    </div>

    <details class="session-materials" @if ((int) old('session_id') === $session->id) open @endif>
        <summary>
            @include('partials.icon', ['name' => 'file'])
            Materials for attendees <em>{{ $materials->count() }}</em>
            @include('partials.icon', ['name' => 'chevron', 'class' => 'session-materials-chevron'])
        </summary>
        <div class="session-materials-body">
            @if ($materials->isEmpty())
                <p class="muted small">Nothing uploaded yet. Slides and handouts you add here unlock for registered attendees.</p>
            @else
                <ul class="session-files">
                    @foreach ($materials as $material)
                        <li>
                            <a data-download href="{{ route('materials.download', $material) }}">
                                <strong>{{ $material->title }}</strong>
                                <span>{{ $material->original_name }} · {{ $material->sizeLabel() }}</span>
                            </a>
                            <form method="POST" action="{{ route('materials.destroy', $material) }}" data-confirm="Remove this file? Attendees will no longer be able to download it." data-confirm-action="Remove file">
                                @csrf
                                @method('DELETE')
                                <button class="link-button" type="submit">Remove</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif

            <form class="session-upload" method="POST" action="{{ route('materials.store', $session) }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="session_id" value="{{ $session->id }}">
                <label class="sr-only" for="title-{{ $session->id }}">Title</label>
                <input id="title-{{ $session->id }}" name="title" required maxlength="160" placeholder="Title, e.g. Slides">
                <label class="sr-only" for="file-{{ $session->id }}">File (up to 20 MB)</label>
                <input id="file-{{ $session->id }}" type="file" name="file" required>
                <button class="btn btn-sm btn-primary" type="submit">@include('partials.icon', ['name' => 'upload'])Upload</button>
            </form>
            <p class="hint">PDF, Office, ZIP, text or images, up to 20 MB.</p>
        </div>
    </details>
</li>
