{{--
    The latest audit entries for this event: who changed what, and when, including automatic stage changes.
    Expects: $event, $history (AuditLog entries, newest first).
--}}
<section class="card lc-history" aria-labelledby="lc-history-title">
    <header class="ua-card-head">
        <h2 id="lc-history-title">@include('partials.icon', ['name' => 'clock'])Event history</h2>
        @if (auth()->user()->isAdmin())
            <a class="btn btn-ghost btn-sm" href="{{ route('admin.audit-log', ['q' => $event->title]) }}">Full audit log @include('partials.icon', ['name' => 'arrow'])</a>
        @endif
    </header>
    @if ($history->isEmpty())
        <p class="muted small">No recorded changes yet.</p>
    @else
        <ol class="lc-timeline">
            @foreach ($history as $entry)
                <li>
                    <time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->format('M j, Y g:i A') }}</time>
                    <div>
                        <strong>{{ $entry->actionLabel() }}</strong>
                        @if ($entry->status !== \App\Models\AuditLog::SUCCESS)
                            <span class="badge badge-cancelled">{{ $entry->statusLabel() }}</span>
                        @endif
                        <div class="muted small">{{ $entry->description }}</div>
                        <div class="muted small">{{ $entry->user?->name ?? 'System (automatic)' }}</div>
                    </div>
                </li>
            @endforeach
        </ol>
    @endif
</section>
