{{--
    The full detail of one audit entry. Loaded into the details dialog on the Audit Logs page,
    and shown inside its own page (admin/audit-log-show) when JavaScript is off.
    Expects: $log (App\Models\AuditLog with its user loaded).
--}}
@php
    $old = $log->old_values ?? [];
    $new = $log->new_values ?? [];
    $fields = array_values(array_unique([...array_keys($old), ...array_keys($new)]));
    $show = function (mixed $value): string {
        return match (true) {
            $value === null || $value === '' => '—',
            is_bool($value) => $value ? 'Yes' : 'No',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };
    };
@endphp
<div class="al-detail">
    <div class="al-detail-top">
        <span class="al-status al-status-{{ $log->status }}">{{ $log->statusLabel() }}</span>
        <span class="al-detail-id">Entry #{{ $log->id }}</span>
    </div>
    <p class="al-detail-desc">{{ $log->description }}</p>

    <dl class="al-detail-grid">
        <div><dt>Audit log ID</dt><dd class="mono">#{{ $log->id }}</dd></div>
        <div>
            <dt>Date and time</dt>
            <dd>
                <time datetime="{{ $log->created_at?->toIso8601String() }}">{{ $log->created_at?->format('M j, Y · g:i:s A') }}</time>
                <span class="muted small">{{ config('app.timezone') }}</span>
            </dd>
        </div>
        <div>
            <dt>User</dt>
            <dd>
                {{ $log->user?->name ?? 'Guest (not signed in)' }}
                @if ($log->user)
                    <span class="muted small">{{ $log->user->email }}</span>
                @endif
            </dd>
        </div>
        <div><dt>Role at the time</dt><dd>{{ $log->roleLabel() }}</dd></div>
        <div><dt>Action</dt><dd>{{ $log->actionLabel() }} <span class="mono muted small">{{ $log->action }}</span></dd></div>
        <div><dt>Module</dt><dd>{{ $log->moduleLabel() }}</dd></div>
        <div class="al-detail-wide"><dt>Affected record</dt><dd>{{ $log->subjectSummary() ?? '—' }}</dd></div>
        <div><dt>IP address</dt><dd class="mono">{{ $log->ip_address ?? '—' }}</dd></div>
        <div>
            <dt>Browser</dt>
            <dd>
                {{ $log->browserSummary() ?? '—' }}
                @if ($log->user_agent)
                    <span class="muted small al-agent" title="{{ $log->user_agent }}">{{ $log->user_agent }}</span>
                @endif
            </dd>
        </div>
    </dl>

    <section class="al-changes" aria-label="Changes">
        <h3>@include('partials.icon', ['name' => 'layers'])Changes</h3>
        @if ($fields === [])
            <p class="muted small">This activity did not change any recorded values.</p>
        @else
            <table class="al-diff">
                <thead>
                    <tr><th scope="col">Field</th><th scope="col">Previous value</th><th scope="col">New value</th></tr>
                </thead>
                <tbody>
                    @foreach ($fields as $field)
                        @php
                            $before = array_key_exists($field, $old) ? $show($old[$field]) : '—';
                            $after = array_key_exists($field, $new) ? $show($new[$field]) : '—';
                        @endphp
                        <tr @class(['is-changed' => $before !== $after])>
                            <th scope="row">{{ Str::headline($field) }}</th>
                            <td class="al-diff-old">{{ $before }}</td>
                            <td class="al-diff-new">{{ $after }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</div>
