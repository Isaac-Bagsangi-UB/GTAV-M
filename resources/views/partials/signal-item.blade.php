{{--
    One notification in the bell or on the notifications page. Mirrors the markup signal.js builds for live ones.
    Expects: $item (from SignalPresenter::present).
--}}
@php
    $icons = ['success' => 'check', 'pending' => 'clock', 'failure' => 'alert', 'critical' => 'alert', 'admin' => 'shield', 'security' => 'lock', 'announcement' => 'info', 'registration' => 'ticket', 'qr' => 'scan'];
@endphp
<li @class(['signal-item', 'signal-'.$item['kind'], 'is-unread' => ! $item['read']]) data-signal-id="{{ $item['id'] }}">
    <span class="signal-icon">@include('partials.icon', ['name' => $icons[$item['kind']] ?? 'info'])</span>
    <div class="signal-text">
        <strong class="signal-title">{{ $item['title'] }}</strong>
        @if ($item['body'])<p class="signal-body">{{ $item['body'] }}</p>@endif
        <p class="signal-meta">
            @if ($item['reference'])<span class="signal-ref">{{ $item['reference'] }}</span> · @endif
            <time datetime="{{ $item['created_at'] }}">{{ $item['ago'] }}</time>
            @if (! $item['read'])<span class="sr-only">, unread</span>@endif
        </p>
        @if ($item['action'])
            <form method="POST" action="{{ route('notifications.read', $item['id']) }}" class="signal-action-form" data-no-loading>
                @csrf
                <button class="signal-action" type="submit">{{ $item['action']['label'] }} @include('partials.icon', ['name' => 'arrow'])</button>
            </form>
        @endif
    </div>
</li>
