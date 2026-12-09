/* GTAV-M Signal: live notifications, toasts, the bell, live seat counts and pending payment tracking.
 *
 * Notifications are always stored on the server first. This script only shows them:
 *  - live, over the person's private WebSocket channel (Laravel Echo + Reverb) when the site runs one;
 *  - otherwise, or while the connection is down, by polling /notifications/feed. When the socket first connects,
 *    and again on every reconnect, it catches up with the feed once, so nothing stored in between is missed. The
 *    feed cursor comes from the server's clock and overlaps a few seconds; every notification id is shown once.
 * A new notification updates the bell's count, gives the bell a short nudge, and (when the person chose them) plays
 * a soft chime and shows a desktop alert while the tab is in the background.
 * Routine updates are announced politely; only urgent ones (cancellations, security) use the assertive region.
 * Focus never moves. Motion follows prefers-reduced-motion (see app.css). */
(function () {
    'use strict';

    var configNode = document.getElementById('signal-config');
    if (!configNode) return;

    var config;
    try { config = JSON.parse(configNode.textContent); } catch (e) { return; }

    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var stack = document.querySelector('[data-signal-stack]');
    var polite = document.querySelector('[data-signal-polite]');
    var assertive = document.querySelector('[data-signal-assertive]');
    var bellList = document.querySelector('[data-signal-list]');
    var bellCount = document.querySelector('[data-signal-count]');
    var bellLabel = document.querySelector('[data-signal-bell-label]');

    var ICONS = {
        success: '<path d="M5.5 12.5l4.2 4.2L18.5 8"/>',
        pending: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        failure: '<path d="M12 4.2l8.6 15H3.4z"/><path d="M12 10v4.2M12 17v.1"/>',
        critical: '<path d="M12 4.2l8.6 15H3.4z"/><path d="M12 10v4.2M12 17v.1"/>',
        admin: '<path d="M12 3.5l7 2.8v5.2c0 4.3-3 7.7-7 9-4-1.3-7-4.7-7-9V6.3z"/>',
        security: '<rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5M12 14.5v2.5"/>',
        announcement: '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5.2M12 7.8v.1"/>',
        registration: '<path d="M4 7.5A1.5 1.5 0 0 1 5.5 6h13A1.5 1.5 0 0 1 20 7.5V10a2 2 0 0 0 0 4v2.5a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 16.5V14a2 2 0 0 0 0-4z"/>',
        qr: '<path d="M4 8V5.5A1.5 1.5 0 0 1 5.5 4H8M16 4h2.5A1.5 1.5 0 0 1 20 5.5V8M20 16v2.5a1.5 1.5 0 0 1-1.5 1.5H16M8 20H5.5A1.5 1.5 0 0 1 4 18.5V16M4 12h16"/>'
    };
    var TOAST_MS = 6500;
    var POLL_MS = 30000;

    /* ---- Duplicates: every id is shown once, across tabs and page loads of this session ---- */
    var seen = {};
    try { JSON.parse(sessionStorage.getItem('gtavm.signal.seen') || '[]').forEach(function (id) { seen[id] = true; }); } catch (e) {}
    document.querySelectorAll('[data-signal-id]').forEach(function (node) { seen[node.getAttribute('data-signal-id')] = true; });

    function remember(id) {
        seen[id] = true;
        try { sessionStorage.setItem('gtavm.signal.seen', JSON.stringify(Object.keys(seen).slice(-200))); } catch (e) {}
    }

    // The server's clock, not the browser's: a skewed computer clock must never hide notifications.
    var lastSync = config.since || new Date().toISOString();

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text != null) node.textContent = text;
        return node;
    }

    function icon(kind) {
        var span = el('span', 'signal-icon');
        span.innerHTML = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + (ICONS[kind] || ICONS.announcement) + '</svg>';
        return span;
    }

    function normalize(item) {
        return {
            id: String(item.id || ''),
            kind: ICONS[item.kind] ? item.kind : 'announcement',
            title: item.title || 'Update',
            body: item.body || '',
            reference: item.reference || '',
            action: item.action && item.action.url ? item.action : null,
            urgent: !!item.urgent,
            registrationId: item.registration_id || null,
            state: item.state || null
        };
    }

    /* ---- Screen reader announcements: cleared first, so repeating the same words is still read out ---- */
    function announce(text, urgent) {
        var region = urgent ? assertive : polite;
        if (!region) return;
        region.textContent = '';
        setTimeout(function () { region.textContent = text; }, 60);
    }

    /* ---- Toasts ---- */
    function dismiss(toast) {
        if (!toast || toast.classList.contains('is-leaving')) return;
        toast.classList.add('is-leaving');
        setTimeout(function () { toast.remove(); }, 260);
    }

    function toast(item) {
        if (!stack) return;
        var node = el('div', 'signal-toast signal-' + item.kind + (item.urgent ? ' is-urgent' : ''));
        node.appendChild(icon(item.kind));
        var text = el('div', 'signal-text');
        text.appendChild(el('strong', 'signal-title', item.title));
        if (item.body) text.appendChild(el('p', 'signal-body', item.body));
        if (item.reference) text.appendChild(el('p', 'signal-meta signal-ref', item.reference));
        if (item.action) {
            var link = el('a', 'signal-action', item.action.label || 'Open');
            link.href = item.action.url;
            text.appendChild(link);
        }
        node.appendChild(text);
        var close = el('button', 'signal-close');
        close.type = 'button';
        close.setAttribute('aria-label', 'Dismiss: ' + item.title);
        close.innerHTML = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6.5 6.5l11 11M17.5 6.5l-11 11"/></svg>';
        close.addEventListener('click', function () { dismiss(node); });
        node.appendChild(close);

        // Keep at most four on screen; the oldest routine one makes room.
        var toasts = stack.querySelectorAll('.signal-toast:not(.is-leaving)');
        if (toasts.length >= 4) dismiss(stack.querySelector('.signal-toast:not(.is-urgent):not(.is-leaving)') || toasts[0]);
        stack.appendChild(node);

        // Urgent ones stay until dismissed. Others leave on their own, but wait while pointer or focus is on them.
        if (!item.urgent) {
            var timer;
            var start = function () { timer = setTimeout(function () { dismiss(node); }, TOAST_MS); };
            var stop = function () { clearTimeout(timer); };
            node.addEventListener('mouseenter', stop);
            node.addEventListener('mouseleave', start);
            node.addEventListener('focusin', stop);
            node.addEventListener('focusout', start);
            start();
        }
    }

    /* ---- Bell ---- */
    function setUnread(count) {
        if (!bellCount) return;
        count = Math.max(0, count | 0);
        bellCount.hidden = count === 0;
        bellCount.textContent = count > 99 ? '99+' : String(count);
        if (bellLabel) bellLabel.setAttribute('aria-label', 'Notifications' + (count ? ', ' + count + ' unread' : ''));
    }

    function bellItem(item) {
        var li = el('li', 'signal-item signal-' + item.kind + ' is-unread is-new');
        li.setAttribute('data-signal-id', item.id);
        li.appendChild(icon(item.kind));
        var text = el('div', 'signal-text');
        text.appendChild(el('strong', 'signal-title', item.title));
        if (item.body) text.appendChild(el('p', 'signal-body', item.body));
        var meta = el('p', 'signal-meta');
        if (item.reference) { meta.appendChild(el('span', 'signal-ref', item.reference)); meta.appendChild(document.createTextNode(' · ')); }
        meta.appendChild(el('span', null, 'just now'));
        text.appendChild(meta);
        if (item.action) {
            var form = el('form', 'signal-action-form');
            form.method = 'POST';
            form.action = config.readUrl.replace('__ID__', encodeURIComponent(item.id));
            form.setAttribute('data-no-loading', '');
            var token = el('input');
            token.type = 'hidden'; token.name = '_token'; token.value = csrf;
            var button = el('button', 'signal-action', item.action.label || 'Open');
            button.type = 'submit';
            form.appendChild(token);
            form.appendChild(button);
            text.appendChild(form);
        }
        li.appendChild(text);
        return li;
    }

    // The bell, and the attendee dashboard's "Important updates" when it is open.
    function addToBell(item) {
        [bellList, document.querySelector('[data-att-updates]')].forEach(function (list) {
            if (!list) return;
            var empty = list.querySelector('.signal-empty');
            if (empty) empty.remove();
            list.insertBefore(bellItem(item), list.firstChild);
            while (list.children.length > 6) list.lastElementChild.remove();
        });
    }

    /* ---- Arrival cues: the bell nudges; a chime and a desktop alert only when the person turned them on ---- */
    var bellButton = bellLabel || (bellCount && bellCount.closest('button, a, summary'));
    function nudgeBell() {
        if (!bellButton) return;
        bellButton.classList.remove('is-ringing');
        void bellButton.offsetWidth;
        bellButton.classList.add('is-ringing');
        setTimeout(function () { bellButton.classList.remove('is-ringing'); }, 1200);
    }

    var audio = null;
    function chime() {
        if (!config.sound) return;
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            audio = audio || new Ctx();
            var now = audio.currentTime;
            [880, 1320].forEach(function (frequency, index) {
                var osc = audio.createOscillator();
                var gain = audio.createGain();
                osc.type = 'sine';
                osc.frequency.value = frequency;
                gain.gain.setValueAtTime(0.0001, now + index * 0.12);
                gain.gain.exponentialRampToValueAtTime(0.08, now + index * 0.12 + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + index * 0.12 + 0.35);
                osc.connect(gain).connect(audio.destination);
                osc.start(now + index * 0.12);
                osc.stop(now + index * 0.12 + 0.4);
            });
        } catch (e) {}
    }

    function desktopAlert(item) {
        if (!config.desktop || !document.hidden || !('Notification' in window) || window.Notification.permission !== 'granted') return;
        try {
            var alert = new window.Notification(item.title, { body: item.body, tag: item.id });
            alert.onclick = function () { window.focus(); if (item.action) window.location.href = item.action.url; alert.close(); };
        } catch (e) {}
    }

    /* ---- One incoming notification, live or from the feed ---- */
    function receive(raw, options) {
        var item = normalize(raw);
        if (!item.id || seen[item.id]) return false;
        remember(item.id);
        addToBell(item);
        nudgeBell();
        if (!options || !options.quiet) {
            toast(item);
            announce(item.title + (item.body ? '. ' + item.body : ''), item.urgent);
            chime();
            desktopAlert(item);
        }
        document.dispatchEvent(new CustomEvent('gtavm:signal', { detail: item }));
        if (item.registrationId) refreshPending(item.registrationId);
        return true;
    }

    /* ---- Catch-up feed: used when there is no live connection, and once after every reconnect ---- */
    var syncing = false;
    function sync() {
        if (syncing) return;
        syncing = true;
        var url = config.feed + '?after=' + encodeURIComponent(lastSync);
        fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (response) {
                // The session ended (logged out elsewhere, expired): stop asking and let the page re-check it.
                if (response.status === 401 || response.status === 419) {
                    stopPolling();
                    if (window.gtavmSessionEnded) window.gtavmSessionEnded();
                    return null;
                }
                return response.ok ? response.json() : null;
            })
            .then(function (data) {
                if (!data) return;
                lastSync = data.now || lastSync;
                // Oldest first, so the newest ends up on top of the bell.
                var fresh = (data.items || []).slice().reverse().filter(function (item) { return !seen[item.id]; });
                // After a long gap, show at most two toasts; the rest go quietly into the bell.
                fresh.forEach(function (item, index) { receive(item, { quiet: index < fresh.length - 2 }); });
                setUnread(data.unread);
            })
            .catch(function () {})
            .then(function () { syncing = false; });
    }

    var pollTimer = null;
    function startPolling() {
        if (pollTimer) return;
        pollTimer = setInterval(function () { if (!document.hidden) sync(); }, POLL_MS);
    }
    function stopPolling() {
        clearInterval(pollTimer);
        pollTimer = null;
    }
    document.addEventListener('visibilitychange', function () { if (!document.hidden && pollTimer) sync(); });

    /* ---- Pending payments: cards and panels that wait for verification ---- */
    var STATE_TEXT = {
        successful: 'Payment verified. Your ticket is ready.',
        failed: 'Payment not accepted.',
        cancelled: 'Registration cancelled.',
        attention: 'Refund requested.'
    };

    function refreshPending(registrationId) {
        document.querySelectorAll('[data-pending-registration]').forEach(function (node) {
            var url = node.getAttribute('data-pending-registration');
            if (registrationId && url.indexOf('/registrations/' + registrationId + '/') === -1) return;
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (response) { return response.ok ? response.json() : null; })
                .then(function (data) {
                    if (!data || data.state === 'pending') return;
                    node.removeAttribute('data-pending-registration');
                    node.classList.add('is-settled', 'is-' + data.state);
                    var label = node.querySelector('[data-pending-label]') || node.querySelector('strong');
                    if (label) label.textContent = STATE_TEXT[data.state] || data.payment;
                    var refresh = el('a', 'signal-refresh', 'Refresh to see your ' + (data.state === 'successful' ? 'entry pass' : 'registration'));
                    refresh.href = window.location.href;
                    (label ? label.parentNode : node).appendChild(refresh);
                })
                .catch(function () {});
        });
    }
    if (document.querySelector('[data-pending-registration]')) {
        setInterval(function () { if (!document.hidden) refreshPending(null); }, 20000);
    }

    /* ---- Live seat counts on public event pages ---- */
    function updateSeats(data) {
        document.querySelectorAll('[data-live-seats="' + data.event_id + '"]').forEach(function (node) {
            var count = node.querySelector('[data-seats-left]');
            if (count) count.textContent = Number(data.seats_left).toLocaleString();
            node.classList.remove('is-updated');
            void node.offsetWidth;
            node.classList.add('is-updated');
        });
        document.querySelectorAll('[data-seats-meter] span').forEach(function (bar) { bar.style.width = data.fill_percent + '%'; });
    }

    /* ---- The live connection ---- */
    window.GTAVM = window.GTAVM || {};
    window.GTAVM.signal = { receive: receive, toast: function (item) { toast(normalize(item)); }, announce: announce, echo: null };

    function connect() {
        var EchoClass = window.Echo && (window.Echo.default || window.Echo);
        if (!config.echo || !window.Pusher || typeof EchoClass !== 'function') {
            startPolling();
            return;
        }
        var tls = config.echo.scheme === 'https';
        var echo;
        try {
            echo = new EchoClass({
                broadcaster: 'reverb',
                key: config.echo.key,
                wsHost: config.echo.host,
                wsPort: config.echo.port,
                wssPort: config.echo.port,
                forceTLS: tls,
                enabledTransports: tls ? ['wss'] : ['ws'],
                authEndpoint: config.echo.authEndpoint,
                auth: { headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' } }
            });
        } catch (e) {
            startPolling();
            return;
        }
        window.GTAVM.signal.echo = echo;

        echo.private('App.Models.User.' + config.user).notification(function (payload) {
            if (receive(payload) && bellCount) setUnread((parseInt(bellCount.textContent, 10) || 0) + 1);
        });

        document.querySelectorAll('[data-live-seats]').forEach(function (node) {
            echo.channel('events.' + node.getAttribute('data-live-seats')).listen('.seats.changed', updateSeats);
        });

        // Gate scanner pages listen to their event's private gate channel (see gate/scanner.blade.php).
        document.querySelectorAll('[data-gate-channel]').forEach(function (node) {
            echo.private('events.' + node.getAttribute('data-gate-channel') + '.gate').listen('.ticket.scanned', function (data) {
                // scanner.js updates the live figures from it.
                document.dispatchEvent(new CustomEvent('gtavm:ticket-scanned', { detail: data }));
            });
        });

        var connection = echo.connector && echo.connector.pusher && echo.connector.pusher.connection;
        if (!connection) { startPolling(); return; }
        var wasConnected = false;
        connection.bind('state_change', function (states) {
            if (states.current === 'connected') {
                stopPolling();
                // Catch up with anything stored between the page loading (or the connection dropping) and now.
                sync();
                wasConnected = true;
                document.documentElement.classList.remove('signal-offline');
            } else if (states.current === 'unavailable' || states.current === 'failed' || states.current === 'disconnected') {
                startPolling();
                if (wasConnected) document.documentElement.classList.add('signal-offline');
            }
        });
        // If the socket never connects within a few seconds, fall back to polling meanwhile.
        setTimeout(function () { if (connection.state !== 'connected') startPolling(); }, 5000);
    }

    /* ---- Small helpers for the notification page and settings ---- */
    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target.matches && target.matches('[data-auto-submit]') && target.form) target.form.submit();
        // Turning desktop alerts on asks the browser for permission at that moment, never on its own.
        if (target.matches && target.matches('[data-pref-desktop]') && target.checked && 'Notification' in window && window.Notification.permission === 'default') {
            window.Notification.requestPermission();
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', connect);
    } else {
        connect();
    }
})();
