/**
 * Captcha widget (IIFE, auto-init)
 *
 * Reads data-sitekey from [data-captcha] elements, derives the server URL
 * from the script's own origin, fetches a challenge, solves it in a Web Worker,
 * and stores the solution in the hidden field.
 *
 * Language: data-lang on the widget element, otherwise the page's <html lang>,
 * otherwise English.
 *
 * Start: by default the challenge is fetched on page load. With
 * data-captcha-start="focus" it is fetched only once someone uses the form
 * (focus, click, key, input), so page views by crawlers cost nothing and do not
 * show up in the statistics. A submission before the solution is ready is held
 * back and sent again by the widget as soon as it is solved.
 *
 * After solving (or failing) the widget reports timings and errors to
 * /api/v1/report for the server's statistics.
 *
 * For the server's risk score the widget also collects browser properties
 * (collectEnvironment), traces of automation tools, and statistics of the
 * interactions until the form is submitted (behaviour: counts, mouse path
 * shape, typing rhythm, but never what was typed). On submit both are added to
 * the solution as "client".
 */
(function () {
    'use strict';

    var MESSAGES = {
        en: {
            loading: 'Loading challenge\u2026',
            solving: 'Verifying\u2026',
            done: '\u2713 Captcha solved',
            failed: 'Verification failed',
            error: 'Verification error',
            loadFailed: 'Failed to load challenge'
        },
        de: {
            loading: 'Captcha wird geladen\u2026',
            solving: 'Pr\u00fcfung l\u00e4uft\u2026',
            done: '\u2713 Captcha gel\u00f6st',
            failed: 'Pr\u00fcfung fehlgeschlagen',
            error: 'Fehler bei der Pr\u00fcfung',
            loadFailed: 'Captcha konnte nicht geladen werden'
        }
    };

    function getMessages(container) {
        var lang = container.getAttribute('data-lang') || document.documentElement.lang || 'en';
        return MESSAGES[lang.toLowerCase().split('-')[0]] || MESSAGES.en;
    }

    function getScriptOrigin(scriptElement) {
        if (!scriptElement || !scriptElement.src) {
            return '';
        }
        try {
            var url = new URL(scriptElement.src);
            return url.origin;
        } catch (e) {
            return '';
        }
    }

    /**
     * Worker code, kept inline so the worker can be started from a Blob URL.
     * A Blob URL always has the origin of the embedding page, so the widget
     * also works when it is loaded from the captcha server on another domain
     * (new Worker() with a cross-origin script URL throws a SecurityError).
     */
    function workerMain() {
        self.onmessage = async function (e) {
            try {
                await solve(e.data.salt, e.data.targetHash, e.data.difficulty);
            } catch (err) {
                // e.g. crypto.subtle missing outside a secure context; an
                // async rejection would not reach worker.onerror
                self.postMessage({ found: false, crashed: true, message: String(err && err.message || err) });
            }
        };

        async function solve(salt, targetHash, difficulty) {
            var encoder = new TextEncoder();

            for (var nonce = 1; nonce <= difficulty; nonce++) {
                var hashBuffer = await crypto.subtle.digest('SHA-256', encoder.encode(salt + String(nonce)));
                var hashHex = Array.from(new Uint8Array(hashBuffer))
                    .map(function (b) { return b.toString(16).padStart(2, '0'); })
                    .join('');

                if (hashHex === targetHash) {
                    self.postMessage({ found: true, nonce: nonce });
                    return;
                }

                // Report progress every 5000 iterations
                if (nonce % 5000 === 0) {
                    self.postMessage({ found: false, progress: nonce / difficulty });
                }
            }

            self.postMessage({ found: false, error: 'No solution found' });
        }
    }

    function createWorker() {
        var source = '(' + workerMain.toString() + ')();';
        var blobUrl = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
        try {
            return new Worker(blobUrl);
        } finally {
            URL.revokeObjectURL(blobUrl);
        }
    }

    function now() {
        return (window.performance && performance.now) ? performance.now() : Date.now();
    }

    // Interaction statistics, shared by all widgets on the page. Only counts,
    // distances and timings are kept, never which keys were pressed or what
    // was typed. isTrusted is false for events a script dispatches instead of
    // a real user.
    var pageStart = now();
    var behaviour = {
        pointer: 0, keys: 0, touch: 0, scroll: 0, focus: 0, untrusted: 0, firstInteractionMs: null,
        moves: 0, clicks: 0, clicksNoMove: 0, distance: 0, strokes: 0, straightness: null, speedCv: null,
        keyIntervalMean: null, keyIntervalCv: null, inputs: 0, inputsNoKey: 0, pastes: 0, hiddenMs: 0
    };

    // Running mean and variance (Welford), for speeds and key intervals
    function stats() {
        return { n: 0, mean: 0, m2: 0 };
    }
    function addStat(s, x) {
        s.n++;
        var d = x - s.mean;
        s.mean += d / s.n;
        s.m2 += d * (x - s.mean);
    }
    function cv(s) {
        if (s.n < 5 || s.mean <= 0) return null;
        return Math.round(Math.sqrt(s.m2 / (s.n - 1)) / s.mean * 1000) / 1000;
    }

    var speedStats = stats();
    var keyStats = stats();
    var straightSum = 0;
    var stroke = null;
    var lastMove = null;
    var lastKeyAt = null;
    var hiddenSince = document.hidden ? now() : null;

    function firstInteraction() {
        if (behaviour.firstInteractionMs === null) {
            behaviour.firstInteractionMs = Math.round(now() - pageStart);
        }
    }

    function count(kind) {
        if (behaviour[kind] < 10000) behaviour[kind]++;
    }

    // A stroke is a run of mouse moves without a pause. A human hand never
    // draws a long stroke as an exactly straight line.
    function endStroke() {
        if (stroke && stroke.points >= 5 && stroke.path > 50) {
            var dx = stroke.x - stroke.startX;
            var dy = stroke.y - stroke.startY;
            straightSum += Math.sqrt(dx * dx + dy * dy) / stroke.path;
            behaviour.strokes++;
            behaviour.straightness = Math.round(straightSum / behaviour.strokes * 1000) / 1000;
        }
        stroke = null;
    }

    function trusted(handler) {
        return function (event) {
            if (!event.isTrusted) {
                behaviour.untrusted++;
                return;
            }
            handler(event);
        };
    }

    var listen = { passive: true, capture: true };

    document.addEventListener('pointermove', trusted(function (event) {
        count('pointer');
        firstInteraction();
        if (event.pointerType !== 'mouse') return;

        var t = now();
        count('moves');

        if (lastMove) {
            var dx = event.clientX - lastMove.x;
            var dy = event.clientY - lastMove.y;
            var dist = Math.sqrt(dx * dx + dy * dy);
            var dt = t - lastMove.t;

            if (dt > 150) {
                endStroke();
            } else {
                behaviour.distance += Math.round(dist);
                if (dt > 0 && dist > 0) addStat(speedStats, dist / dt);
                if (stroke) {
                    stroke.path += dist;
                }
            }
        }

        if (!stroke) {
            stroke = { startX: event.clientX, startY: event.clientY, path: 0, points: 0 };
        }
        stroke.x = event.clientX;
        stroke.y = event.clientY;
        stroke.points++;
        lastMove = { x: event.clientX, y: event.clientY, t: t };
        behaviour.speedCv = cv(speedStats);
    }), listen);

    document.addEventListener('pointerdown', trusted(function (event) {
        count('pointer');
        firstInteraction();
        if (event.pointerType !== 'mouse') return;

        count('clicks');
        // A real mouse moves before it clicks somewhere
        if (!lastMove || now() - lastMove.t > 2000) count('clicksNoMove');
        endStroke();
    }), listen);

    document.addEventListener('keydown', trusted(function (event) {
        count('keys');
        firstInteraction();
        if (event.repeat) return;

        var t = now();
        if (lastKeyAt !== null && t - lastKeyAt < 2000) {
            addStat(keyStats, t - lastKeyAt);
            behaviour.keyIntervalMean = Math.round(keyStats.mean);
            behaviour.keyIntervalCv = cv(keyStats);
        }
        lastKeyAt = t;
    }), listen);

    // Text that appears without a key press: password managers and autofill,
    // but also scripts that set field values
    document.addEventListener('input', trusted(function (event) {
        count('inputs');
        if (event.inputType === 'insertFromPaste' || event.inputType === 'insertFromDrop') return;
        if (lastKeyAt === null || now() - lastKeyAt > 500) count('inputsNoKey');
    }), listen);

    document.addEventListener('paste', trusted(function () { count('pastes'); }), listen);
    document.addEventListener('touchstart', trusted(function () { count('touch'); firstInteraction(); }), listen);
    document.addEventListener('scroll', trusted(function () { count('scroll'); }), listen);
    document.addEventListener('focusin', trusted(function () { count('focus'); firstInteraction(); }), listen);

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            hiddenSince = now();
        } else if (hiddenSince !== null) {
            behaviour.hiddenMs += Math.round(now() - hiddenSince);
            hiddenSince = null;
        }
    });

    function behaviourSnapshot() {
        var snapshot = {};
        for (var key in behaviour) snapshot[key] = behaviour[key];
        if (hiddenSince !== null) snapshot.hiddenMs += Math.round(now() - hiddenSince);
        return snapshot;
    }

    // Browsers controlled over the DevTools protocol (Puppeteer, Playwright,
    // Selenium 4) serialize logged objects eagerly and read their stack
    var cdpDetected = false;
    try {
        var probe = new Error();
        Object.defineProperty(probe, 'stack', {
            configurable: false,
            enumerable: false,
            get: function () {
                cdpDetected = true;
                return '';
            }
        });
        console.debug(probe);
    } catch (e) { /* ignore */ }

    // Headless Chrome reports notifications as denied, yet as "prompt"
    // through the Permissions API
    var permissionsInconsistent = null;
    try {
        if (window.Notification && navigator.permissions && navigator.permissions.query) {
            navigator.permissions.query({ name: 'notifications' }).then(function (status) {
                permissionsInconsistent = Notification.permission === 'denied' && status.state === 'prompt';
            }, function () {});
        }
    } catch (e) { /* ignore */ }

    function isNative(fn) {
        try {
            return typeof fn === 'function' && /\{\s*\[native code\]\s*\}/.test(Function.prototype.toString.call(fn));
        } catch (e) {
            return false;
        }
    }

    // Stealth plugins overwrite browser properties with JavaScript functions
    function tamperedNatives() {
        var found = [];
        var getter = function (proto, name) {
            var desc = proto && Object.getOwnPropertyDescriptor(proto, name);
            return desc ? desc.get : undefined;
        };
        var check = function (label, fn) {
            if (fn !== undefined && !isNative(fn)) found.push(label);
        };

        try {
            if (Object.getOwnPropertyNames(navigator).length > 0) found.push('navigator_own');
        } catch (e) { /* ignore */ }
        check('tostring', Function.prototype.toString);
        if (window.Navigator) {
            check('webdriver', getter(Navigator.prototype, 'webdriver'));
            check('languages', getter(Navigator.prototype, 'languages'));
            check('plugins', getter(Navigator.prototype, 'plugins'));
            check('platform', getter(Navigator.prototype, 'platform'));
            check('hardwareConcurrency', getter(Navigator.prototype, 'hardwareConcurrency'));
        }
        if (navigator.permissions) check('permissions', navigator.permissions.query);
        if (window.WebGLRenderingContext) check('webgl', WebGLRenderingContext.prototype.getParameter);
        if (window.HTMLCanvasElement) check('canvas', HTMLCanvasElement.prototype.toDataURL);

        return found;
    }

    function webglRenderer() {
        try {
            var gl = document.createElement('canvas').getContext('webgl');
            if (!gl) return null;
            var info = gl.getExtension('WEBGL_debug_renderer_info');
            var renderer = String(gl.getParameter(info ? info.UNMASKED_RENDERER_WEBGL : gl.RENDERER));
            var lose = gl.getExtension('WEBGL_lose_context');
            if (lose) lose.loseContext();
            return renderer.slice(0, 200);
        } catch (e) {
            return null;
        }
    }

    // Properties that automation tools leave behind
    function automationTraces() {
        var names = ['_phantom', 'callPhantom', '__nightmare', 'domAutomation', 'domAutomationController',
            '__selenium_unwrapped', '__webdriver_evaluate', '__driver_evaluate', '__playwright__binding__', '__pwInitScripts'];
        var found = names.filter(function (name) { return name in window; });
        try {
            Object.keys(document).forEach(function (key) {
                if (/^\$?cdc_|^\$wdc_/.test(key)) found.push('cdc');
            });
        } catch (e) { /* ignore */ }
        return found.slice(0, 10);
    }

    function collectEnvironment() {
        var env = {};
        var safe = function (key, fn) {
            try { env[key] = fn(); } catch (e) { env[key] = null; }
        };

        safe('webdriver', function () { return navigator.webdriver === true; });
        safe('automation', automationTraces);
        safe('languages', function () { return (navigator.languages || []).length; });
        safe('plugins', function () { return navigator.plugins ? navigator.plugins.length : null; });
        safe('touchPoints', function () { return navigator.maxTouchPoints || 0; });
        safe('screen', function () { return [screen.width, screen.height]; });
        safe('window', function () { return [window.outerWidth, window.outerHeight]; });
        safe('viewport', function () { return [window.innerWidth, window.innerHeight]; });
        safe('pixelRatio', function () { return window.devicePixelRatio || null; });
        safe('timezone', function () { return Intl.DateTimeFormat().resolvedOptions().timeZone || null; });
        safe('platform', function () { return navigator.platform || null; });
        safe('deviceMemory', function () { return navigator.deviceMemory || null; });
        safe('cookies', function () { return navigator.cookieEnabled === true; });
        safe('uaData', function () {
            var d = navigator.userAgentData;
            return d ? { brands: (d.brands || []).map(function (b) { return b.brand; }), mobile: d.mobile === true, platform: d.platform || null } : null;
        });
        safe('webgl', webglRenderer);
        safe('language', function () { return navigator.language ? String(navigator.language).slice(0, 35) : null; });
        safe('hardwareConcurrency', function () { return navigator.hardwareConcurrency || null; });
        safe('chrome', function () { return typeof window.chrome === 'object' && window.chrome !== null; });
        safe('gecko', function () { return 'mozInnerScreenX' in window; });
        safe('tampered', tamperedNatives);
        env.cdp = cdpDetected;
        env.permissionsInconsistent = permissionsInconsistent;

        return env;
    }

    /**
     * Fire-and-forget report. sendBeacon with text/plain is a simple request:
     * no CORS preflight, and it survives the page being left.
     */
    function sendReport(url, data) {
        try {
            data.hardwareConcurrency = navigator.hardwareConcurrency || null;
            data.client = data.client || null;
            data.page = location.origin + location.pathname;
            var body = JSON.stringify(data);

            if (navigator.sendBeacon && navigator.sendBeacon(url, new Blob([body], { type: 'text/plain' }))) {
                return;
            }

            fetch(url, { method: 'POST', body: body, mode: 'no-cors', keepalive: true }).catch(function () {});
        } catch (e) {
            // Reporting must never break the widget
        }
    }

    function initWidget(container) {
        var sitekey = container.getAttribute('data-sitekey');
        // data-pow-* are the attribute names from before the rename; integrations
        // that still use them keep working.
        var solutionInput = container.querySelector('[data-captcha-solution], [data-pow-solution]');
        var statusEl = container.querySelector('[data-captcha-status], [data-pow-status]');
        var form = container.closest('form');
        var messages = getMessages(container);
        var startOnUse = (container.getAttribute('data-captcha-start') || '').toLowerCase() === 'focus';

        if (!sitekey || !solutionInput || container.captchaInitialized) {
            return;
        }
        container.captchaInitialized = true;

        // Matches /js/captcha-widget.js and the old /js/pow-captcha-widget.js
        var scriptEl = document.querySelector('script[src*="captcha-widget.js"]');
        var serverOrigin = container.getAttribute('data-server-url') || getScriptOrigin(scriptEl);
        var challengeUrl = serverOrigin + '/api/v1/challenge?sitekey=' + encodeURIComponent(sitekey);
        var reportUrl = serverOrigin + '/api/v1/report';

        function report(event, data) {
            data = data || {};
            data.sitekey = sitekey;
            data.event = event;
            sendReport(reportUrl, data);
        }

        // Disable form submit until solved. When starting on use the buttons
        // stay enabled: the submission is held back instead (holdSubmit).
        var submitButtons = form ? form.querySelectorAll('[type="submit"]') : [];
        if (!startOnUse) {
            submitButtons.forEach(function (btn) { btn.disabled = true; });
        }

        var started = false;
        var failed = false;
        // Earliest time (now()) a solution may be sent: the server rejects
        // solutions younger than the site's minimum time.
        var notBefore = 0;
        var pendingSubmit = null;
        var pendingTimer = null;
        // Trust of the user's own submit while the widget sends it again
        var resubmitTrusted = null;

        // Started by pressing the submit button, the status text must not
        // appear before the button is released: it would push the button
        // down, the release would miss it, and the click would be lost.
        var statusHeld = false;
        var heldStatus = null;

        function start(event) {
            if (started) return;
            started = true;
            if (event && event.type === 'pointerdown') {
                statusHeld = true;
                var release = function () {
                    document.removeEventListener('pointerup', release, true);
                    document.removeEventListener('pointercancel', release, true);
                    // After the click that follows the release
                    setTimeout(function () {
                        statusHeld = false;
                        if (heldStatus) setStatus(heldStatus[0], heldStatus[1]);
                        heldStatus = null;
                    }, 0);
                };
                document.addEventListener('pointerup', release, true);
                document.addEventListener('pointercancel', release, true);
            }
            run();
        }

        function holdSubmit(event) {
            event.preventDefault();
            event.stopImmediatePropagation();
            pendingSubmit = { submitter: event.submitter || null, trusted: event.isTrusted === true };
            if (!started) {
                start();
            } else if (solutionInput.value) {
                resumeSubmit();
            }
        }

        function resumeSubmit() {
            if (!pendingSubmit || !form) return;
            clearTimeout(pendingTimer);
            pendingTimer = setTimeout(function () {
                var pending = pendingSubmit;
                pendingSubmit = null;
                pendingTimer = null;
                if (!pending || !document.contains(form)) return;
                var submitter = pending.submitter && pending.submitter.form === form ? pending.submitter : null;
                resubmitTrusted = pending.trusted;
                try {
                    if (typeof form.requestSubmit === 'function') {
                        if (submitter) {
                            form.requestSubmit(submitter);
                        } else {
                            form.requestSubmit();
                        }
                    } else {
                        form.submit();
                    }
                } finally {
                    resubmitTrusted = null;
                }
            }, Math.max(0, notBefore - now()));
        }

        if (startOnUse) {
            if (statusEl) statusEl.replaceChildren();
            ['focusin', 'pointerdown', 'keydown', 'input'].forEach(function (type) {
                (form || container).addEventListener(type, start, { capture: true, passive: true });
            });
        }

        // On submit, add browser properties and interaction counts to the
        // solution. The form data is only read after the submit event, so the
        // changed value is what gets sent.
        var environment = null;

        if (form) {
            form.addEventListener('submit', function (event) {
                if (startOnUse && !failed && (!solutionInput.value || now() < notBefore)) {
                    holdSubmit(event);
                    return;
                }

                try {
                    if (!solutionInput.value) return;
                    var solution = JSON.parse(solutionInput.value);
                    var client = environment || collectEnvironment();
                    endStroke();
                    client.behaviour = behaviourSnapshot();
                    client.submitMs = Math.round(now() - pageStart);
                    // form.requestSubmit() from a script fires an untrusted submit event
                    client.submitTrusted = resubmitTrusted !== null ? resubmitTrusted : event.isTrusted === true;
                    client.focusAtSubmit = document.hasFocus();
                    solution.client = client;
                    solutionInput.value = JSON.stringify(solution);
                } catch (e) {
                    // The solution itself stays valid
                }

                // A form sent by script (AJAX, e.g. Contact Form 7 or a login
                // popup) stays on the page, but its solution is used up. Fetch
                // a new challenge so the next attempt works too. Forms that
                // leave the page are not prevented and need nothing.
                setTimeout(function () {
                    if (event.defaultPrevented && document.contains(container)) {
                        refresh();
                    }
                }, 0);
            }, true);
        }

        function setStatus(text, cssClass) {
            if (statusHeld) {
                heldStatus = [text, cssClass];
                return;
            }
            if (statusEl) {
                var span = document.createElement('span');
                span.className = 'captcha-' + cssClass;
                span.textContent = text;
                statusEl.replaceChildren(span);
            }
        }

        // On any error the buttons are released again: whether a submission
        // without a solution is accepted is decided by the site's backend
        // (e.g. fail-open when the captcha server is unreachable).
        function enableSubmit() {
            submitButtons.forEach(function (btn) { btn.disabled = false; });
        }

        function fail(text) {
            setStatus(text, 'error');
            enableSubmit();
            running = false;
            // A held-back submission goes out without a solution: whether it
            // is accepted is up to the site's backend, as with the buttons.
            failed = true;
            notBefore = 0;
            resumeSubmit();
        }

        var running = false;

        function refresh() {
            if (running) return;
            solutionInput.value = '';
            if (!startOnUse) {
                submitButtons.forEach(function (btn) { btn.disabled = true; });
            }
            failed = false;
            run();
        }

        function run() {
        running = true;
        setStatus(messages.loading, 'loading');

        var loadStart = now();
        var loadMs = null;

        fetch(challengeUrl)
            .then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            })
            .then(function (challenge) {
                loadMs = Math.round(now() - loadStart);
                // Measured from the response, which arrives after issuedAt was
                // set, plus a margin: the local wait is never shorter than the
                // age the server computes.
                var minElapsed = typeof challenge.minElapsed === 'number' ? challenge.minElapsed : 0;
                notBefore = minElapsed > 0 ? now() + minElapsed * 1000 + 250 : 0;
                setStatus(messages.solving, 'solving');

                var worker;
                try {
                    worker = createWorker();
                } catch (err) {
                    // e.g. a Content-Security-Policy without worker-src blob:
                    fail(messages.error);
                    report('worker_error', { salt: challenge.salt, loadMs: loadMs, error: String(err && err.message || err) });
                    return;
                }

                var solveStart = now();

                worker.onmessage = function (e) {
                    var data = e.data;

                    if (data.found) {
                        var solution = {
                            sitekey: challenge.sitekey,
                            salt: challenge.salt,
                            targetHash: challenge.targetHash,
                            difficulty: challenge.difficulty,
                            issuedAt: challenge.issuedAt,
                            signature: challenge.signature,
                            nonce: data.nonce
                        };

                        solutionInput.value = JSON.stringify(solution);
                        environment = collectEnvironment();
                        setStatus(messages.done, 'done');
                        enableSubmit();
                        running = false;
                        worker.terminate();
                        report('solved', { salt: challenge.salt, loadMs: loadMs, solveMs: Math.round(now() - solveStart), nonce: data.nonce, client: environment });
                        resumeSubmit();
                    } else if (data.progress !== undefined) {
                        var pct = Math.round(data.progress * 100);
                        setStatus(messages.solving + ' ' + pct + '%', 'solving');
                    } else if (data.crashed) {
                        fail(messages.error);
                        worker.terminate();
                        report('worker_error', { salt: challenge.salt, loadMs: loadMs, solveMs: Math.round(now() - solveStart), error: data.message });
                    } else if (data.error) {
                        fail(messages.failed);
                        worker.terminate();
                        report('solve_failed', { salt: challenge.salt, loadMs: loadMs, solveMs: Math.round(now() - solveStart), error: data.error });
                    }
                };

                worker.onerror = function (event) {
                    fail(messages.error);
                    worker.terminate();
                    report('worker_error', { salt: challenge.salt, loadMs: loadMs, solveMs: Math.round(now() - solveStart), error: (event && event.message) || 'Worker error' });
                };

                worker.postMessage({
                    salt: challenge.salt,
                    targetHash: challenge.targetHash,
                    difficulty: challenge.difficulty
                });
            })
            .catch(function (err) {
                fail(messages.loadFailed);
                report('load_failed', { loadMs: Math.round(now() - loadStart), error: String(err && err.message || err) });
            });
        }

        if (!startOnUse) {
            started = true;
            run();
        }
    }

    var SELECTOR = '[data-captcha], [data-pow-captcha]';

    function init() {
        document.querySelectorAll(SELECTOR).forEach(initWidget);

        // Forms added later (popups loaded by AJAX, single-page navigation)
        // get their widget started as well.
        if (window.MutationObserver) {
            new MutationObserver(function (mutations) {
                mutations.forEach(function (mutation) {
                    mutation.addedNodes.forEach(function (node) {
                        if (node.nodeType !== 1) return;
                        if (node.matches(SELECTOR)) initWidget(node);
                        node.querySelectorAll(SELECTOR).forEach(initWidget);
                    });
                });
            }).observe(document.documentElement, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
