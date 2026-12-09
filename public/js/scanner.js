/* GTAV-M Gate Operations: camera QR scanning, manual search, live entry figures and connection status.
 *
 * Every admission is decided by the server. Nothing is ever admitted from this page alone: when the server cannot be
 * reached, scanning pauses and the screen says the ticket was NOT checked. One request at a time, so a double tap or
 * a code held in front of the camera is never sent twice. */
(function () {
    'use strict';

    var root = document.getElementById('scanner');
    if (!root || !root.dataset.scanUrl) return;

    var config = {
        eventId: root.dataset.eventId,
        scanUrl: root.dataset.scanUrl,
        searchUrl: root.dataset.searchUrl,
        attendanceUrl: root.dataset.attendanceUrl
    };
    var csrf = document.querySelector('meta[name="csrf-token"]').content;
    var result = document.getElementById('result');
    var recent = document.getElementById('recent');
    var note = document.getElementById('camera-note');
    var matches = document.getElementById('matches');
    var conn = document.querySelector('[data-gate-conn]');
    var connText = document.querySelector('[data-gate-conn-text]');
    var cameraBox = document.querySelector('.gate-camera');
    var cameraToggle = document.getElementById('camera-toggle');
    var cameraSelect = document.getElementById('camera-select');
    var icons = { ok: '✓', warn: '!', bad: '×' };
    var busy = false;
    var online = navigator.onLine !== false;
    var lastCode = null;
    var lastTime = 0;
    var holdUntil = 0;
    /** The camera reads a held-up code many times a second: the same ticket is ignored for this long. */
    var SAME_CODE_PAUSE = 10000;
    /** After any camera result, new reads wait this long so staff can read the screen. */
    var RESULT_HOLD = 2000;
    var POLL_LIVE = 30000;
    var POLL_FALLBACK = 10000;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    }

    function clock(date) {
        return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    }

    /* ---- This scanner's name (gate or device), kept on this device and recorded with every scan ---- */
    var deviceLabel = document.querySelector('[data-gate-device-label]');
    var device = 'Web scanner';
    try { device = localStorage.getItem('gtavm.gate.device') || device; } catch (e) {}
    if (deviceLabel) deviceLabel.textContent = device;
    var deviceEdit = document.querySelector('[data-gate-device-edit]');
    if (deviceEdit) {
        deviceEdit.addEventListener('click', function () {
            var name = window.prompt('Name this scanner (for example "North gate" or "Door 2"):', device);
            if (name === null) return;
            name = name.replace(/[^\p{L}\p{N} ._#-]/gu, '').trim().slice(0, 40);
            if (!name) return;
            device = name;
            deviceLabel.textContent = name;
            try { localStorage.setItem('gtavm.gate.device', name); } catch (e) {}
        });
    }

    /* ---- Connection status ---- */
    function liveConnected() {
        var echo = window.GTAVM && window.GTAVM.signal && window.GTAVM.signal.echo;
        var c = echo && echo.connector && echo.connector.pusher && echo.connector.pusher.connection;
        return !!(c && c.state === 'connected');
    }

    function setConnection(state) {
        online = state !== 'offline';
        if (!conn) return;
        if (conn.getAttribute('data-state') === state) return;
        conn.setAttribute('data-state', state);
        connText.textContent = {
            live: 'Online · live updates',
            online: 'Online · updating every 10 s',
            offline: 'Offline · scanning paused'
        }[state];
        root.classList.toggle('is-offline', state === 'offline');
        if (state === 'offline') {
            show('bad', 'NO CONNECTION', null, 'Scanning is paused: no ticket can be checked until the connection is back. Do not let anyone in on the strength of this screen.');
        }
    }

    window.addEventListener('offline', function () { setConnection('offline'); });
    window.addEventListener('online', function () { refreshFigures(); });

    /* ---- Result panel ---- */
    function show(tone, instruction, who, message) {
        result.className = 'scan-result ' + tone + ' is-fresh';
        var verdict = el('div', 'verdict');
        if (icons[tone]) verdict.appendChild(el('span', 'verdict-icon', icons[tone]));
        verdict.appendChild(document.createTextNode(instruction));
        result.replaceChildren(verdict);
        if (who) result.appendChild(el('div', 'who', who));
        if (message) result.appendChild(el('div', 'detail', message));
        setTimeout(function () { result.classList.remove('is-fresh'); }, 400);
    }

    /* ---- Live figures ---- */
    function applyFigures(figures) {
        if (!figures) return;
        root.querySelectorAll('[data-stat]').forEach(function (node) {
            var key = node.getAttribute('data-stat');
            if (figures[key] === undefined || figures[key] === null) return;
            var text = Number(figures[key]).toLocaleString();
            if (node.textContent !== text) {
                node.textContent = text;
                node.classList.remove('is-bumped');
                void node.offsetWidth;
                node.classList.add('is-bumped');
            }
        });
    }

    function refreshFigures() {
        if (document.hidden) return;
        fetch(config.attendanceUrl + '?event_id=' + encodeURIComponent(config.eventId), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (response) {
                if (response.status === 401 || response.status === 419) { window.location.reload(); return null; }
                if (!response.ok) throw new Error('status ' + response.status);
                return response.json();
            })
            .then(function (data) {
                if (!data) return;
                applyFigures(data.data);
                setConnection(liveConnected() ? 'live' : 'online');
            })
            .catch(function () { setConnection('offline'); });
    }

    // Scans at other doors arrive over the private gate channel (see signal.js).
    document.addEventListener('gtavm:ticket-scanned', function (event) { applyFigures(event.detail && event.detail.headcount); });

    (function poll() {
        refreshFigures();
        setTimeout(poll, liveConnected() ? POLL_LIVE : POLL_FALLBACK);
    })();

    /* ---- Recent activity: one line per ticket; a repeat scan updates that line and moves it to the top ---- */
    function updateActivity(row) {
        var empty = document.getElementById('recent-empty');
        if (empty) empty.remove();

        var item = el('li', 'activity-row activity-' + row.status + ' is-new');
        item.dataset.key = row.key;
        var person = el('div', 'activity-person');
        person.appendChild(el('strong', '', row.name));
        if (row.reference) person.appendChild(el('span', 'mono', row.reference));
        var status = el('div', 'activity-status');
        status.appendChild(el('span', 'badge badge-' + row.status, row.status_label));
        status.appendChild(el('span', 'activity-detail', row.detail + (row.device ? ' · ' + row.device : '')));
        if (row.repeat_note) status.appendChild(el('span', 'activity-repeat', row.repeat_note));
        item.appendChild(person);
        item.appendChild(status);

        var existing = recent.querySelector('[data-key="' + row.key + '"]');
        if (existing) existing.remove();
        recent.prepend(item);
        while (recent.children.length > 8) recent.lastElementChild.remove();
    }

    /* ---- One check, by camera or by hand ---- */
    function check(code, fromCamera) {
        code = (code || '').trim();
        if (!code || busy) return;
        if (!online) {
            show('bad', 'NOT CHECKED', null, 'There is no connection to the server, so this ticket was not checked. Wait for the connection, then scan again.');
            return;
        }

        var now = Date.now();
        if (fromCamera) {
            if (now < holdUntil) return;
            if (code === lastCode && now - lastTime < SAME_CODE_PAUSE) return;
        }
        lastCode = code;
        lastTime = now;
        busy = true;
        root.classList.add('is-checking');

        fetch(config.scanUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            credentials: 'same-origin',
            body: JSON.stringify({ event_id: config.eventId, code: code, device: device })
        })
            .then(function (response) {
                if (response.status === 401 || response.status === 419) {
                    show('bad', 'SIGNED OUT', null, 'Your session ended. The ticket was not checked. Sign in again.');
                    return null;
                }
                return response.json().then(function (data) { return { ok: response.ok, data: data }; });
            })
            .then(function (res) {
                if (!res) return;
                var data = res.data;
                if (!res.ok || !data.result) {
                    show('bad', 'NOT CHECKED', null, data.message || 'The ticket could not be checked. Scan it again.');
                    return;
                }
                setConnection(liveConnected() ? 'live' : 'online');
                var who = data.attendee
                    ? data.attendee.name + (data.attendee.company ? ' · ' + data.attendee.company : '')
                    : null;
                show(data.tone || 'bad', data.instruction || 'DO NOT LET IN', who, (data.label ? data.label + ': ' : '') + data.message);
                // A ticket checked by hand gets its answer on the Find button too: a check mark, or a short shake.
                if (!fromCamera) { if (data.authorized) { buttons.success(findButton); } else { buttons.error(findButton); } }
                if (data.activity) updateActivity(data.activity);
                applyFigures(data.event);
                if (navigator.vibrate && (!navigator.userActivation || navigator.userActivation.hasBeenActive)) {
                    navigator.vibrate(data.authorized ? 80 : [120, 60, 120]);
                }
            })
            .catch(function () {
                setConnection('offline');
                show('bad', 'NOT CHECKED', null, 'No connection: the ticket was not checked. Check the Wi-Fi, then scan again.');
                lastCode = null;
            })
            .then(function () {
                busy = false;
                root.classList.remove('is-checking');
                if (fromCamera) holdUntil = Date.now() + RESULT_HOLD;
            });
    }

    /* ---- Manual search: the same server rules decide; Admit only appears when a scan would admit ---- */
    var findButton = document.getElementById('manual-find');
    var buttons = (window.GTAVM && window.GTAVM.buttons) || { loading: function () {}, success: function () {}, error: function () {} };

    function search(term) {
        matches.replaceChildren(el('p', 'muted small', 'Searching…'));
        buttons.loading(findButton, true);
        var query = '?event_id=' + encodeURIComponent(config.eventId) + '&q=' + encodeURIComponent(term);

        fetch(config.searchUrl + query, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (response) {
                return response.json().then(function (data) { return { ok: response.ok, data: data }; });
            })
            .then(function (res) {
                if (!res.ok) {
                    buttons.error(findButton);
                    matches.replaceChildren(el('p', 'error', res.data.message || 'Search failed. Try again.'));
                    return;
                }
                buttons.loading(findButton, false);
                if (!res.data.data.length) {
                    matches.replaceChildren(el('p', 'muted small', 'No ticket holder for this event matches "' + term + '".'));
                    return;
                }
                var list = el('ul', 'gate-matches');
                res.data.data.forEach(function (person) {
                    var item = el('li');
                    var info = el('div', 'gate-match-info');
                    info.appendChild(el('strong', '', person.name));
                    info.appendChild(el('span', 'muted small', (person.company ? person.company + ' · ' : '') + person.reference_code));
                    var facts = el('span', 'gate-match-facts');
                    facts.appendChild(el('span', 'badge ' + (person.ticket === 'Valid' ? 'badge-confirmed' : 'badge-cancelled'), 'Ticket ' + person.ticket.toLowerCase()));
                    facts.appendChild(el('span', 'badge', person.registration));
                    facts.appendChild(el('span', 'badge ' + (person.checked_in_at ? 'badge-inside' : ''), person.checked_in_at ? 'Inside since ' + clock(new Date(person.checked_in_at)) : 'Not checked in'));
                    info.appendChild(facts);
                    item.appendChild(info);
                    if (person.can_admit) {
                        var button = el('button', 'btn btn-success', 'Admit');
                        button.type = 'button';
                        button.setAttribute('aria-label', 'Admit ' + person.name + ', ticket ' + person.reference_code);
                        button.addEventListener('click', function () {
                            button.disabled = true;
                            lastCode = null;
                            matches.replaceChildren();
                            check(person.reference_code);
                        });
                        item.appendChild(button);
                    } else {
                        item.appendChild(el('span', 'gate-match-verdict', person.verdict));
                    }
                    list.appendChild(item);
                });
                matches.replaceChildren(list);
            })
            .catch(function () {
                buttons.error(findButton);
                setConnection('offline');
                matches.replaceChildren(el('p', 'error', 'No connection to the server.'));
            });
    }

    document.getElementById('manual-form').addEventListener('submit', function (event) {
        event.preventDefault();
        var input = document.getElementById('manual-code');
        var value = input.value.trim();
        if (!value) return;

        // A full ticket code is checked straight away; anything else is a name search.
        if (/^EX-[A-Z0-9]{8}$/i.test(value)) {
            lastCode = null;
            matches.replaceChildren();
            check(value);
            input.value = '';
        } else if (value.length >= 2) {
            search(value);
        } else {
            matches.replaceChildren(el('p', 'muted small', 'Type at least 2 characters.'));
        }
    });

    /* ---- Camera: started on request, with a choice of camera where the device has several ---- */
    var reader = null;
    var running = false;

    function cameraState(state) {
        cameraBox.setAttribute('data-camera-state', state);
        var label = cameraToggle.querySelector('span');
        label.textContent = state === 'on' ? 'Stop camera' : (state === 'starting' ? 'Starting…' : 'Open camera');
        cameraToggle.disabled = state === 'starting';
    }

    function startCamera(cameraId) {
        cameraState('starting');
        var source = cameraId ? { deviceId: { exact: cameraId } } : { facingMode: 'environment' };
        reader.start(source, { fps: 10, qrbox: function (w, h) { var s = Math.floor(Math.min(w, h) * 0.7); return { width: s, height: s }; } },
            function (decoded) { check(decoded, true); }, function () {})
            .then(function () {
                running = true;
                cameraState('on');
                note.textContent = 'Camera on. Hold the QR code inside the square.';
            })
            .catch(function () {
                running = false;
                cameraState('off');
                note.textContent = 'The camera could not start. Allow camera access in the browser (the page must be on HTTPS or localhost), or use manual search.';
            });
    }

    function stopCamera() {
        if (!reader || !running) return Promise.resolve();
        return reader.stop().then(function () { running = false; cameraState('off'); note.textContent = 'Camera off.'; }).catch(function () {});
    }

    if (!window.Html5Qrcode) {
        cameraToggle.disabled = true;
        note.textContent = 'The camera scanner could not be loaded. Use manual search below.';
    } else {
        reader = new window.Html5Qrcode('reader');
        var preferred = null;
        try { preferred = localStorage.getItem('gtavm.gate.camera'); } catch (e) {}

        cameraToggle.addEventListener('click', function () {
            if (running) { stopCamera(); return; }
            cameraState('starting');
            window.Html5Qrcode.getCameras()
                .then(function (cameras) {
                    if (cameras && cameras.length > 1) {
                        cameraSelect.replaceChildren();
                        cameras.forEach(function (camera, index) {
                            var option = el('option', null, camera.label || 'Camera ' + (index + 1));
                            option.value = camera.id;
                            cameraSelect.appendChild(option);
                        });
                        if (preferred && cameras.some(function (c) { return c.id === preferred; })) cameraSelect.value = preferred;
                        cameraSelect.parentNode.hidden = false;
                        startCamera(cameraSelect.value || null);
                    } else {
                        startCamera(null);
                    }
                })
                .catch(function () {
                    cameraState('off');
                    note.textContent = 'Camera access was refused. Allow it in the browser settings, or use manual search.';
                });
        });

        cameraSelect.addEventListener('change', function () {
            try { localStorage.setItem('gtavm.gate.camera', cameraSelect.value); } catch (e) {}
            stopCamera().then(function () { startCamera(cameraSelect.value); });
        });

        document.addEventListener('visibilitychange', function () { if (document.hidden) stopCamera(); });
    }
})();
