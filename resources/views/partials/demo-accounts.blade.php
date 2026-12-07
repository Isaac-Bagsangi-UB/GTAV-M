{{--
    Demo accounts under the log-in form, local environment only. Folded until opened;
    each account fills in the form in one click (app.js, data-demo-email).
--}}
<details class="demo-panel">
    <summary>
        @include('partials.icon', ['name' => 'users'])
        <span class="demo-panel-title">Demo Accounts &amp; Test Credentials</span>
        <span class="badge badge-not_open">Local only</span>
        <span class="filter-panel-chevron" aria-hidden="true"></span>
    </summary>
    <div class="demo-panel-body">
        <p class="muted small">Local development accounts. Pick a role to fill in the form; every demo password is <span class="mono">password</span>.</p>
        <div class="demo-grid">
            @foreach ([
                ['Administrator', 'admin@gtavm.test', 'shield'],
                ['Chapter manager', 'manager.apac@gtavm.test', 'chart'],
                ['Attendee', 'attendee@gtavm.test', 'ticket'],
                ['Speaker', 'speaker@gtavm.test', 'mic'],
                ['Gate staff', 'gate.apac@gtavm.test', 'scan'],
            ] as [$role, $email, $icon])
                <button class="demo-account" type="button" data-demo-email="{{ $email }}">
                    @include('partials.icon', ['name' => $icon])
                    <strong>{{ $role }}</strong>
                    <span class="mono">{{ $email }}</span>
                </button>
            @endforeach
        </div>
    </div>
</details>
