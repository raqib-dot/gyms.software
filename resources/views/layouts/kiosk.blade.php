<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
@php
    $kioskSettings = is_array($kioskSettings ?? null)
        ? $kioskSettings
        : (is_array($gym->kiosk_settings ?? null) ? $gym->kiosk_settings : []);
    $kioskTheme = (string) ($kioskSettings['theme'] ?? 'dark');
    $kioskIdleTimeoutSeconds = max(30, min(300, (int) ($kioskSettings['idle_timeout'] ?? 60)));
    $kioskReactViewData = request()->attributes->get('kiosk_react_view_data', []);
    if (is_array($kioskReactViewData)) {
        $kioskReactScreen = $kioskReactScreen ?? ($kioskReactViewData['kioskReactScreen'] ?? '');
        $kioskReactPayload = $kioskReactPayload ?? ($kioskReactViewData['kioskReactPayload'] ?? []);
    }
    $kioskHasToken = isset($kioskToken) && filled($kioskToken);
    $kioskLinkType = request()->attributes->get('kiosk_link_type');
    $kioskLinkType = is_string($kioskLinkType) ? $kioskLinkType : null;
    $kioskHomeRouteName = \App\Models\KioskLink::routeNameForType($kioskLinkType);
    $kioskHomeUrl = $kioskHasToken ? route($kioskHomeRouteName, ['token' => $kioskToken]) : null;
    $kioskTimezone = is_string($gym->timezone ?? null) && trim((string) $gym->timezone) !== ''
        ? (string) $gym->timezone
        : (string) config('app.timezone', 'UTC');
