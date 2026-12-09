<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Which account this page was built for (empty for a visitor): app.js re-checks it when Back or Forward restores
         the page from memory, so a guest page is never shown to someone who has since signed in, and the reverse. --}}
    <meta name="session-user" content="{{ auth()->id() }}" data-status-url="{{ route('session.status') }}">
    @php
        $pageTitle = trim($__env->yieldContent('title', 'Events')) . ' · GTAV-M';
        $pageDescription = trim($__env->yieldContent('description', 'GTAV-M, the Global Trade Association Events Manager: register for regional expos, technical summits and training workshops, download your QR entry pass and your certificates.'));
    @endphp
    <title>{{ $pageTitle }}</title>
    <meta name="description" content="{{ $pageDescription }}">
    <meta name="theme-color" content="#0F0F0F">
    <link rel="canonical" href="{{ url()->current() }}">
    @hasSection('noindex')
        <meta name="robots" content="noindex, nofollow">
    @endif

    {{-- Social sharing preview --}}
    <meta property="og:site_name" content="GTAV-M">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $pageDescription }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ asset('images/og-image.jpg') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="GTAV-M, Global Trade Association Events Manager">
    <meta name="twitter:card" content="summary_large_image">

    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="48x48">
    <link rel="icon" type="image/png" href="{{ asset('images/favicon-32.png') }}" sizes="32x32">
    <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">

    {{-- Fonts are self-hosted: no third-party request, and the two main faces start loading at once. --}}
    <link rel="preload" href="{{ asset('fonts/inter-latin.woff') }}" as="font" type="font/woff" crossorigin>
    <link rel="preload" href="{{ asset('fonts/cormorant-garamond-latin.woff') }}" as="font" type="font/woff" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=109">
    <script src="{{ asset('js/app.js') }}?v=32" defer></script>
    @auth
        {{-- Live notifications ("Signal"). Echo and pusher-js are only loaded when the site runs a Reverb server;
             without it, signal.js keeps the bell current by polling the notification feed. --}}
        @if (config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.key'))
            <script src="{{ asset('js/vendor/pusher.min.js') }}?v=8.6.0" defer></script>
            <script src="{{ asset('js/vendor/echo.min.js') }}?v=2.6.3" defer></script>
        @endif
        <script src="{{ asset('js/signal.js') }}?v=5" defer></script>
    @endauth
    @auth
        {{-- Applies the folded sidebar before the first paint, so it does not open and then snap shut. --}}
        {{-- Folded when the person chose it, or by default on screens narrower than 1280 px until they unfold it. --}}
        <script nonce="{{ Vite::cspNonce() }}">try { var sidebarSetting = localStorage.getItem('gtavm.sidebar'); if (sidebarSetting === 'collapsed' || (sidebarSetting === null && window.innerWidth < 1280)) document.documentElement.classList.add('sidebar-collapsed'); } catch (e) {}</script>
    @endauth
    @stack('head')
</head>
<body @class(['has-sidebar' => auth()->check()])>
    <a class="skip-link" href="#main">Skip to main content</a>
    <div class="progress" id="progress" aria-hidden="true"></div>

    @if (! empty($showIntro))
        {{-- Brand intro on the first home-page visit of a session. Pure CSS: it fades by itself and never blocks clicks. --}}
        <div class="intro" aria-hidden="true">
            <img src="{{ asset('images/logo.webp') }}" width="720" height="391" alt="">
        </div>
    @endif

    @php
        $me = auth()->user();
        // [label, route, active pattern, icon]. Signed-in people get them in the left sidebar, grouped; guests in the top bar.
        $groups = [];
        // Labels say whose records each page holds: an administrator manages every chapter, a manager their own.
        if ($me && $me->hasRole('admin', 'chapter_manager')) {
            $groups['Manage'] = [
                ['Dashboard', 'manage.dashboard', 'manage.dashboard', 'grid'],
                [$me->isAdmin() ? 'Event management' : 'My chapter events', 'manage.events.index', 'manage.events.*', 'calendar'],
                ['Payments', 'manage.payments.index', 'manage.payments.*', 'card'],
                [$me->isAdmin() ? 'Reports' : 'Chapter reports', 'manage.reports.index', 'manage.reports.*', 'chart'],
            ];
        }
        if ($me && $me->isAdmin()) {
            $groups['Administration'] = [
                ['Chapters', 'admin.chapters.index', 'admin.chapters.*', 'building'],
                ['Participation', 'admin.matrix', 'admin.matrix', 'layers'],
                ['User management', 'admin.users.index', 'admin.users.*', 'users'],
                ['Audit logs', 'admin.audit-log', 'admin.audit-log*', 'list'],
            ];
        }
        $mine = [];
        if ($me && $me->hasRole('gate_staff')) {
            $mine[] = ['Scanner', 'gate.scanner', 'gate.scanner', 'scan'];
            $mine[] = ['Assigned events', 'gate.events', 'gate.events', 'calendar'];
        }
        if ($me && $me->hasRole('speaker')) {
            $mine[] = ['Dashboard', 'speaker.dashboard', 'speaker.dashboard', 'grid'];
            $mine[] = ['My assigned events', 'speaker.events', 'speaker.events', 'calendar'];
            $mine[] = ['My sessions', 'speaker.sessions', 'speaker.sessions*', 'mic'];
            $mine[] = ['Workshop materials', 'speaker.materials', 'speaker.materials', 'file'];
            $mine[] = ['My certificates', 'speaker.certificates', 'speaker.certificates', 'star'];
        }
        if ($me && $me->hasRole('attendee')) {
            $mine[] = ['Dashboard', 'attendee.dashboard', 'attendee.dashboard', 'grid'];
            $mine[] = ['My registrations', 'registrations.index', 'registrations.*', 'list'];
            $mine[] = ['My tickets', 'attendee.tickets', 'attendee.tickets', 'ticket'];
            $mine[] = ['My certificates', 'attendee.certificates', 'attendee.certificates', 'star'];
            $mine[] = ['Workshop materials', 'attendee.materials', 'attendee.materials', 'file'];
        }
        if ($mine) {
            $groups['My events'] = $mine;
        }
        if ($mine && $me->hasRole('gate_staff')) {
            $groups = ['Gate operations' => $mine];
            $mine = [];
        }
        if ($me && $me->hasRole('speaker')) {
            $groups = ['Speaker portal' => $mine];
        }
        // Every visitor can browse the public event feed; it marks each user's own events. Gate staff and guest speakers
        // work from their assigned events only, so they get no catalog.
        if (! $me || ! $me->hasRole('gate_staff', 'speaker')) {
            $groups['Discover'] = [['Browse events', 'events.index', 'events.*', 'compass']];
        }
        if ($me && $me->hasRole('attendee')) {
            $groups['Account'] = [['My profile', 'profile.edit', 'profile.*', 'user'], ['Notifications', 'notifications.index', 'notifications.*', 'bell']];
        }
        if ($me && $me->hasRole('speaker')) {
            $groups['Account'] = [['Notifications', 'notifications.index', 'notifications.*', 'bell'], ['My profile', 'profile.edit', 'profile.*', 'user']];
        }
        if (! $me) {
            $groups['Discover'][] = ['Contact', 'contact', 'contact', 'mail'];
            $groups['Discover'][] = ['Log in', 'login', 'login', 'user'];
        }
    @endphp

    @auth
        {{-- Signed in: the menu is a sidebar on the left (an icon rail that unfolds from 768 px; a sliding drawer on phones, opened by the Menu button). --}}
        <aside class="sidebar" id="nav-links" data-wide="(min-width: 768px)" aria-label="Main menu">
            <div class="sidebar-top">
                <a class="sidebar-brand" href="{{ route('home') }}">
                    <img src="{{ asset('images/logo-nav-1x.webp') }}"
                         srcset="{{ asset('images/logo-nav-1x.webp') }} 1x, {{ asset('images/logo-nav.webp') }} 2x"
                         width="150" height="68" alt="GTAV-M home">
                </a>
                {{-- Folds the sidebar down to its icons and back (tablets and up); the choice is remembered on this device. --}}
                <button class="sidebar-collapse" type="button" data-sidebar-collapse aria-controls="nav-links" aria-expanded="true">
                    @include('partials.icon', ['name' => 'prev'])<span class="sr-only">Collapse menu</span>
                </button>
            </div>
            <nav class="sidebar-nav" aria-label="Main">
                @foreach ($groups as $groupLabel => $links)
                    <div class="sidebar-group">
                        <p class="sidebar-label">{{ $groupLabel }}</p>
                        @foreach ($links as [$label, $routeName, $pattern, $icon])
                            @php
                                $isCurrent = request()->routeIs($pattern);
                            @endphp
                            <a href="{{ route($routeName) }}" @class(['sidebar-link', 'active' => $isCurrent]) data-tip="{{ $label }}" @if ($isCurrent) aria-current="page" @endif>
                                @include('partials.icon', ['name' => $icon])<span>{{ $label }}</span>
                            </a>
                        @endforeach
                    </div>
                @endforeach
            </nav>
            <div class="sidebar-help">
                <span class="sidebar-help-icon">@include('partials.icon', ['name' => 'help'])</span>
                <strong>Need a hand?</strong>
                <p>Questions about an event, a pass or a certificate? The events team replies within one working day.</p>
                <a class="btn btn-sm" href="{{ route('contact') }}">Contact us @include('partials.icon', ['name' => 'arrow'])</a>
            </div>
            <a class="sidebar-link sidebar-help-mini" href="{{ route('contact') }}" data-tip="Contact us">@include('partials.icon', ['name' => 'help'])<span>Contact us</span></a>

        </aside>
        <button class="sidebar-scrim" type="button" data-nav-scrim tabindex="-1" aria-hidden="true"></button>
    @endauth

    <div class="app-main">
    <header @class(['nav', 'topbar' => $me])>
        <div class="container nav-bar">
            <a class="brand" href="{{ route('home') }}">
                <img src="{{ asset('images/logo-nav-1x.webp') }}"
                     srcset="{{ asset('images/logo-nav-1x.webp') }} 1x, {{ asset('images/logo-nav.webp') }} 2x"
                     width="150" height="68" alt="GTAV-M home">
            </a>

            <button class="nav-toggle" type="button" id="nav-toggle" aria-controls="nav-links" aria-expanded="false">
                <span class="nav-toggle-bars" aria-hidden="true"></span>
                <span class="nav-toggle-text">Menu</span>
            </button>

            @guest
                <nav class="nav-links" id="nav-links" aria-label="Main">
                    @foreach ($groups['Discover'] as [$label, $routeName, $pattern])
                        @php
                            $isCurrent = request()->routeIs($pattern);
                        @endphp
                        <a href="{{ route($routeName) }}" @class(['active' => $isCurrent]) @if ($isCurrent) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                    <a class="nav-cta" href="{{ route('register') }}">Create account</a>
                </nav>
            @endguest

            {{-- The signed-in person, at the right end of the bar: a round photo (or person icon). It folds open to show who is
                 signed in, with My profile and Log out; it closes again on a second click, a click elsewhere or Escape. --}}
            @auth
                @php
                    $bellItems = $me->notifications()->limit(6)->get()->map(fn ($n) => \App\Support\SignalPresenter::present($n));
                    $bellUnread = $me->unreadNotifications()->count();
                @endphp
                {{-- Notification bell. Works without JavaScript (the latest six and a link to all); signal.js keeps it live. --}}
                <details class="signal-bell" data-signal-bell>
                    <summary class="signal-bell-toggle" aria-label="Notifications{{ $bellUnread ? ', '.$bellUnread.' unread' : '' }}" data-signal-bell-label>
                        @include('partials.icon', ['name' => 'bell'])
                        <span class="signal-bell-count" data-signal-count @if (! $bellUnread) hidden @endif aria-hidden="true">{{ $bellUnread > 99 ? '99+' : $bellUnread }}</span>
                    </summary>
                    <div class="signal-bell-panel" role="region" aria-label="Latest notifications">
                        <div class="signal-bell-head">
                            <strong>Notifications</strong>
                            <form method="POST" action="{{ route('notifications.read-all') }}" data-no-loading data-signal-read-all>
                                @csrf
                                <button class="link-button" type="submit">Mark all read</button>
                            </form>
                        </div>
                        <ul class="signal-list" data-signal-list>
                            @forelse ($bellItems as $item)
                                @include('partials.signal-item', ['item' => $item])
                            @empty
                                <li class="signal-empty">You are all caught up.</li>
                            @endforelse
                        </ul>
                        <a class="signal-bell-all" href="{{ route('notifications.index') }}">See all notifications @include('partials.icon', ['name' => 'arrow'])</a>
                    </div>
                </details>
                <details class="nav-profile" data-nav-profile>
                    <summary class="nav-profile-toggle" aria-label="Account menu for {{ $me->name }}">
                        @include('partials.avatar', ['user' => $me, 'size' => 'sm'])
                        <span class="nav-profile-name">
                            <strong>Hi, {{ collect(explode(' ', $me->name))->first(fn ($word) => ! str_ends_with($word, '.')) ?? $me->name }}</strong>
                            <em>{{ $me->roleLabel() }}</em>
                        </span>
                        @include('partials.icon', ['name' => 'chevron', 'class' => 'nav-profile-chevron'])
                    </summary>
                    <div class="nav-profile-panel">
                        <div class="nav-profile-who">
                            @include('partials.avatar', ['user' => $me, 'size' => 'md'])
                            <div>
                                <strong>{{ $me->name }}</strong>
                                <span>{{ $me->roleLabel() }}@if ($me->chapter) · {{ $me->chapter->code }}@endif</span>
                                <span>{{ $me->email }}</span>
                            </div>
                        </div>
                        <a @class(['nav-profile-item', 'active' => request()->routeIs('profile.*')]) href="{{ route('profile.edit') }}">@include('partials.icon', ['name' => 'user'])My profile</a>
                        <form method="POST" action="{{ route('logout') }}" data-no-loading data-logout>
                            @csrf
                            <button class="nav-profile-item" type="submit">@include('partials.icon', ['name' => 'logout'])Log out</button>
                        </form>
                    </div>
                </details>
            @endauth
        </div>
    </header>

    @yield('hero')

    <main class="container page" id="main" tabindex="-1">
        @if (session('success'))
            <div class="flash flash-success" role="status">{{ session('success') }}</div>
        @endif
        @if (session('status'))
            <div class="flash flash-success" role="status">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="flash flash-error" role="alert">{{ session('error') }}</div>
        @endif

        @yield('content')
    </main>
    @stack('fab')

    <footer class="footer">
        <div class="container footer-inner">
            <a class="footer-brand" href="{{ route('home') }}">
                <img src="{{ asset('images/logo-nav-1x.webp') }}"
                     srcset="{{ asset('images/logo-nav-1x.webp') }} 1x, {{ asset('images/logo-nav.webp') }} 2x"
                     width="150" height="68" alt="GTAV-M home" loading="lazy">
            </a>
            <nav class="footer-links" aria-label="Footer">
                @unless ($me?->hasRole('gate_staff', 'speaker'))
                    <a href="{{ route('events.index') }}">Browse events</a>
                @endunless
                <a href="{{ route('contact') }}">Contact</a>
                <a href="{{ route('privacy') }}">Privacy Policy</a>
                <a href="{{ route('terms') }}">Terms &amp; Conditions</a>
            </nav>
            <p class="footer-note">&copy; {{ date('Y') }} Global Trade Association Events Manager</p>
        </div>
    </footer>
    </div>

    {{-- One shared confirmation dialog, opened by any form that has a data-confirm attribute. --}}
    <dialog class="dialog" id="confirm-dialog" aria-labelledby="confirm-title" aria-describedby="confirm-message">
        <h2 id="confirm-title">Please confirm</h2>
        <p id="confirm-message"></p>
        <div class="actions">
            <button class="btn" type="button" id="confirm-cancel">@include('partials.icon', ['name' => 'back'])Go back</button>
            <button class="btn btn-danger" type="button" id="confirm-ok">Yes, continue</button>
        </div>
    </dialog>

    @auth
        {{-- Live regions for notifications: polite for routine updates, assertive only for urgent ones. Toasts are
             shown in the visual stack; the text is announced here, so screen readers hear it once and focus never moves. --}}
        <section class="signal-stack" data-signal-stack aria-label="Live updates"></section>
        <div class="sr-only" role="status" aria-live="polite" aria-atomic="true" data-signal-polite></div>
        <div class="sr-only" role="alert" aria-live="assertive" aria-atomic="true" data-signal-assertive></div>
        @php
            $reverbOn = config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.key');
            $signalConfig = [
                'user' => $me->id,
                'feed' => route('notifications.feed'),
                'since' => now()->toIso8601String(),
                'sound' => \App\Support\NotificationPreferences::for($me)['sound'],
                'desktop' => \App\Support\NotificationPreferences::for($me)['desktop'],
                'readUrl' => route('notifications.read', ['notification' => '__ID__']),
                'echo' => $reverbOn ? [
                    'key' => config('broadcasting.connections.reverb.key'),
                    'host' => config('broadcasting.connections.reverb.options.host'),
                    'port' => (int) config('broadcasting.connections.reverb.options.port'),
                    'scheme' => config('broadcasting.connections.reverb.options.scheme'),
                    'authEndpoint' => url('/broadcasting/auth'),
                ] : null,
            ];
        @endphp
        <script type="application/json" id="signal-config">@json($signalConfig)</script>
    @endauth
    @stack('scripts')
</body>
</html>
