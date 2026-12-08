@extends('layouts.app')

@section('title', 'Notifications')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Your account</div>
            <h1>Notifications</h1>
            <p class="muted">Updates about your registrations, payments, events and account. Each one is kept here, so nothing is lost if you were offline.</p>
        </div>
        @if ($unread > 0)
            <form method="POST" action="{{ route('notifications.read-all') }}">
                @csrf
                <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'check'])Mark all {{ $unread }} as read</button>
            </form>
        @endif
    </div>

    <nav class="seg-tabs" aria-label="Which notifications">
        <a @class(['seg-tab', 'is-active' => $filter === 'all']) href="{{ route('notifications.index') }}" @if ($filter === 'all') aria-current="page" @endif>All</a>
        <a @class(['seg-tab', 'is-active' => $filter === 'unread']) href="{{ route('notifications.index', ['show' => 'unread']) }}" @if ($filter === 'unread') aria-current="page" @endif>
            Unread @if ($unread > 0)<span class="seg-count">{{ $unread }}</span>@endif
        </a>
    </nav>

    @if ($notifications->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'bell', 'class' => 'icon-lg'])
            {{ $filter === 'unread' ? 'You have read everything.' : 'No notifications yet. Updates about your events will appear here.' }}
        </div>
    @else
        <ul class="signal-list signal-list-page" data-signal-page>
            @foreach ($notifications as $item)
                @include('partials.signal-item', ['item' => $item])
            @endforeach
        </ul>
        {{ $notifications->links() }}
    @endif
@endsection
