@extends('layouts.app')

@section('title', 'Workshop materials')
@section('noindex', '1')

@section('content')
    <div class="att-head sp-head">
        <div>
            <p class="eyebrow">Speaker portal</p>
            <h1>Workshop materials</h1>
            <p class="muted">Your slides and handouts, where each one stands, and the files the organisers shared with you.</p>
        </div>
    </div>

    <div class="att-grid sp-materials-grid">
        <section class="att-panel" aria-labelledby="sp-subs-title">
            <div class="att-panel-head">
                <h2 id="sp-subs-title">My submissions</h2>
                <span class="muted small">{{ $submissions->count() }} {{ \Illuminate\Support\Str::plural('file', $submissions->count()) }}</span>
            </div>
            @if ($submissions->isEmpty())
                <div class="att-empty">
                    @include('partials.icon', ['name' => 'file', 'class' => 'icon-lg'])
                    <p>You have not submitted any files yet.</p>
                </div>
            @else
                <ul class="sp-files">
                    @foreach ($submissions as $material)
                        @php $assignment = $assignments->get($material->event_id)?->pivot; @endphp
                        @include('speaker.partials.material-row', [
                            'material' => $material,
                            'showEvent' => true,
                            'locked' => $material->event->speakerMaterialsBlocker($assignment),
                        ])
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="att-panel" aria-labelledby="sp-upload-title">
            <div class="att-panel-head"><h2 id="sp-upload-title">Submit a file</h2></div>
            @if ($uploadTargets->isEmpty())
                <p class="muted small">No session is open for uploads right now. Files can be sent for confirmed sessions until the event ends or the materials deadline passes.</p>
            @else
                @include('speaker.partials.upload-form', ['targets' => $uploadTargets])
                <div class="sp-deadlines">
                    <h3>Upcoming deadlines</h3>
                    @if ($deadlines->isEmpty())
                        <p class="muted small">None of your open sessions has a deadline; files are accepted until each event ends.</p>
                    @else
                        <ul>
                            @foreach ($deadlines as $target)
                                <li>
                                    <a href="{{ route('speaker.sessions.show', $target) }}">{{ $target->title }}</a>
                                    <span @class(['muted' => $target->pivot->materials_due_at->diffInDays(now(), true) >= 3, 'sp-warn' => $target->pivot->materials_due_at->diffInDays(now(), true) < 3])>{{ $target->pivot->materials_due_at->format('M j, g:i A') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        </section>
    </div>

    <section class="att-panel sp-section" aria-labelledby="sp-res-title">
        <div class="att-panel-head">
            <h2 id="sp-res-title">From the organisers</h2>
            @if ($resources->count() >= \App\Http\Controllers\Speaker\PortalController::PER_PAGE)<span class="muted small">Latest {{ $resources->count() }}; each session page lists all of its files</span>@endif
        </div>
        @if ($resources->isEmpty())
            <p class="muted small">No shared files for your events yet.</p>
        @else
            <ul class="att-files">
                @foreach ($resources as $resource)
                    <li>
                        @include('partials.icon', ['name' => 'file'])
                        <span class="att-list-text">
                            <a data-download href="{{ route('materials.download', $resource) }}">{{ $resource->title }}</a>
                            <span class="muted small">{{ $resource->typeLabel() }} · {{ $resource->sizeLabel() }} · {{ $resource->event->title }} · {{ $resource->uploader?->name }}</span>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
