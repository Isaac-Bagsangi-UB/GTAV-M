@extends('layouts.app')

@section('title', 'Workshop materials')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Downloads</div>
            <h1>Workshop materials</h1>
            <p class="muted">Slides and handouts from the events you hold a confirmed ticket for.</p>
        </div>
    </div>

    @forelse ($groups as $materials)
        @php $event = $materials->first()->event; @endphp
        <section class="att-panel att-materials" aria-labelledby="materials-{{ $event->id }}">
            <div class="att-panel-head">
                <h2 id="materials-{{ $event->id }}"><a href="{{ route('events.show', $event) }}">{{ $event->title }}</a></h2>
                <span class="muted small">{{ $event->dateRange() }}</span>
            </div>
            <ul class="att-files">
                @foreach ($materials as $material)
                    <li>
                        @include('partials.icon', ['name' => 'file'])
                        <span class="att-list-text"><strong>{{ $material->title }}</strong><span class="muted small">{{ $material->original_name }} · {{ $material->sizeLabel() }}</span></span>
                        <a class="btn btn-sm" data-download href="{{ route('materials.download', $material) }}" aria-label="Download {{ $material->title }}">@include('partials.icon', ['name' => 'download'])Download</a>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <div class="empty">
            @include('partials.icon', ['name' => 'file', 'class' => 'icon-lg'])
            No materials yet. Speakers share them before or after their sessions.
        </div>
    @endforelse
@endsection
