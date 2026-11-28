# High- and Medium-Priority Hardening Plan Set

This index decomposes the approved hardening design into independently reviewable implementation plans. Execute them in order because the first plan updates dependencies and test tooling, while the last plan installs the final CI gate.

1. [Dependency and test baseline](2026-07-15-hardening-01-baseline.md)
2. [Browser API session authentication](2026-07-15-hardening-02-browser-api-auth.md)
3. [Internal HMAC replay protection](2026-07-15-hardening-03-hmac-replay.md)
4. [Tide webhook integrity](2026-07-15-hardening-04-tide-webhook.md)
5. [Turnstile outbound-network policy](2026-07-15-hardening-05-turnstile-network.md)
6. [DNS verification correctness](2026-07-15-hardening-06-dns.md)
7. [CSP nonce migration and final CI](2026-07-15-hardening-07-csp-ci.md)

Each plan ends in a focused commit and targeted verification. Plan 7 finishes with the complete clean-checkout CI-equivalent verification required by the design.
