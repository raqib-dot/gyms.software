/**
 * KioskSounds — synthesized audio cues for kiosk UX.
 *
 * Uses the Web Audio API (oscillator synthesis) so there are no WAV file
 * loads, no Content-Security-Policy issues, and no network round-trips.
 *
 * Unlock strategy:
 *   AudioContext.resume() must be called inside a user-gesture handler.
 *   We register a capture-phase listener on 'pointerdown', 'touchstart', and
 *   'keydown' so the context is unlocked on the very first tap — well before
 *   any sign-in API response arrives.  By the time playSuccess/playError is
 *   called the context is already running.
 */

const KioskSounds = (() => {
  'use strict'

  // ── AudioContext ────────────────────────────────────────────────────────────
  let _ctx = null

  function getCtx() {
    if (!_ctx) {
      try {
        _ctx = new (window.AudioContext || window.webkitAudioContext)()
      } catch {
        return null
      }
    }
    return _ctx
  }

  // ── Per-sound throttle ──────────────────────────────────────────────────────
  // Each sound tracks its own last-played timestamp so fingerprint phase
  // transitions (ready → captured → success) cannot block one another even
  // when they fire in quick succession.
  const throttle = {}

  function canPlay(key, ms) {
    const now = Date.now()
    if (throttle[key] && now < throttle[key]) return false
    throttle[key] = now + ms
    return true
  }

  // ── Unlock ──────────────────────────────────────────────────────────────────
  let gestureSeen = false

  function resumeCtx() {
    const c = getCtx()
    if (!c || c.state === 'running') return
    c.resume().catch(() => {})
  }

  function onGesture() {
    gestureSeen = true
    resumeCtx()
  }

  ;['pointerdown', 'touchstart', 'keydown'].forEach((evt) => {
    document.addEventListener(evt, onGesture, { capture: true, passive: true })
  })

  // Re-resume if the browser suspends the context when the tab is hidden.
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && gestureSeen) resumeCtx()
  })

  // Public unlock() kept for back-compat with legacy kiosk code that calls it.
  function unlock() {
    gestureSeen = true
    resumeCtx()
    return Promise.resolve()
  }

  // ── Synthesis helper ────────────────────────────────────────────────────────
  function tone(c, frequency, type, startSec, durationSec, peakGain) {
    const osc = c.createOscillator()
    const env = c.createGain()
    osc.connect(env)
    env.connect(c.destination)

    osc.type = type
    osc.frequency.setValueAtTime(frequency, startSec)

    // Short linear attack then ramp to silence — click-free.
    env.gain.setValueAtTime(0, startSec)
    env.gain.linearRampToValueAtTime(peakGain, startSec + 0.006)
    env.gain.linearRampToValueAtTime(0, startSec + durationSec)

    osc.start(startSec)
    osc.stop(startSec + durationSec + 0.02)
  }

  // Plays `fn(ctx)` immediately if the context is running; otherwise attempts
  // a resume first (last-resort fallback — should not be needed after unlock).
  function withCtx(fn) {
    const c = getCtx()
    if (!c) return
    if (c.state === 'running') {
      fn(c)
    } else {
      c.resume().then(() => fn(c)).catch(() => {})
    }
  }

  // ── Sound definitions ───────────────────────────────────────────────────────

  function playSuccess() {
    if (!canPlay('success', 600)) return
    withCtx((c) => {
      const t = c.currentTime
      // Two-note rising chime: A5 → C#6 (major third up)
      tone(c, 880,  'sine', t,        0.18, 0.35)
      tone(c, 1109, 'sine', t + 0.12, 0.28, 0.40)
    })
  }

  function playError() {
    if (!canPlay('error', 900)) return
    withCtx((c) => {
      const t = c.currentTime
      // Four short descending square-wave pulses
      ;[260, 240, 220, 200].forEach((freq, i) => {
        tone(c, freq, 'square', t + i * 0.16, 0.09, 0.20)
      })
    })
  }

  function playPhotoRequired() {
    if (!canPlay('photo', 850)) return
    withCtx((c) => {
      const t = c.currentTime
      // Two ascending medium sine beeps
      tone(c, 660, 'sine', t,        0.18, 0.30)
      tone(c, 740, 'sine', t + 0.28, 0.18, 0.30)
    })
  }

  function playFingerprintReady() {
    if (!canPlay('fp_ready', 500)) return
    withCtx((c) => {
      const t = c.currentTime
      // Single soft ping — "place your finger now"
      tone(c, 720, 'sine', t, 0.22, 0.28)
    })
  }

  function playFingerprintCaptured() {
    // Own throttle key — fires independently of playFingerprintReady even
    // when the user places their finger immediately after the ready ping.
    if (!canPlay('fp_captured', 400)) return
    withCtx((c) => {
      const t = c.currentTime
      // Three-note ascending chime — clear "got it, release your finger" cue
      tone(c, 660,  'sine', t,        0.10, 0.28)
      tone(c, 880,  'sine', t + 0.10, 0.12, 0.35)
      tone(c, 1109, 'sine', t + 0.22, 0.18, 0.40)
    })
  }

  function playFingerprintAllComplete() {
    if (!canPlay('fp_all_complete', 1200)) return
    withCtx((c) => {
      const t = c.currentTime
      // Three-note triumphant ascending major chord (A5 → C#6 → F#6)
      tone(c, 880,  'sine', t,        0.20, 0.38)
      tone(c, 1109, 'sine', t + 0.14, 0.22, 0.42)
      tone(c, 1480, 'sine', t + 0.30, 0.28, 0.48)
      // Crisp tick click after the chime settles
      tone(c, 1800, 'sine', t + 0.58, 0.04, 0.55)
    })
  }

  return { unlock, playSuccess, playError, playPhotoRequired, playFingerprintReady, playFingerprintCaptured, playFingerprintAllComplete }
})()

if (typeof window !== 'undefined') {
  window.KioskSounds = KioskSounds
}

export default KioskSounds
