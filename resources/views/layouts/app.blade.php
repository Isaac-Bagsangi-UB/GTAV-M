<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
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
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=80">
    <script src="{{ asset('js/app.js') }}?v=24" defer></script>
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
            $mine[] = ['Assigned events', 'gate.scanner', 'gate.*', 'scan'];
        }
        if ($me && $me->hasRole('speaker')) {
            $mine[] = ['Assigned events', 'speaker.sessions', 'speaker.*', 'mic'];
        }
        if ($me && $me->hasRole('attendee')) {
            $mine[] = ['My registrations', 'registrations.index', 'registrations.*', 'ticket'];
        }
        if ($mine) {
            $groups['My events'] = $mine;
        }
        // Every visitor can browse the public event feed; it marks each user's own events.
        $groups['Discover'] = [['Browse events', 'events.index', 'events.*', 'compass']];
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
                        <form method="POST" action="{{ route('logout') }}" data-no-loading>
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
                <a href="{{ route('events.index') }}">Browse events</a>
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

    @stack('scripts')
</body>
</html>