@endphp

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="gym-id" content="{{ $gym->id ?? '' }}">

    <x-seo-meta 
        :title="($gym->name ?? config('app.name')) . ' - Kiosk Check-In'"
        :description="'Self-service check-in kiosk for ' . ($gym->name ?? 'gym') . '. Quick and easy member check-in with PIN, fingerprint, or QR code.'"
        :noindex="true"
    />

    <!-- Prevent sleep/screen dimming -->
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">

    {{-- kiosk.css carries the same tokens, base styles and kiosk rules out of
         the same files app.css uses, plus only the Tailwind utilities the
         kiosk source mentions — 170 KB against 648 KB. On these boards the
         stylesheet is always a cache hit, so that is parse time saved on
         every load. --}}
    @vite(['resources/css/kiosk.css', 'resources/js/kiosk/index.tsx'])

    <style>
        /* Kiosk-specific overrides */
        html, body {
            height: 100%;
            overflow-x: hidden;
            overflow-y: hidden;
            touch-action: manipulation;
            -webkit-user-select: none;
            user-select: none;
        }

        /* Prevent text selection */
        * {
            -webkit-touch-callout: none;
        }

        /* Allow buttons to be clickable */
        button, a, input, select, textarea {
            -webkit-user-select: auto;
            user-select: auto;
            pointer-events: auto;
        }

        /* Large touch targets */
        .kiosk-btn {
            min-height: 64px;
            min-width: 64px;
        }

        /* Full-screen container */
        .kiosk-container {
            height: 100vh;
            height: 100dvh;
            width: 100%;
            max-width: 100%;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        /*
         * Keep header/footer fixed in view, but allow the main content to scroll.
         * (Fixes cases where the PIN keypad is taller than the available viewport.)
         */
        .kiosk-container > main {
            min-height: 0;
            overflow-y: auto;
            -webkit-overflow-scrolling: touch;
            overscroll-behavior-y: contain;
        }

        /* Animated background */
        .kiosk-bg {
            --brand-primary: var(--color-primary-500, #6366f1);
            --brand-primary-strong: var(--color-primary-700, #4338ca);
            --brand-secondary: var(--color-secondary-500, #14b8a6);
            --brand-secondary-soft: var(--color-secondary-300, #5eead4);

            background-color: #0b0f19;
            background: linear-gradient(160deg, #0b0f19 0%, #0b1220 52%, #0b0f19 100%);
            position: relative;
            overflow: hidden;
        }

        body[data-kiosk-theme="light"].kiosk-bg {
            --brand-primary: var(--color-primary-400, #60a5fa);
            --brand-primary-strong: var(--color-primary-600, #4f46e5);
            --brand-secondary: var(--color-secondary-400, #2dd4bf);
            --brand-secondary-soft: var(--color-secondary-200, #99f6e4);
        }

        /*
         * Some kiosk screens (like member registration) must scroll vertically.
         * Those pages may override `overflow` on body/html, which can expose the
         * animated background pseudo-element (200% size) and create horizontal scroll.
         *
         * Force horizontal scrolling off globally for kiosk pages.
         */
        html body.kiosk-bg {
            overflow-x: hidden !important;
        }

        .kiosk-bg::before {
            content: '';
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            background: radial-gradient(70rem 46rem at 8% 24%, rgba(59, 130, 246, 0.15) 0%, transparent 72%);
            opacity: 1;
            filter: blur(8px);
            z-index: 0;
            pointer-events: none;
        }

        .kiosk-bg::after {
            content: '';
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            background:
                radial-gradient(68rem 44rem at 92% 20%, rgba(16, 185, 129, 0.15) 0%, transparent 74%),
                linear-gradient(140deg, rgba(255, 255, 255, 0.018) 0%, rgba(255, 255, 255, 0.003) 44%, rgba(255, 255, 255, 0.01) 68%, rgba(255, 255, 255, 0.003) 100%);
            opacity: 1;
            filter: blur(10px);
            z-index: 0;
            pointer-events: none;
        }
        
        .kiosk-container {
            position: relative;
            z-index: 1;
        }
        
        .kiosk-container > * {
            position: relative;
            z-index: 2;
        }

        /* PIN pad styling
         * Size the keypad based on viewport height so it fits on 9.7" tablets without scrolling.
         */
        .pin-pad {
            --pin-key: clamp(64px, 11vh, 120px);
            --pin-gap: clamp(8px, 1.4vh, 14px);

            display: grid;
            grid-template-columns: repeat(3, var(--pin-key));
            grid-auto-rows: var(--pin-key);
            gap: var(--pin-gap);
            justify-content: center;
            margin: 0 auto;
            touch-action: manipulation;
        }

        @media (max-width: 480px) {
            .pin-pad {
                --pin-key: clamp(56px, 16vw, 86px);
                --pin-gap: 10px;
            }
        }

        /* PIN display dots */
        .pin-dots {
            display: flex;
            gap: clamp(10px, 2vh, 16px);
            justify-content: center;
            margin-bottom: clamp(14px, 2.5vh, 32px);
        }

        .pin-dot {
            width: clamp(12px, 2vh, 20px);
            height: clamp(12px, 2vh, 20px);
            border-radius: 50%;
            background: rgba(255,255,255,0.3);
            transition: all 0.2s ease;
        }

        /* Tighten vertical spacing on smaller-height kiosks */
        @media (max-height: 820px) {
            .kiosk-container > main {
                padding: 16px !important;
            }

        }

        .pin-dot.filled {
            background: white;
            box-shadow: 0 0 10px rgba(255,255,255,0.5);
        }

        /* Text wrapping and responsive fixes */
        .kiosk-btn {
            min-height: 64px;
            min-width: 64px;
            width: 100%;
            max-width: 300px;
        }

        @media (max-width: 768px) {
            .kiosk-btn {
                width: 100%;
                max-width: none;
                /* Reduce the “tabbed” look (too much left offset on tablets) */
                gap: 0.75rem; /* 12px (was gap-4 = 16px) */
                padding-left: 1.5rem;  /* 24px (was px-8 = 32px) */
                padding-right: 1.5rem; /* 24px (was px-8 = 32px) */
            }

            .flex-col.sm\:flex-row {
                flex-direction: column !important;
            }
        }

        /* Button text fixes */
        .kiosk-btn .text-left {
            text-align: left;
            white-space: normal;
            word-break: break-word;
        }

        .kiosk-btn .text-xl {
            font-size: 1.25rem !important;
            line-height: 1.2;
        }

        .kiosk-btn .text-sm {
            font-size: 0.875rem !important;
            line-height: 1.2;
        }

        /* Responsive text fixes */
        @media (max-width: 768px) {
            .text-4xl {
                font-size: 2rem !important;
            }
            .text-5xl {
                font-size: 2.5rem !important;
            }
            .text-3xl {
                font-size: 1.75rem !important;
            }
            .text-xl {
                font-size: 1.25rem !important;
            }
        }

        /*
         * Landscape-only kiosk UX.
         *
         * Web pages cannot reliably lock orientation across all browsers, but kiosk tablet wrappers do.
         * This overlay ensures that if a user does open the kiosk in portrait (e.g. a browser), they
         * get an explicit "rotate device" prompt instead of a broken layout.
         */
        #kiosk-rotate-overlay { display: none; }
        @media (orientation: portrait) and (max-width: 640px) {
            #kiosk-rotate-overlay { display: flex; }
            #kiosk-app { display: none; }
        }

        #kiosk-idle-dim-overlay {
            position: fixed;
            inset: 0;
            z-index: 40;
            background: rgba(3, 8, 20, 0.62);
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s ease;
        }

        body.kiosk-idle-dimmed #kiosk-idle-dim-overlay {
            opacity: 1;
            pointer-events: auto;
        }
    </style>

</head>
<body class="kiosk-bg kiosk-react-body" data-kiosk-theme="{{ $kioskTheme }}" data-idle-timeout="{{ $kioskIdleTimeoutSeconds }}" data-idle-mode="reload" data-idle-warning="0" data-kiosk-home="{{ $kioskHomeUrl }}" data-kiosk-timezone="{{ $kioskTimezone }}">
    <div id="kiosk-rotate-overlay" class="fixed inset-0 z-[9999] items-center justify-center p-8 text-center text-white">
        <div>
            <div class="text-3xl font-semibold">Rotate device</div>
            <div class="mt-3 text-lg opacity-80">This kiosk is designed for landscape mode.</div>
        </div>
    </div>
    <div id="kiosk-idle-dim-overlay" aria-hidden="true"></div>

    <div class="kiosk-container" id="kiosk-app">

        <!-- Main content area -->
        <main class="kiosk-react-main flex-1 w-full min-h-0 overflow-hidden">
            <div class="kiosk-react-wrapper h-full w-full">
                @include('kiosk.partials.react-shell')
            </div>
        </main>

    </div>

    <script @cspNonce>

        // Prevent context menu (right click) — allow on inputs so users can paste
        document.addEventListener('contextmenu', e => {
            if (e.target.closest('input, textarea, select')) return;
            e.preventDefault();
        });

        // Kiosk sounds fallback — Web Audio API synthesis.
        // Runs only when the Vite bundle didn't register window.KioskSounds
        // (e.g. stale build, bundle load failure).  Mirrors kiosk-sounds.js exactly.
        if (!window.KioskSounds) {
            (function setupKioskSounds() {
                var _ctx = null;
                function getCtx() {
                    if (!_ctx) {
                        try { _ctx = new (window.AudioContext || window.webkitAudioContext)(); } catch { return null; }
                    }
                    return _ctx;
                }

                var throttle = {};
                function canPlay(key, ms) {
                    var now = Date.now();
                    if (throttle[key] && now < throttle[key]) return false;
                    throttle[key] = now + ms;
                    return true;
                }

                var gestureSeen = false;
                function resumeCtx() {
                    var c = getCtx();
                    if (!c || c.state === 'running') return;
                    c.resume().catch(function() {});
                }
                function onGesture() { gestureSeen = true; resumeCtx(); }
                ['pointerdown', 'touchstart', 'keydown'].forEach(function(evt) {
                    document.addEventListener(evt, onGesture, { capture: true, passive: true });
                });
                document.addEventListener('visibilitychange', function() {
                    if (document.visibilityState === 'visible' && gestureSeen) resumeCtx();
                });

                function unlock() { gestureSeen = true; resumeCtx(); return Promise.resolve(); }

                function tone(c, frequency, type, startSec, durationSec, peakGain) {
                    var osc = c.createOscillator();
                    var env = c.createGain();
                    osc.connect(env);
                    env.connect(c.destination);
                    osc.type = type;
                    osc.frequency.setValueAtTime(frequency, startSec);
                    env.gain.setValueAtTime(0, startSec);
                    env.gain.linearRampToValueAtTime(peakGain, startSec + 0.006);
                    env.gain.linearRampToValueAtTime(0, startSec + durationSec);
                    osc.start(startSec);
                    osc.stop(startSec + durationSec + 0.02);
                }

                function withCtx(fn) {
                    var c = getCtx();
                    if (!c) return;
                    if (c.state === 'running') { fn(c); }
                    else { c.resume().then(function() { fn(c); }).catch(function() {}); }
                }

                function playSuccess() {
                    if (!canPlay('success', 600)) return;
                    withCtx(function(c) {
                        var t = c.currentTime;
                        tone(c, 880,  'sine', t,        0.18, 0.35);
                        tone(c, 1109, 'sine', t + 0.12, 0.28, 0.40);
                    });
                }

                function playError() {
                    if (!canPlay('error', 900)) return;
                    withCtx(function(c) {
                        var t = c.currentTime;
                        [260, 240, 220, 200].forEach(function(freq, i) {
                            tone(c, freq, 'square', t + i * 0.16, 0.09, 0.20);
                        });
                    });
                }

                function playPhotoRequired() {
                    if (!canPlay('photo', 850)) return;
                    withCtx(function(c) {
                        var t = c.currentTime;
                        tone(c, 660, 'sine', t,        0.18, 0.30);
                        tone(c, 740, 'sine', t + 0.28, 0.18, 0.30);
                    });
                }

                function playFingerprintReady() {
                    if (!canPlay('fp_ready', 500)) return;
                    withCtx(function(c) {
                        var t = c.currentTime;
                        tone(c, 720, 'sine', t, 0.22, 0.28);
                    });
                }

                function playFingerprintCaptured() {
                    if (!canPlay('fp_captured', 400)) return;
                    withCtx(function(c) {
                        var t = c.currentTime;
                        tone(c, 660,  'sine', t,        0.10, 0.28);
                        tone(c, 880,  'sine', t + 0.10, 0.12, 0.35);
                        tone(c, 1109, 'sine', t + 0.22, 0.18, 0.40);
                    });
                }

                function playFingerprintAllComplete() {
                    if (!canPlay('fp_all_complete', 1200)) return;
                    withCtx(function(c) {
                        var t = c.currentTime;
                        tone(c, 880,  'sine', t,        0.20, 0.38);
                        tone(c, 1109, 'sine', t + 0.14, 0.22, 0.42);
                        tone(c, 1480, 'sine', t + 0.30, 0.28, 0.48);
                        tone(c, 1800, 'sine', t + 0.58, 0.04, 0.55);
                    });
                }

                window.KioskSounds = { unlock: unlock, playSuccess: playSuccess, playError: playError, playPhotoRequired: playPhotoRequired, playFingerprintReady: playFingerprintReady, playFingerprintCaptured: playFingerprintCaptured, playFingerprintAllComplete: playFingerprintAllComplete };
            })();
        }

        // Audio debug overlay (production-friendly).
        // Enable by appending: ?debug_audio=1
        (function maybeShowAudioDebug() {
            try {
                const params = new URLSearchParams(window.location.search || '');
                if (params.get('debug_audio') !== '1') return;

                const panel = document.createElement('div');
                panel.style.position = 'fixed';
                panel.style.bottom = '12px';
                panel.style.left = '12px';
                panel.style.right = '12px';
                panel.style.zIndex = '99999';
                panel.style.background = 'rgba(0,0,0,0.85)';
                panel.style.color = '#fff';
                panel.style.padding = '12px';
                panel.style.borderRadius = '12px';
                panel.style.fontFamily = 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace';
                panel.style.fontSize = '12px';
                panel.style.maxWidth = '820px';
                panel.style.margin = '0 auto';

                const title = document.createElement('div');
                title.textContent = 'AUDIO DEBUG (debug_audio=1)';
                title.style.fontWeight = '700';
                title.style.marginBottom = '8px';

                const pre = document.createElement('pre');
                pre.style.whiteSpace = 'pre-wrap';
                pre.style.margin = '0 0 10px 0';
                pre.textContent = 'Collecting...';

                const btnRow = document.createElement('div');
                btnRow.style.display = 'flex';
                btnRow.style.gap = '8px';
                btnRow.style.flexWrap = 'wrap';

                const mkBtn = (label) => {
                    const b = document.createElement('button');
                    b.textContent = label;
                    b.style.background = '#fff';
                    b.style.color = '#111';
                    b.style.border = 'none';
                    b.style.borderRadius = '10px';
                    b.style.padding = '10px 12px';
                    b.style.fontWeight = '700';
                    b.style.cursor = 'pointer';
                    return b;
                };

                const testBeepBtn = mkBtn('Test beep');
                const testSuccessBtn = mkBtn('Test success');

                btnRow.appendChild(testBeepBtn);
                btnRow.appendChild(testSuccessBtn);

                panel.appendChild(title);
                panel.appendChild(pre);
                panel.appendChild(btnRow);
                document.body.appendChild(panel);

                const state = {
                    hasKioskSounds: !!window.KioskSounds,
                    origin: String(window.location.origin || ''),
                    href: String(window.location.href || ''),
                    beepUrl: '/sounds/kiosk-beep.wav',
                    successUrl: '/sounds/kiosk-success.wav',
                    beepHead: null,
                    successHead: null,
                    lastPlay: null,
                };

                const render = () => {
                    pre.textContent = JSON.stringify(state, null, 2);
                };

                render();

                const head = async (urlKey, url) => {
                    try {
                        const res = await fetch(url, { method: 'HEAD', cache: 'no-store' });
                        state[urlKey] = { ok: res.ok, status: res.status };
                    } catch (e) {
                        state[urlKey] = { ok: false, error: String(e?.message || e || 'HEAD failed') };
                    }
                    render();
                };

                head('beepHead', state.beepUrl);
                head('successHead', state.successUrl);

                const safePlay = async (fnName) => {
                    if (!window.KioskSounds || typeof window.KioskSounds[fnName] !== 'function') {
                        state.lastPlay = { fn: fnName, ok: false, error: 'window.KioskSounds missing or not a function' };
                        render();
                        return;
                    }

                    try {
                        await window.KioskSounds.unlock?.();
                    } catch (e) {
                        // ignore unlock errors
                    }

                    try {
                        window.KioskSounds[fnName]();
                        state.lastPlay = { fn: fnName, ok: true, at: new Date().toISOString() };
                    } catch (e) {
                        state.lastPlay = { fn: fnName, ok: false, error: String(e?.message || e || 'play failed') };
                    }
                    render();
                };

                testBeepBtn.addEventListener('click', () => safePlay('playError'));
                testSuccessBtn.addEventListener('click', () => safePlay('playSuccess'));
            } catch {
                // ignore
            }
        })();

        // Keep screen awake (where supported)
        if ('wakeLock' in navigator) {
            navigator.wakeLock.request('screen').catch(() => {});
        }

        // Idle timeout: reset kiosk screens back to their home state.
        // Supports two modes:
        // - reload (default): full page reload after inactivity
        // - dim: dark overlay after inactivity; tap to wake
        (function setupKioskIdleTimeout() {
            const idleMode = String(document.body?.dataset?.idleMode || 'reload').toLowerCase();
            const idleSeconds = Number(document.body?.dataset?.idleTimeout || 0);
            if (!Number.isFinite(idleSeconds) || idleSeconds <= 0) return;
            const warningSecondsRaw = Number(document.body?.dataset?.idleWarning || 0);
            const warningSeconds = Number.isFinite(warningSecondsRaw) ? Math.max(0, Math.floor(warningSecondsRaw)) : 0;
            const hasWarning = idleMode !== 'dim' && warningSeconds > 0 && warningSeconds < idleSeconds;

            const ms = Math.max(5, idleSeconds) * 1000;
            const warningMs = hasWarning ? warningSeconds * 1000 : 0;

            const homeUrl = String(document.body?.dataset?.kioskHome || '').trim();
            const loadedAt = Date.now();
            // How long a kiosk may stay on one loaded page before an idle moment
            // is used to pick up a deploy or a settings change.
            const STALE_PAGE_MS = 30 * 60 * 1000;

            const atKioskHome = () => {
                if (homeUrl === '') {
                    return false;
                }

                try {
                    // Compare paths only: the terminal may have been unlocked with
                    // a ?secret= that the home route does not carry.
                    return new URL(homeUrl, window.location.href).pathname === window.location.pathname;
                } catch {
                    return false;
                }
            };
            let timeoutId = null;
            let warningId = null;
            let warningShown = false;
            const dimOverlayEl = document.getElementById('kiosk-idle-dim-overlay');
            const dispatchIdleEvent = (name, detail = {}, cancelable = false) => {
                try {
                    const event = new CustomEvent(name, { detail, cancelable });
                    return document.dispatchEvent(event);
                } catch {
                    return true;
                }
            };

            const setDimmed = (isDimmed) => {
                if (idleMode !== 'dim') {
                    return;
                }

                document.body.classList.toggle('kiosk-idle-dimmed', isDimmed);
                if (dimOverlayEl) {
                    dimOverlayEl.setAttribute('aria-hidden', isDimmed ? 'false' : 'true');
                }
            };

            const onTimeout = () => {
                if (idleMode === 'dim') {
                    setDimmed(true);
                    return;
                }
                const shouldContinue = dispatchIdleEvent('kiosk:idle-timeout', {
                    idleSeconds,
                    warningSeconds: hasWarning ? warningSeconds : 0,
                    mode: idleMode,
                    action: 'reload',
                }, true);
                if (!shouldContinue) {
                    return;
                }

                try {
                    // Already sitting on the home screen, which is exactly what a
                    // reload would rebuild. Measured on the terminal, that rebuild
                    // costs 1.17s of blank screen — paid every idle timeout, all
                    // day, so a member walking up to a quiet kiosk waits through
                    // it for nothing. Leave the loaded page alone; the occasional
                    // refresh below still lets deploys and settings land.
                    if (atKioskHome()) {
                        if (Date.now() - loadedAt >= STALE_PAGE_MS) {
                            window.location.reload();
                        }
                        return;
                    }

                    // Anywhere else, going home is the point of the timeout — a
                    // half-filled form must not be left on screen for the next
                    // person.
                    window.location.assign(homeUrl || window.location.href);
                } catch {
                    // ignore
                }
            };

            const onWarning = () => {
                if (!hasWarning || warningShown) {
                    return;
                }
                warningShown = true;
                dispatchIdleEvent('kiosk:idle-warning', {
                    idleSeconds,
                    secondsRemaining: warningSeconds,
                    mode: idleMode,
                });
            };

            const reset = () => {
                if (timeoutId) {
                    clearTimeout(timeoutId);
                }
                if (warningId) {
                    clearTimeout(warningId);
                }
                if (warningShown) {
                    warningShown = false;
                    dispatchIdleEvent('kiosk:idle-warning-clear', { idleSeconds, mode: idleMode });
                }
                setDimmed(false);
                if (hasWarning) {
                    warningId = setTimeout(onWarning, Math.max(0, ms - warningMs));
                }
                timeoutId = setTimeout(onTimeout, ms);
            };

            window.KioskIdle = {
                reset,
                triggerTimeout: onTimeout,
                config: {
                    mode: idleMode,
                    idleSeconds,
                    warningSeconds: hasWarning ? warningSeconds : 0,
                },
            };

            // Activity that should keep the kiosk "awake".
            ['pointerdown', 'pointermove', 'touchstart', 'keydown', 'scroll'].forEach((evt) => {
                document.addEventListener(evt, reset, { passive: true });
            });

            if (dimOverlayEl && idleMode === 'dim') {
                dimOverlayEl.addEventListener('pointerdown', reset, { passive: true });
                dimOverlayEl.addEventListener('touchstart', reset, { passive: true });
            }

            reset();
        })();
    </script>

</body>
</html>
