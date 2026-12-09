{{-- User Management: title, summary cards (real counts) and the four tabs. Expects $summary, $tabCounts and $tab. --}}
<div class="page-head">
    <div>
        <div class="eyebrow">Administration</div>
        <h1>User management</h1>
        <p class="muted">Invite people, assign roles and chapters, and keep one account per person. Accounts are never deleted: suspending or deactivating keeps every registration, payment and record.</p>
    </div>
    <a class="btn btn-primary has-fab" href="{{ route('admin.invitations.create') }}">@include('partials.icon', ['name' => 'mail'])Invite user</a>
</div>
@include('partials.fab', ['href' => route('admin.invitations.create'), 'label' => 'Invite user'])

<div class="stat-grid um-stats">
    @foreach ($summary as $label => $value)
        <div @class(['stat', 'accent' => $loop->first])>
            <div class="stat-label">{{ $label }}</div>
            <div class="stat-value">{{ number_format($value) }}</div>
        </div>
    @endforeach
</div>

@php
    $tabs = [
        'users' => ['All users', route('admin.users.index')],
        'invitations' => ['Invitations', route('admin.invitations.index')],
        'duplicates' => ['Possible duplicates', route('admin.users.duplicates')],
        'deactivated' => ['Deactivated accounts', route('admin.users.deactivated')],
    ];
@endphp
<nav class="seg-tabs um-tabs" aria-label="User management">
    @foreach ($tabs as $key => [$label, $href])
        <a @class(['seg-tab', 'is-active' => $tab === $key]) href="{{ $href }}" @if ($tab === $key) aria-current="page" @endif>
            {{ $label }}
            @if (($tabCounts[$key] ?? 0) > 0)<span @class(['seg-count', 'seg-count-alert' => $key === 'duplicates'])>{{ number_format($tabCounts[$key]) }}</span>@endif
        </a>
    @endforeach
</nav>

@include('admin.users.partials.action-errors')
