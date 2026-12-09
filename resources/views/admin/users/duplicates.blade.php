@extends('layouts.app')

@section('title', 'Possible duplicates')
@section('noindex', '1')

@use('App\Support\DuplicateAccounts')

@section('content')
    @include('admin.users.partials.header')

    <p class="muted um-intro">
        Accounts are flagged when they share an email address, or when a similar name comes with other matching details
        (company, phone, a near-identical email address, conflicting chapters). A name alone never flags an account.
        Nothing here is changed automatically: compare the two records, check with the people, then record your decision.
    </p>

    <nav class="seg-tabs um-subtabs" aria-label="Duplicate review status">
        @foreach (DuplicateAccounts::CLASSIFICATIONS as $value => $label)
            <a @class(['seg-tab', 'is-active' => $view === $value]) href="{{ route('admin.users.duplicates', $value === DuplicateAccounts::POSSIBLE ? [] : ['view' => $value]) }}" @if ($view === $value) aria-current="page" @endif>
                {{ $label }}@if (($classificationCounts[$value] ?? 0) > 0)<span class="seg-count">{{ $classificationCounts[$value] }}</span>@endif
            </a>
        @endforeach
    </nav>

    @if ($pairs->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'check', 'class' => 'icon-lg'])
            {{ match ($view) { DuplicateAccounts::POSSIBLE => 'No accounts need review.', 'confirmed' => 'No confirmed duplicates.', default => 'No pairs marked as separate people yet.' } }}
        </div>
    @else
        <div class="um-pairs">
            @foreach ($pairs as $pair)
                <article class="card um-pair">
                    <header class="um-pair-head">
                        <span class="badge um-class um-class-{{ $pair['classification'] }}">{{ DuplicateAccounts::CLASSIFICATIONS[$pair['classification']] }}</span>
                        @if ($pair['strong'] && $pair['classification'] === DuplicateAccounts::POSSIBLE)<span class="badge um-strong">Same email</span>@endif
                        <a class="btn btn-sm btn-primary" href="{{ route('admin.users.duplicates.compare', [$pair['first'], $pair['second']]) }}">{{ $pair['review'] ? 'View review' : 'Compare and review' }}</a>
                    </header>
                    <div class="um-pair-accounts">
                        @foreach ([$pair['first'], $pair['second']] as $account)
                            <div class="um-pair-account">
                                <a class="um-user-name" href="{{ route('admin.users.show', $account) }}">{{ $account->name }}</a>
                                <div class="um-user-meta"><span class="um-id">#{{ $account->id }}</span><span>{{ $account->email }}</span></div>
                                <div class="um-pair-facts">{{ $account->roleLabel() }}{{ $account->chapter ? ' · '.$account->chapter->name : '' }} · @include('admin.users.partials.status-badge', ['user' => $account])</div>
                            </div>
                        @endforeach
                    </div>
                    <div class="um-pair-why">
                        <h3>Why it was flagged</h3>
                        <ul class="um-reasons">@foreach ($pair['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
                        @if ($pair['context'])
                            <p class="muted small">Also: {{ implode('; ', $pair['context']) }}.</p>
                        @endif
                        @if ($pair['review'])
                            <p class="muted small">Decided by {{ $pair['review']->reviewer?->name ?? 'an administrator' }} on {{ $pair['review']->updated_at->format('M j, Y') }}: “{{ $pair['review']->note }}”</p>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif

    @if ($invitationFindings->isNotEmpty())
        <h2 class="um-section-title">Invitations to check</h2>
        <div class="table-wrap">
            <table class="table um-table">
                <thead><tr><th>Invitation</th><th>Why it was flagged</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    @foreach ($invitationFindings as $finding)
                        <tr>
                            <td class="um-user"><strong>{{ $finding['invitation']->name }}</strong>
                                <div class="um-user-meta"><span>{{ $finding['invitation']->email }}</span></div>
                                <span class="badge um-invite um-invite-{{ $finding['invitation']->currentStatus() }}">{{ $finding['invitation']->statusLabel() }}</span></td>
                            <td data-label="Why"><ul class="um-reasons">@foreach ($finding['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach</ul></td>
                            <td class="right"><div class="row-actions">
                                <a class="btn btn-sm" href="{{ route('admin.invitations.show', $finding['invitation']) }}">View invitation</a>
                                @if ($finding['account'])<a class="btn btn-sm btn-ghost" href="{{ route('admin.users.show', $finding['account']) }}">View account #{{ $finding['account']->id }}</a>@endif
                            </div></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
