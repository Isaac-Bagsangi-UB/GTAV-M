/* GTAV-M: small progressive enhancements. The site works without this file. */
(function () {
    'use strict';

    var progress = document.getElementById('progress');
    var progressTimer = null;

    function startProgress() {
        if (!progress) return;
        progress.classList.add('is-active');
        clearTimeout(progressTimer);
        // Safety net: never leave the bar running (for example after a file download).
        progressTimer = setTimeout(stopProgress, 8000);
    }

    function stopProgress() {
        if (progress) progress.classList.remove('is-active');
        document.querySelectorAll('.btn.is-loading').forEach(function (button) {
            button.classList.remove('is-loading');
            button.removeAttribute('aria-busy');
            button.disabled = false;
        });
    }

    // Coming back with the browser's Back button restores a clean page.
    window.addEventListener('pageshow', stopProgress);

    /* ---- Button states for actions that finish without loading a new page (gate scanner, dialogs) ----
       GTAVM.buttons.loading(button, true|false), .success(button), .error(button). The text never changes,
       so screen readers keep the same name; aria-busy tells them the button is working. */
    window.GTAVM = window.GTAVM || {};
    window.GTAVM.buttons = {
        loading: function (button, on) {
            if (!button) return;
            button.classList.toggle('is-loading', !!on);
            if (on) { button.setAttribute('aria-busy', 'true'); } else { button.removeAttribute('aria-busy'); }
        },
        success: function (button) {
            if (!button) return;
            this.loading(button, false);
            button.classList.remove('is-error');
            button.classList.add('is-success');
            setTimeout(function () { button.classList.remove('is-success'); }, 1200);
        },
        error: function (button) {
            if (!button) return;
            this.loading(button, false);
            button.classList.remove('is-error');
            void button.offsetWidth;
            button.classList.add('is-error');
            setTimeout(function () { button.classList.remove('is-error'); }, 1600);
        }
    };

    /* ---- Account menu beside the logo: closes on a click elsewhere or Escape, and opening it closes the mobile menu ---- */
    var profile = document.querySelector('[data-nav-profile]');
    if (profile) {
        document.addEventListener('click', function (event) {
            if (profile.open && !profile.contains(event.target)) profile.open = false;
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && profile.open) {
                profile.open = false;
                profile.querySelector('summary').focus();
            }
        });
        profile.addEventListener('toggle', function () {
            var menu = document.getElementById('nav-links');
            var menuToggle = document.getElementById('nav-toggle');
            if (profile.open && menu && menu.classList.contains('is-open')) {
                menu.classList.remove('is-open');
                if (menuToggle) menuToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    /* ---- Mobile menu ---- */
    var toggle = document.getElementById('nav-toggle');
    var links = document.getElementById('nav-links');
    if (toggle && links) {
        var closeMenu = function () {
            links.classList.remove('is-open');
            toggle.setAttribute('aria-expanded', 'false');
        };
        toggle.addEventListener('click', function () {
            var open = links.classList.toggle('is-open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        // Escape closes the menu and returns focus to its button.
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && links.classList.contains('is-open')) {
                closeMenu();
                toggle.focus();
            }
        });
        // Signed in, the menu is a sidebar drawer: a tap on the dimmed page behind it closes it.
        var scrim = document.querySelector('[data-nav-scrim]');
        if (scrim) scrim.addEventListener('click', closeMenu);
        // Widening the window past the breakpoint shows the full bar (or the fixed sidebar), so reset the menu.
        var fullBar = window.matchMedia(links.getAttribute('data-wide') || '(min-width: 1280px)');
        if (fullBar.addEventListener) fullBar.addEventListener('change', function (event) {
            if (event.matches) closeMenu();
        });
    }

    /* ---- Tables on phones: label each cell with its column heading, so CSS can show one card per row ----
       The participation matrix stays a scrolling grid. Without this script every table scrolls sideways instead. */
    document.querySelectorAll('table.table:not(.matrix)').forEach(function (table) {
        var headRow = table.querySelector('thead tr') || table.querySelector('tr');
        if (!headRow || !headRow.querySelector('th')) return;
        var labels = [];
        Array.prototype.forEach.call(headRow.cells, function (cell) {
            for (var span = 0; span < (cell.colSpan || 1); span++) labels.push(cell.textContent.trim());
        });
        Array.prototype.forEach.call(table.rows, function (row) {
            if (row === headRow) {
                row.classList.add('table-head-row');
                return;
            }
            var column = 0;
            Array.prototype.forEach.call(row.cells, function (cell) {
                // A cell that spans several columns is a total or an empty-state line: it keeps no label.
                if ((cell.colSpan || 1) === 1 && labels[column]) cell.setAttribute('data-label', labels[column]);
                column += cell.colSpan || 1;
            });
        });
        table.classList.add('table-stacked');
    });

    /* ---- Folding filters (Show filters) start folded on phones unless one is in use; they stay open without this script ---- */
    document.querySelectorAll('details[data-collapse-below]').forEach(function (panel) {
        var below = parseInt(panel.getAttribute('data-collapse-below'), 10);
        var small = window.matchMedia('(max-width: ' + (below - 1) + 'px)');
        if (small.matches) panel.open = false;
        // Back on a wide screen the panel is a sidebar again, so it must be open.
        if (small.addEventListener) small.addEventListener('change', function (event) {
            if (!event.matches) panel.open = true;
        });
    });

    /* ---- Remembered panels: filters the person opened or folded stay that way on their next visit (wide screens only) ---- */
    function readSetting(key) {
        try { return window.localStorage.getItem(key); } catch (error) { return null; }
    }
    function saveSetting(key, value) {
        try { window.localStorage.setItem(key, value); } catch (error) { /* private browsing: nothing to remember */ }
    }
    var wideScreen = window.matchMedia('(min-width: 768px)');
    document.querySelectorAll('details[data-remember]').forEach(function (panel) {
        var key = 'gtavm.panel.' + panel.getAttribute('data-remember');
        // A panel with filters in use stays open, so the search that is running stays in view.
        if (wideScreen.matches && !panel.hasAttribute('data-active') && readSetting(key)) panel.open = readSetting(key) === 'open';
        var summary = panel.querySelector('summary');
        if (summary) summary.addEventListener('click', function () {
            // The click runs before the panel toggles, so the new state is the opposite of the current one.
            saveSetting(key, panel.open ? 'closed' : 'open');
        });
    });

    /* ---- Sidebar: folds down to its icons and back; remembered on this device ---- */
    var collapseButton = document.querySelector('[data-sidebar-collapse]');
    if (collapseButton) {
        var root = document.documentElement;
        var showState = function () {
            var collapsed = root.classList.contains('sidebar-collapsed');
            collapseButton.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            collapseButton.querySelector('span').textContent = collapsed ? 'Expand menu' : 'Collapse menu';
            collapseButton.title = collapsed ? 'Expand menu' : 'Collapse menu';
        };
        showState();
        collapseButton.addEventListener('click', function () {
            root.classList.toggle('sidebar-collapsed');
            saveSetting('gtavm.sidebar', root.classList.contains('sidebar-collapsed') ? 'collapsed' : 'expanded');
            showState();
        });
    }

    /* ---- Filters that apply as soon as a choice is made ---- */
    document.querySelectorAll('[data-autosubmit]').forEach(function (field) {
        field.addEventListener('change', function () {
            if (!field.form) return;
            // requestSubmit runs the form's submit handlers (progress bar, clean address); submit() skips them.
            if (field.form.requestSubmit) field.form.requestSubmit();
            else field.form.submit();
        });
    });

    /* ---- Demo accounts beside the log-in form (local environment only): one click fills the form ---- */
    document.querySelectorAll('[data-demo-email]').forEach(function (button) {
        button.addEventListener('click', function () {
            var email = document.getElementById('email');
            var password = document.getElementById('password');
            if (!email || !password) return;
            email.value = button.getAttribute('data-demo-email');
            password.value = 'password';
            document.querySelectorAll('[data-demo-email]').forEach(function (other) {
                other.classList.toggle('is-picked', other === button);
            });
            var submit = email.form && email.form.querySelector('[type="submit"]');
            if (submit) submit.focus();
        });
    });

    /* ---- Show or hide what is typed in a password field ---- */
    document.querySelectorAll('[data-password-toggle]').forEach(function (button) {
        var input = document.getElementById(button.getAttribute('data-password-toggle'));
        if (!input) return;
        var label = button.querySelector('[data-password-toggle-label]');
        button.hidden = false;
        button.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.setAttribute('aria-pressed', show ? 'true' : 'false');
            button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            if (label) label.textContent = show ? 'Hide' : 'Show';
            input.focus();
        });
        // The password is never sent or remembered as visible text.
        if (input.form) input.form.addEventListener('submit', function () { input.type = 'password'; });
    });

    /* ---- New passwords are checked in the browser before the form is sent ----
       The same rule as the server (at least 8 characters, with letters and numbers) and the two entries must match.
       A form with a mistake is never sent, so the browser does not offer to save a password that was refused.
       The server still checks everything; this only gives the answer sooner. */
    document.querySelectorAll('form').forEach(function (form) {
        var password = form.querySelector('input[type="password"][name="password"]');
        var confirmation = form.querySelector('input[name="password_confirmation"]');
        if (!password || (!confirmation && password.getAttribute('autocomplete') !== 'new-password')) return;

        var showMessage = function (input, message) {
            var anchor = input.closest('.password-field') || input;
            var holder = input.closest('.field') || input.parentElement;
            var live = holder.querySelector('[data-live-error]');
            if (message && !live) {
                live = document.createElement('div');
                live.className = 'error';
                live.setAttribute('data-live-error', '');
                live.setAttribute('role', 'alert');
                anchor.insertAdjacentElement('afterend', live);
            }
            if (live) {
                live.textContent = message;
                live.hidden = !message;
            }
            // The server's message from the last attempt is replaced by the live one.
            holder.querySelectorAll('.error:not([data-live-error])').forEach(function (old) { old.remove(); });
            input.setAttribute('aria-invalid', message ? 'true' : 'false');
        };

        var check = function (show) {
            var value = password.value;
            var ruleMessage = '';
            if (value !== '' && (value.length < 8 || !/[a-z]/i.test(value) || !/\d/.test(value))) {
                ruleMessage = 'Use at least 8 characters, with both letters and numbers.';
            }
            password.setCustomValidity(ruleMessage);
            var matchMessage = '';
            if (confirmation && confirmation.value !== '' && confirmation.value !== value) {
                matchMessage = 'The two passwords do not match.';
            } else if (confirmation && value !== '' && confirmation.value === '' && show === 'submit') {
                matchMessage = 'Type the password again to confirm it.';
            }
            if (confirmation) confirmation.setCustomValidity(matchMessage);
            if (show) {
                showMessage(password, ruleMessage);
                if (confirmation) showMessage(confirmation, matchMessage);
            }
        };

        // Messages appear once a field is left (not while the first characters are typed), then update as the person types.
        var touched = false;
        password.addEventListener('blur', function () { if (password.value !== '') touched = true; check(touched); });
        password.addEventListener('input', function () { check(touched); });
        if (confirmation) {
            confirmation.addEventListener('blur', function () { if (confirmation.value !== '') touched = true; check(touched); });
            confirmation.addEventListener('input', function () { check(touched || confirmation.value.length >= password.value.length); });
        }
        // The submit button runs the check first; an invalid form stops here with the message beside the field.
        form.addEventListener('invalid', function () { touched = true; check('submit'); }, true);
        var submit = form.querySelector('[type="submit"]');
        if (submit) submit.addEventListener('click', function () { check('submit'); });
    });

    /* ---- Search forms leave empty fields out of the address, so links stay short and shareable ---- */
    document.querySelectorAll('form[method="GET"][data-clean-query]').forEach(function (form) {
        form.addEventListener('submit', function () {
            Array.prototype.forEach.call(form.elements, function (field) {
                if (field.name && !field.disabled && (field.type !== 'radio' || field.checked) && field.value === '') field.disabled = true;
            });
        });
    });
    // Fields disabled above would stay disabled when the browser restores the page from its cache.
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-clean-query] [disabled]').forEach(function (field) { field.disabled = false; });
    });

    var calmMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ---- Cards rise into place as they scroll into view, one after another in each row ---- */
    if (!calmMotion && 'IntersectionObserver' in window) {
        var revealer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                entry.target.classList.add('is-in');
                revealer.unobserve(entry.target);
            });
        }, { rootMargin: '0px 0px -40px 0px' });
        document.querySelectorAll('.ticket-card, .event-row, .stat, .spotlight, .event-feature, .grid > .card').forEach(function (card) {
            var siblings = card.parentElement ? Array.prototype.indexOf.call(card.parentElement.children, card) : 0;
            card.style.setProperty('--reveal-delay', Math.min(siblings % 4, 3) * 80 + 'ms');
            card.classList.add('js-reveal');
            revealer.observe(card);
        });
    }

    /* ---- Event cards lean towards the pointer, with a gold light following it (mouse and trackpad only) ---- */
    if (!calmMotion && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
        document.querySelectorAll('.ticket-card-link').forEach(function (card) {
            card.addEventListener('pointermove', function (event) {
                var box = card.getBoundingClientRect();
                var x = (event.clientX - box.left) / box.width;
                var y = (event.clientY - box.top) / box.height;
                card.style.setProperty('--mx', (x * 100).toFixed(1) + '%');
                card.style.setProperty('--my', (y * 100).toFixed(1) + '%');
                card.style.setProperty('--tilt-x', ((0.5 - y) * 3).toFixed(2) + 'deg');
                card.style.setProperty('--tilt-y', ((x - 0.5) * 4).toFixed(2) + 'deg');
                card.classList.add('is-tilting');
            });
            card.addEventListener('pointerleave', function () { card.classList.remove('is-tilting'); });
        });
    }

    /* ---- Figures on stat cards count up from zero the first time they come into view ---- */
    if (!calmMotion && 'IntersectionObserver' in window) {
        var counter = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                counter.unobserve(entry.target);
                var element = entry.target;
                var parts = element.getAttribute('data-count-parts').split('|');
                var target = parseFloat(parts[1]);
                var decimals = (parts[1].split('.')[1] || '').length;
                var started = null;
                var step = function (time) {
                    if (started === null) started = time;
                    var progress = Math.min((time - started) / 900, 1);
                    var eased = 1 - Math.pow(1 - progress, 3);
                    var value = (target * eased).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
                    element.textContent = parts[0] + value + parts[2];
                    if (progress < 1) window.requestAnimationFrame(step);
                };
                window.requestAnimationFrame(step);
            });
        });
        document.querySelectorAll('.stat-value').forEach(function (element) {
            // Only a plain figure (with an optional prefix or suffix such as a currency sign or %) is animated.
            var match = element.children.length === 0 && element.textContent.trim().match(/^([^\d-]*)([\d,]+(?:\.\d+)?)([^\d]*)$/);
            if (!match) return;
            element.setAttribute('data-count-parts', match[1] + '|' + match[2].replace(/,/g, '') + '|' + match[3]);
            counter.observe(element);
        });
    }

    /* ---- Event page: a live countdown to the start ---- */
    document.querySelectorAll('[data-countdown]').forEach(function (clock) {
        var startsAt = new Date(clock.getAttribute('data-countdown')).getTime();
        var units = {};
        clock.querySelectorAll('[data-unit]').forEach(function (cell) { units[cell.getAttribute('data-unit')] = cell; });
        var tick = function () {
            var left = Math.max(0, Math.floor((startsAt - Date.now()) / 1000));
            units.days.textContent = Math.floor(left / 86400);
            units.hours.textContent = Math.floor(left % 86400 / 3600);
            units.minutes.textContent = Math.floor(left % 3600 / 60);
            units.seconds.textContent = left % 60;
            if (left === 0) clearInterval(timer);
        };
        var timer = setInterval(tick, 1000);
        tick();
    });

    /* ---- Event page: save to Outlook or Apple Calendar (.ics file), and share the event ---- */
    var eventActions = document.querySelector('.event-actions[data-event-title]');
    if (eventActions) {
        var info = function (name) { return eventActions.getAttribute('data-event-' + name) || ''; };
        var calendarButton = eventActions.querySelector('[data-calendar-file]');
        if (calendarButton && window.Blob && window.URL) {
            calendarButton.hidden = false;
            calendarButton.addEventListener('click', function () {
                var clean = function (text) { return text.replace(/([,;\\])/g, '\\$1').replace(/\n/g, '\\n'); };
                var lines = [
                    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GTAV-M//Events//EN', 'BEGIN:VEVENT',
                    'UID:' + info('start') + '-' + info('url').replace(/[^a-z0-9]/gi, '') + '@gtav-m',
                    'DTSTAMP:' + new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, ''),
                    'DTSTART:' + info('start'), 'DTEND:' + info('end'),
                    'SUMMARY:' + clean(info('title')), 'LOCATION:' + clean(info('place')), 'URL:' + info('url'),
                    'END:VEVENT', 'END:VCALENDAR'
                ];
                var link = document.createElement('a');
                link.href = URL.createObjectURL(new Blob([lines.join('\r\n')], { type: 'text/calendar' }));
                link.download = info('title').replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').toLowerCase() + '.ics';
                link.setAttribute('data-download', '');
                document.body.appendChild(link);
                link.click();
                setTimeout(function () { URL.revokeObjectURL(link.href); link.remove(); }, 1000);
            });
        }
        var shareButton = eventActions.querySelector('[data-share]');
        if (shareButton && (navigator.share || navigator.clipboard)) {
            var shareLabel = shareButton.querySelector('[data-share-label]');
            shareButton.hidden = false;
            shareButton.addEventListener('click', function () {
                if (navigator.share) {
                    navigator.share({ title: info('title'), url: info('url') }).catch(function () { /* the person closed the share sheet */ });
                    return;
                }
                navigator.clipboard.writeText(info('url')).then(function () {
                    shareLabel.textContent = 'Link copied';
                    setTimeout(function () { shareLabel.textContent = 'Share event'; }, 2000);
                });
            });
        }
    }

    /* ---- Confirmation dialog for destructive actions ---- */
    var dialog = document.getElementById('confirm-dialog');
    var pendingForm = null;

    function closeDialog() {
        pendingForm = null;
        if (dialog && dialog.open) dialog.close();
    }

    if (dialog) {
        document.getElementById('confirm-cancel').addEventListener('click', closeDialog);
        document.getElementById('confirm-ok').addEventListener('click', function () {
            var form = pendingForm;
            closeDialog();
            if (form) {
                form.dataset.confirmed = 'yes';
                if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
            }
        });
        // Clicking the dark backdrop closes the dialog.
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) closeDialog();
        });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        var message = form.getAttribute('data-confirm');
        if (message && form.dataset.confirmed !== 'yes') {
            event.preventDefault();
            if (dialog && typeof dialog.showModal === 'function') {
                pendingForm = form;
                document.getElementById('confirm-message').textContent = message;
                // The red button names what will happen ("Deactivate", "Delete event"); "Go back" has the focus.
                document.getElementById('confirm-ok').textContent = form.getAttribute('data-confirm-action') || 'Yes, continue';
                dialog.showModal();
                document.getElementById('confirm-cancel').focus();
            } else if (window.confirm(message)) {
                form.dataset.confirmed = 'yes';
                form.submit();
            }
            return;
        }

        if (event.defaultPrevented || form.hasAttribute('data-no-loading')) return;

        /* ---- Loading state: shows the action was received and blocks double submission ---- */
        var button = event.submitter || form.querySelector('button[type="submit"]');
        var isDownload = form.hasAttribute('data-download');
        startProgress();
        if (button && button.classList.contains('btn')) {
            button.classList.add('is-loading');
            button.setAttribute('aria-busy', 'true');
            // Disable on the next tick so the button's own value is still sent.
            setTimeout(function () { button.disabled = true; }, 0);
        }
        if (isDownload) setTimeout(stopProgress, 2500);
    });

    /* ---- Progress bar while the next page loads ---- */
    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a[href]') : null;
        if (!link || event.defaultPrevented) return;
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (link.target === '_blank' || link.hasAttribute('data-download') || link.hasAttribute('download')) return;
        var href = link.getAttribute('href');
        if (!href || href.charAt(0) === '#' || link.origin !== window.location.origin) return;
        startProgress();
    });

    /* ---- Audit Logs: Refresh and Export show they are working; "View" opens the entry in a dialog ----
       Without this script "View" opens the entry's own page, and both buttons are ordinary links. */
    document.querySelectorAll('[data-refresh], [data-export]').forEach(function (button) {
        button.addEventListener('click', function () {
            button.classList.add('is-loading');
            button.setAttribute('aria-busy', 'true');
            if (button.hasAttribute('data-export')) setTimeout(stopProgress, 2500);
        });
    });

    var auditDialog = document.getElementById('audit-dialog');
    if (auditDialog && typeof auditDialog.showModal === 'function' && window.fetch) {
        var auditBody = auditDialog.querySelector('[data-dialog-body]');
        var auditRequest = 0;
        var showAuditMessage = function (text, href) {
            auditBody.innerHTML = '';
            var box = document.createElement('div');
            box.className = 'al-dialog-state';
            var line = document.createElement('p');
            line.textContent = text;
            box.appendChild(line);
            if (href) {
                var link = document.createElement('a');
                link.className = 'btn btn-sm';
                link.href = href;
                link.textContent = 'Open it on its own page';
                box.appendChild(link);
            }
            auditBody.appendChild(box);
        };

        document.addEventListener('click', function (event) {
            var link = event.target.closest ? event.target.closest('a[data-audit-detail]') : null;
            if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();

            var request = ++auditRequest;
            auditBody.innerHTML = '<div class="al-dialog-state" role="status"><span class="al-spinner" aria-hidden="true"></span><p>Loading the details…</p></div>';
            auditDialog.showModal();

            fetch(link.href, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }, credentials: 'same-origin' })
                .then(function (response) {
                    if (!response.ok) throw new Error(String(response.status));
                    return response.text();
                })
                .then(function (html) {
                    if (request === auditRequest) auditBody.innerHTML = html;
                })
                .catch(function () {
                    if (request === auditRequest) showAuditMessage('The details could not be loaded. Check your connection and try again.', link.href);
                });
        });

        auditDialog.querySelector('[data-dialog-close]').addEventListener('click', function () { auditDialog.close(); });
        auditDialog.addEventListener('click', function (event) {
            if (event.target === auditDialog) auditDialog.close();
        });
    }
})();
