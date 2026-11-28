// @ts-check

/**
 * Tiny WebAudio chime used to alert the cashier when a new order lands
 * in the Order Hub. Auto-suspended browsers (until
 * the cashier interacts with the page) are handled by lazy-creating the
 * AudioContext on first play attempt — if the user hasn't tapped yet,
 * the chime is silently dropped rather than throwing.
 *
 * Pleasant rather than insistent: two short tones, ~280ms total.
 */

const MUTE_STORAGE_KEY = 'pos.register.chime.muted';

let ctx = null;
let lastPlayedAt = 0;

function getContext() {
    if (ctx) return ctx;
    if (typeof window === 'undefined') return null;
    const AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return null;
    try {
        ctx = new AC();
        return ctx;
    } catch (_e) {
        return null;
    }
}

function isMuted() {
    try {
        return typeof localStorage !== 'undefined' && localStorage.getItem(MUTE_STORAGE_KEY) === '1';
    } catch (_e) {
        return false;
    }
}

export function setChimeMuted(muted) {
    try {
        if (typeof localStorage !== 'undefined') {
            if (muted) localStorage.setItem(MUTE_STORAGE_KEY, '1');
            else localStorage.removeItem(MUTE_STORAGE_KEY);
        }
    } catch (_e) { /* ignore */ }
}

export function isChimeMuted() {
    return isMuted();
}

/**
 * Play the new-order chime. Throttled to once per 3 seconds so a
 * batch of new orders doesn't machine-gun the speakers.
 */
export function playPayAtCounterChime() {
    if (isMuted()) return;
    const now = Date.now();
    if (now - lastPlayedAt < 3000) return;
    lastPlayedAt = now;

    const audio = getContext();
    if (!audio) return;
    if (audio.state === 'suspended') {
        // Browser is gating WebAudio until first user gesture. We do not
        // try to resume — that requires a transient user activation. The
        // chime is "best-effort" — a missed chime is fine, the badge
        // surfaces the order regardless.
        audio.resume?.().catch(() => {});
        return;
    }

    const now2 = audio.currentTime;
    const tones = [
        { freq: 880, start: 0, dur: 0.12 },
        { freq: 1320, start: 0.16, dur: 0.16 },
    ];
    for (const tone of tones) {
        const osc = audio.createOscillator();
        const gain = audio.createGain();
        osc.type = 'sine';
        osc.frequency.value = tone.freq;
        gain.gain.setValueAtTime(0, now2 + tone.start);
        gain.gain.linearRampToValueAtTime(0.18, now2 + tone.start + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, now2 + tone.start + tone.dur);
        osc.connect(gain);
        gain.connect(audio.destination);
        osc.start(now2 + tone.start);
        osc.stop(now2 + tone.start + tone.dur + 0.02);
    }
}
