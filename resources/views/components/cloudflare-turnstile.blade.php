@props([
    'theme' => 'auto',
    'size' => 'normal',
])

@if (!app()->environment(['local', 'testing']) && config('services.cloudflare_turnstile.enabled') && config('services.cloudflare_turnstile.sitekey'))
    @once
        {{--
            Rendered explicitly so the form can wait for the check. Cloudflare
            accepts each token once, and the server answers an empty or spent
            one with "Please complete the security check.". Three things used
            to send one:
              - a quick retry after a failed sign-in, sent before the new
                widget had a token (the email is already filled in by then);
              - a second click on Sign in while a failed sign-in was still
                trying the regional servers, which re-posts the same token;
              - Back to a page the browser restored with its old token.
        --}}
        <script @cspNonce>
            (function () {
                'use strict';

                var mounted = [];

                function tokenOf(entry) {
                    try {
                        return window.turnstile.getResponse(entry.id) || '';
                    } catch (error) {
                        return '';
                    }
                }

                function setWaiting(entry, waiting) {
                    entry.waiting = waiting;

                    if (entry.note) {
                        entry.note.hidden = !waiting;
                    }
                }

                function setSending(entry, sending) {
                    entry.sending = sending;

                    entry.form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (button) {
                        if (sending) {
                            button.setAttribute('aria-disabled', 'true');
                            button.style.opacity = '0.7';
                            button.style.cursor = 'progress';
                        } else {
                            button.removeAttribute('aria-disabled');
                            button.style.opacity = '';
                            button.style.cursor = '';
                        }
                    });
                }

                function send(entry) {
                    if (typeof entry.form.requestSubmit === 'function') {
                        entry.form.requestSubmit();
                        return;
                    }

                    setSending(entry, true);
                    entry.form.submit();
                }

                function mount(root) {
                    if (root.hasAttribute('data-turnstile-mounted')) {
                        return;
                    }

                    root.setAttribute('data-turnstile-mounted', '');

                    var slot = root.querySelector('[data-turnstile-slot]');
                    var entry = {
                        id: null,
                        form: root.closest('form'),
                        note: root.querySelector('[data-turnstile-wait]'),
                        waiting: false,
                        sending: false,
                    };

                    entry.id = window.turnstile.render(slot, {
                        sitekey: slot.getAttribute('data-sitekey'),
                        theme: slot.getAttribute('data-theme') || 'auto',
                        size: slot.getAttribute('data-size') || 'normal',
                        callback: function () {
                            // The visitor already pressed Sign in; finish it for them.
                            if (entry.waiting && entry.form) {
                                setWaiting(entry, false);
                                send(entry);
                            }
                        },
                    });

                    mounted.push(entry);

                    if (!entry.form) {
                        return;
                    }

                    entry.form.addEventListener('submit', function (event) {
                        if (entry.sending) {
                            event.preventDefault();
                            return;
                        }

                        if (tokenOf(entry) === '') {
                            event.preventDefault();
                            setWaiting(entry, true);
                            return;
                        }

                        setSending(entry, true);
                    });
                }

                function mountAll() {
                    document.querySelectorAll('[data-turnstile]').forEach(mount);
                }

                // api.js is async, so it can finish before the widget markup is parsed.
                window.gymSoftwareTurnstileReady = function () {
                    if (document.readyState === 'loading') {
                        document.addEventListener('DOMContentLoaded', mountAll, { once: true });
                        return;
                    }

                    mountAll();
                };

                window.addEventListener('pageshow', function (event) {
                    if (!event.persisted) {
                        return;
                    }

                    mounted.forEach(function (entry) {
                        setWaiting(entry, false);

                        if (entry.form) {
                            setSending(entry, false);
                        }

                        try {
                            window.turnstile.reset(entry.id);
                        } catch (error) {
                            // Nothing rendered yet.
                        }
                    });
                });
            })();
        </script>
        <script @cspNonce src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&amp;onload=gymSoftwareTurnstileReady" async defer></script>
    @endonce

    <div data-turnstile>
        <div
            data-turnstile-slot
            data-sitekey="{{ config('services.cloudflare_turnstile.sitekey') }}"
            data-theme="{{ $theme }}"
            data-size="{{ $size }}"
        ></div>
        <p data-turnstile-wait role="status" hidden style="margin-top:6px; font-size:12px;">
            Waiting for the security check above. You'll be signed in as soon as it passes.
        </p>
    </div>
@endif
