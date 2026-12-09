@extends('layouts.app')

@section('title', 'Compare accounts')
@section('noindex', '1')

@use('App\Models\DuplicateReview')
@use('App\Support\DuplicateAccounts')

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Users' => route('admin.users.index'), 'Possible duplicates' => route('admin.users.duplicates'), 'Compare' => null]])
            <h1>Compare accounts #{{ $first->id }} and #{{ $second->id }}</h1>
            @if ($finding)
                <span class="badge um-class um-class-{{ $finding['classification'] }}">{{ DuplicateAccounts::CLASSIFICATIONS[$finding['classification']] }}</span>
            @else
                <span class="badge">Not flagged</span>
            @endif
        </div>
    </div>

    @if ($finding)
        <section class="card ua-card" aria-labelledby="um-why">
            <header class="ua-card-head"><h2 id="um-why">@include('partials.icon', ['name' => 'alert'])Why they were flagged</h2></header>
            <ul class="um-reasons">@foreach ($finding['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
            @if ($finding['context'])<p class="muted small">Also: {{ implode('; ', $finding['context']) }}. These describe the pair but do not prove anything on their own.</p>@endif
        </section>
    @endif

    <div class="um-compare">
        @foreach ($accounts as $account)
            @php($user = $account['user'])
            <section class="card ua-card um-compare-col" aria-label="Account #{{ $user->id }}">
                <header class="ua-card-head">
                    <h2><a href="{{ route('admin.users.show', $user) }}">{{ $user->name }}</a></h2>
                    @include('admin.users.partials.status-badge')
                </header>
                <dl class="um-compare-list">
                    <div><dt>User ID</dt><dd>#{{ $user->id }}</dd></div>
                    <div><dt>Email</dt><dd>{{ $user->email }}</dd></div>
                    <div><dt>Email verified</dt><dd>{{ $user->email_verified_at?->format('M j, Y') ?? 'Not yet' }}</dd></div>
                    <div><dt>Role</dt><dd>{{ $user->roleLabel() }}</dd></div>
                    <div><dt>Chapter</dt><dd>{{ $user->chapter?->name ?? '—' }}</dd></div>
                    <div><dt>Company</dt><dd>{{ $user->company ?: '—' }}</dd></div>
                    <div><dt>Phone</dt><dd>{{ $user->phone ?: '—' }}</dd></div>
                    <div><dt>Created</dt><dd>{{ $user->created_at?->format('M j, Y g:i A') ?? '—' }}{{ $user->inviter ? ' by '.$user->inviter->name : '' }}</dd></div>
                    <div><dt>Last sign-in</dt><dd>{{ $account['lastSignIn'] ? \Illuminate\Support\Carbon::parse($account['lastSignIn'])->diffForHumans() : 'Never' }}</dd></div>
                </dl>
                <h3 class="um-subhead">Records linked to this account</h3>
                <dl class="um-footprint">
                    @foreach ($account['footprint'] as $label => $count)
                        <div @class(['is-zero' => $count === 0])><dt>{{ $label }}</dt><dd>{{ number_format($count) }}</dd></div>
                    @endforeach
                </dl>
                <h3 class="um-subhead">Recent history</h3>
                @if ($account['history']->isEmpty())
                    <p class="muted small">Nothing recorded.</p>
                @else
                    <ol class="um-history">
                        @foreach ($account['history'] as $entry)
                            <li><span class="um-history-when">{{ $entry->created_at->format('M j, Y') }}</span>
                                <span>{{ \App\Models\AuditLog::ACTIONS[$entry->action] ?? $entry->action }} <span class="muted small">by {{ $entry->user?->name ?? 'the system' }}</span></span></li>
                        @endforeach
                    </ol>
                @endif
            </section>
        @endforeach
    </div>

    <form class="card ua-card um-review" method="POST" action="{{ route('admin.users.duplicates.review', [$first, $second]) }}"
          data-confirm="Save this decision about accounts #{{ $first->id }} and #{{ $second->id }}? If you chose to deactivate one, it is signed out at once (nothing is deleted)." data-confirm-action="Save decision">
        @csrf
        <header class="ua-card-head"><h2>@include('partials.icon', ['name' => 'shield'])Your decision</h2></header>
        <p class="muted small">Verify ownership before deciding: ask the people involved (for example, write to both addresses) and compare the records above.
            Merging accounts is not supported, so registrations, payments and history always stay with the account that made them.</p>
        @if ($finding && $finding['review'])
            <p class="muted small">Current decision: <strong>{{ DuplicateReview::DECISIONS[$finding['review']->decision] }}</strong>, by {{ $finding['review']->reviewer?->name ?? 'an administrator' }} on {{ $finding['review']->updated_at->format('M j, Y') }}. Saving replaces it.</p>
        @endif

        <fieldset class="field um-choice">
            <legend>Decision</legend>
            <label class="check"><input type="radio" name="decision" value="{{ DuplicateReview::CONFIRMED }}" required @checked(old('decision') === DuplicateReview::CONFIRMED)> Confirmed duplicate: both accounts belong to the same person</label>
            <label class="check"><input type="radio" name="decision" value="{{ DuplicateReview::SEPARATE }}" @checked(old('decision') === DuplicateReview::SEPARATE)> Not a duplicate: these are different people</label>
            @error('decision') <div class="error">{{ $message }}</div> @enderror
        </fieldset>

        <div class="field">
            <label for="note">How you verified it</label>
            <textarea id="note" name="note" rows="3" minlength="5" maxlength="1000" required placeholder="For example: confirmed by phone; the second address was a typo">{{ old('note') }}</textarea>
            @error('note') <div class="error">{{ $message }}</div> @enderror
        </div>

        <div class="field">
            <label for="deactivate_id">Resolve a confirmed duplicate (optional)</label>
            <select id="deactivate_id" name="deactivate_id" aria-describedby="deactivate-hint">
                <option value="">Keep both accounts as they are</option>
                @foreach ($accounts as $account)
                    @unless ($account['user']->is(auth()->user()) || $account['user']->isDeactivated())
                        <option value="{{ $account['user']->id }}" @selected((int) old('deactivate_id') === $account['user']->id)>Deactivate #{{ $account['user']->id }} ({{ $account['user']->email }})</option>
                    @endunless
                @endforeach
            </select>
            <div class="hint" id="deactivate-hint">Only with “Confirmed duplicate”. The account is deactivated, never deleted: everything it holds stays, and it can be reactivated.</div>
            @error('deactivate_id') <div class="error">{{ $message }}</div> @enderror
            @error('reason') <div class="error">{{ $message }}</div> @enderror
            @error('role') <div class="error">{{ $message }}</div> @enderror
        </div>

        <div class="actions">
            <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'check'])Save decision</button>
            <a class="btn btn-ghost" href="{{ route('admin.users.duplicates') }}">Back to the list</a>
        </div>
    </form>
@endsection
