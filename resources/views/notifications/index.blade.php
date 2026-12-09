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

    <div class="signal-filters">
        <nav class="seg-tabs" aria-label="Which notifications">
            <a @class(['seg-tab', 'is-active' => $filter === 'all']) href="{{ route('notifications.index', array_filter(['category' => $category])) }}" @if ($filter === 'all') aria-current="page" @endif>All</a>
            <a @class(['seg-tab', 'is-active' => $filter === 'unread']) href="{{ route('notifications.index', array_filter(['show' => 'unread', 'category' => $category])) }}" @if ($filter === 'unread') aria-current="page" @endif>
                Unread @if ($unread > 0)<span class="seg-count">{{ $unread }}</span>@endif
            </a>
        </nav>
        <form method="GET" action="{{ route('notifications.index') }}" class="filters signal-category-form">
            @if ($filter === 'unread')<input type="hidden" name="show" value="unread">@endif
            <label for="signal-category" class="sr-only">Category</label>
            <select id="signal-category" name="category" data-auto-submit>
                <option value="">All categories</option>
                @foreach ($categories as $key => $info)
                    <option value="{{ $key }}" @selected($category === $key)>{{ $info['label'] }}</option>
                @endforeach
            </select>
            <noscript><button class="btn btn-sm" type="submit">Show</button></noscript>
        </form>
        <a class="btn btn-sm btn-ghost" href="{{ route('profile.edit') }}#notification-settings">@include('partials.icon', ['name' => 'bell'])Notification settings</a>
    </div>

    @if ($notifications->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'bell', 'class' => 'icon-lg'])
            {{ $category ? 'Nothing in '.strtolower($categories[$category]['label']).' yet.' : ($filter === 'unread' ? 'You have read everything.' : 'No notifications yet. Updates about your events will appear here.') }}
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
