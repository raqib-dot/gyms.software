# High- and Medium-Priority Hardening Design

**Date:** 2026-07-15  
**Status:** Approved for implementation planning  
**Scope:** The high- and medium-priority findings from the July 2026 project assessment

## Objective

Remove the identified high- and medium-priority security and delivery risks without changing the product's authentication model or weakening existing authorization rules. The hardening pass must leave the application with explicit authentication boundaries, replay-resistant internal requests, trustworthy Tide payment reconciliation, constrained outbound network access, verified DNS lookups, a nonce-based production CSP, supported dependencies, and enforceable CI gates.

## Approaches Considered

### 1. Minimal point patches

Patch each reported line in place: add a nonce cache check, move the affected routes, add an amount comparison, validate relay URLs more strictly, remove `withoutVerifying()`, and alter the CSP string.

This is quick but leaves security decisions spread across controllers and middleware. It also makes future Sanctum support and additional outbound integrations harder because the same boundaries would need to be rediscovered.

### 2. Bounded hardening components — selected

Keep the existing Laravel architecture while introducing small, purpose-specific boundaries: a browser API route surface, replay protection in the internal authentication middleware, a Tide payload adapter and reconciliation record, an outbound-target policy, explicit DNS record expectations, and a per-response CSP nonce provider. Add regression tests and CI around each boundary.

This addresses the findings without a platform rewrite and creates reusable seams for future mobile APIs and outbound integrations.

### 3. Full authentication and integration redesign

Install Sanctum immediately, version every API, replace all webhook handlers with a generic event platform, and centralize every outbound request behind a new networking subsystem.

This could be valuable later, but it introduces migration and compatibility risk beyond the assessed findings. Sanctum is therefore prepared for structurally but not installed in this pass.

## Security Surface Architecture

The application will have explicit, non-overlapping authentication surfaces.

### First-party browser UI

Authenticated JSON endpoints used by Gym Owners, Trainers, Staff, and Software Admin users will be defined in a dedicated browser API route file and mounted beneath `/api` from the Laravel `web` route stack. These routes receive:

- encrypted session cookies;
- `StartSession` and the existing session guard;
- CSRF validation for state-changing requests;
- tenant resolution and tenant scoping;
- the existing role middleware, policies, and model authorization; and
- a browser-specific rate limiter.

Controllers must remain guard-neutral. They obtain the authenticated principal through `$request->user()`, authorize through policies or existing authorization services, and do not read from the session directly. Validation, application services, policies, and API resources therefore remain reusable.

### Future Sanctum API

Sanctum will not be installed or enabled in this hardening pass. A future versioned surface such as `/api/v1` may use `auth:sanctum` and call the same application services, policies, validation objects, and resources as the browser controllers. Mobile-specific representation or capability differences belong in thin versioned controllers, not in the domain services.

No browser endpoint will accept a bearer token until that future surface is explicitly introduced and tested.

### Dedicated machine surfaces

The following mechanisms remain separate from browser sessions and future Sanctum tokens:

- kiosks use their existing kiosk tokens and secrets;
- fingerprint services use their existing dedicated service authentication;
- server-node communication uses cluster HMAC authentication;
- webhooks use provider signature verification; and
- public endpoints remain unauthenticated only where intentionally documented.

Tests must prove that credentials from one surface cannot authenticate against another.

## Internal HMAC Replay Protection

`ValidateInternalApiRequest` will continue to verify the node identity, timestamp, request body, and HMAC signature. It will additionally enforce nonce uniqueness.

### Request contract

- A nonce is required on every internal request.
- The nonce must be 16–128 characters and contain only ASCII letters, digits, dots, underscores, colons, or hyphens. Existing UUID nonces remain valid.
- The signed timestamp must remain within a configurable five-minute clock-skew window.
- The nonce remains part of the canonical signed message.

### Verification flow

1. Resolve the claimed node and secret.
2. Validate timestamp and nonce shape.
3. Compute and compare the request signature using constant-time comparison.
4. Only after the signature is valid, atomically reserve a replay key derived from the node identifier and nonce.
5. Continue to the route only if the reservation succeeds.

The replay key is retained for ten minutes, covering both sides of the accepted clock-skew window. Signature validation happens before reservation so an unauthenticated caller cannot poison the nonce cache.

A dedicated configurable replay cache store will be used. Production must use an atomic shared store such as Redis when more than one application process or instance can receive requests. If the store is unavailable or cannot reserve the key, authentication fails closed. Authentication failures use the same generic response and do not disclose whether the node, timestamp, signature, or nonce caused rejection.

## Dependency Remediation

Composer and npm packages will be upgraded to non-vulnerable compatible releases. Lockfiles remain committed and CI installs from them.

- Prefer patch and minor upgrades inside current declared major versions.
- Broaden a constraint or replace a dependency only when no supported release exists inside the current constraint.
- Review framework, Symfony, HTTP client, build-tool, and transitive changes through the full regression suite.
- Do not add audit ignores merely to make CI green.

Completion requires `composer audit --locked` to report no known advisories and the full npm dependency tree to pass `npm audit --audit-level=moderate`. If an advisory has no supported remediation, the work is not considered complete until the package is replaced or the user explicitly revises this requirement.

## Tide Webhook Integrity

The Tide webhook will become a thin transport controller backed by a payload adapter and a transaction-safe processor.

### Configuration

The Tide configuration will explicitly expose the API base URL, account identifier, webhook secret, API key, and environment. Webhook processing fails closed when the webhook secret or expected account identifier is absent. Secrets must not appear in logs or reconciliation records.

The repository currently assumes custom events such as `payment.received`, but Tide's public portal does not provide an authoritative contract for those event names. The adapter will therefore codify the repository's current expected payload with focused tests. Replacing the adapter later must not require changing payment reconciliation logic.

### Accepted payment contract

A `payment.received` event must provide:

- a stable event identifier;
- a Tide transaction identifier;
- the local payment reference;
- a decimal amount in the contract's declared major-unit format;
- a three-letter currency code;
- the receiving Tide account identifier; and
- an incoming/credit direction or equivalent received-payment state.

The adapter rejects ambiguous or missing monetary fields instead of guessing whether an integer is expressed in major or minor units. Amounts are normalized to integer minor units before comparison, and currencies are normalized to uppercase ISO-style codes.

### Matching and state transition

The processor will use the actual `Payment` schema:

- `payment_provider = tide`;
- `payment_reference` for the gym-facing transfer reference;
- `provider_payment_id` for the Tide transaction identifier; and
- `processed_at` for successful processing.

The current legacy references to nonexistent `provider`, `provider_reference`, and `paid_at` fields will be removed.

Within a database transaction, the processor locks the candidate payment row. A payment can transition from `pending` or `processing` to the model's canonical successful status only when reference, amount, currency, receiving account, direction, and expected current state all match. Related membership or transaction state and the `PaymentSucceeded` event are updated exactly once.

### Idempotency and reconciliation

A durable payment webhook receipt records provider, provider event ID, payload hash, event type, processing status, reason code, non-secret reconciliation details, attempt count, and timestamps. Provider plus event ID is unique.

- A successfully processed duplicate returns an acknowledged response without dispatching events again.
- An unmatched or semantically mismatched event is recorded as `needs_review`, leaves the payment unchanged, emits a structured warning, and receives an acknowledged response because retrying identical data cannot make it valid.
- A malformed payload or invalid signature receives a non-retryable 4xx response.
- A transient database or service failure records or updates the failed attempt where possible and returns 5xx so the provider can retry.

Failed events are not permanently marked as processed in a cache before the database transaction succeeds.

## Outbound Turnstile Request Policy

All server-side turnstile HTTP requests will pass through a dedicated target policy before a connection is attempted. This applies both to direct terminal requests and relay-gateway requests.

### Direct terminals

- Targets must be IP literals in administrator-configured CIDRs.
- Ports must be in an administrator-configured port list.
- Loopback, link-local, multicast, unspecified, and cloud metadata destinations are always denied.
- No redirects are followed.
- The terminal endpoint remains selected by trusted application code rather than supplied as an arbitrary absolute URL.

The allowed CIDR list is empty by default and must be configured for each deployment. Existing terminal records do not automatically become an allowlist.

### Relay gateways

- The URL scheme is limited to HTTP or HTTPS.
- User information, fragments, and protocol-relative URLs are rejected.
- The normalized origin must match an exact administrator-configured origin or an explicitly configured IP/CIDR and port combination.
- Hostnames are resolved and every returned address must satisfy the configured policy.
- Redirects are disabled, preventing a valid origin from redirecting to a forbidden address.

Loopback relay gateways remain supported only when an exact loopback origin, such as `http://127.0.0.1:8787`, is configured on a client node where that local process is expected. Gym users may choose or save only targets allowed by the deployment policy; they cannot create new network trust through the settings form.

Validation is performed both when settings are saved and immediately before each request. Runtime validation is authoritative because configuration and DNS can change after a setting is stored.

## DNS Inspection Correctness

DNS-over-HTTPS requests will always verify TLS certificates. The fallback using `withoutVerifying()` will be removed, and certificate or transport failures will produce an unavailable/not-ready result with structured diagnostics.

Each expected DNS record set will declare whether it is exclusive or additive:

- MX, CNAME, A, and AAAA sets are exclusive by default. Missing expected values or additional unexpected values make the set not ready.
- TXT sets are additive by default. Every expected value is required, while unrelated TXT records are reported but do not block readiness.

Comparison normalizes case, trailing dots, IP representation, MX priority, and ordering without weakening value equality. `DnsMxInspector` will use the current generic lookup abstraction, and stale tests that override removed methods will be updated to exercise the current boundary.

## Content Security Policy

`SetSecurityHeaders` will generate a cryptographically random nonce for each response before downstream middleware and views execute. The same nonce will be:

- bound for the lifetime of the request;
- shared with Blade through a small helper or view binding;
- passed to Laravel Vite through its CSP nonce support; and
- emitted in the response's `script-src` directive.

Every executable inline Blade script will carry the response nonce. JSON data blocks will also receive a nonce for consistent browser behavior. External scripts remain allowed only from exact configured origins; versions are pinned, and subresource integrity remains present where the provider supports stable assets.

Production `script-src` will contain neither `unsafe-inline` nor `unsafe-eval`. Development may add only the exact configured Vite development origin; production policy cannot inherit development exceptions.

`connect-src` will contain `self` plus exact configured origins needed by enabled browser integrations, such as an explicitly configured fingerprint WebSocket or realtime provider. Broad `https:`, `ws:`, and `wss:` sources will be removed. The policy builder will normalize and validate configured origins before including them.

The existing `style-src 'unsafe-inline'` behavior is outside this hardening pass because removing it requires a separate inventory of inline style attributes. No new inline-style exception will be added.

## Testing Strategy

Every security correction begins with a failing regression test and then receives the smallest implementation that satisfies the approved behavior.

### Authentication tests

- Browser API requests authenticate with a valid session and reject missing sessions.
- State-changing browser API requests reject missing or invalid CSRF tokens.
- Tenant and role authorization continue to apply.
- Bearer tokens do not authenticate browser routes before Sanctum is introduced.
- Kiosk, fingerprint, internal, and webhook credentials cannot cross-authenticate.

### Replay tests

- A correctly signed unique nonce succeeds.
- Missing, malformed, and repeated nonces fail.
- An invalid signature cannot reserve a nonce.
- Expired and future timestamps fail.
- Replay-store failure fails closed.

### Tide tests

- Signature, account, direction, reference, currency, and exact minor-unit amount are independently enforced.
- The correct payment succeeds once and updates related records once.
- Duplicate delivery is idempotent.
- Mismatched and unmatched events create reviewable receipts without mutating payments.
- Transient failures remain retryable.

### Outbound and DNS tests

- Allowed direct and relay targets succeed through mocked HTTP requests.
- Metadata, loopback where unapproved, link-local, invalid schemes, credentials, forbidden ports, redirects, and DNS rebinding-style results are rejected.
- DoH never disables TLS verification.
- Exclusive records reject unexpected answers, while additive TXT records permit unrelated values.

### CSP tests

- Each response gets one nonce shared by the header, Vite tags, and inline scripts.
- Production headers contain neither script `unsafe-inline` nor `unsafe-eval`.
- Broad connection schemes are absent.
- A repository scan or rendered-view test fails when an executable inline script lacks a nonce.

### Existing failures

Existing failures will be classified using intended behavior rather than silenced:

- Fix genuine regressions, including approval-table overflow and fingerprint no-image recovery.
- Update stale constructor and DNS test doubles to current interfaces.
- Preserve the current kiosk idle model of 60 active seconds plus a 30-second warning and update the obsolete ten-second source assertion.
- Correct package-access fixtures where tests omit required entitlements; do not weaken production package authorization.
- Convert deprecated PHPUnit metadata and correct configuration warnings instead of disabling warning failures.

Tests may not be skipped, disabled, or loosened solely to obtain a passing build.

## Continuous Integration

Add a GitHub Actions workflow with independent, cacheable jobs:

1. Composer validation, locked install, and security audit.
2. PHP view and Blade translation checks.
3. PHP unit tests.
4. PHP feature tests against a MySQL 8 service.
5. Locked npm install, full security audit at moderate severity, JavaScript tests, and the Vite production build.

The PHP matrix will use the project's supported PHP floor first. Test suites run in separate processes with an explicit adequate memory limit so cumulative memory exhaustion cannot mask test results. CI will use a dedicated test database and will not depend on developer machine state.

`package.json` will expose stable scripts for JavaScript tests and CI verification. Composer scripts will preserve the existing view/i18n checks while providing suite-level commands suitable for local and CI use.

## Error Handling and Observability

- Authentication errors disclose no secret validation detail.
- Security-relevant rejections use structured logs with request/event identifiers but never secrets, full authorization headers, or unredacted sensitive payloads.
- Tide mismatches use stable reason codes suitable for reconciliation queries and alerts.
- Outbound-policy rejections identify the policy rule and terminal identifier without logging gateway tokens.
- DNS transport errors distinguish certificate, timeout, and invalid-answer categories without retrying insecurely.
- CSP violations may be connected to a report endpoint in a later change; this pass enforces and tests the header without adding a new reporting service.

## Delivery Order

The implementation plan should split the work into reviewable stages while preserving one final verification gate:

1. Establish failing regression tests and CI scripts.
2. Upgrade vulnerable dependencies and stabilize the baseline suite.
3. Move first-party browser APIs to the session/CSRF surface.
4. Add internal nonce replay protection.
5. Repair and harden Tide webhook processing.
6. Add outbound turnstile target enforcement.
7. Correct DNS TLS and record-readiness behavior.
8. Introduce CSP nonces and migrate Blade scripts.
9. Run the complete local CI-equivalent verification.

## Definition of Done

The hardening pass is complete only when all of the following are true:

- all approved authentication surfaces behave as specified;
- internal HMAC requests reject replayed nonces;
- Tide cannot complete a payment unless every reconciliation field matches;
- turnstile HTTP requests cannot escape configured network targets;
- DNS inspection never disables TLS and reports readiness correctly;
- production script CSP contains no `unsafe-inline` or `unsafe-eval` and browser integrations still function;
- `composer audit --locked` reports no advisories;
- `npm audit --audit-level=moderate` passes for the full locked tree;
- all PHP, JavaScript, view, and i18n tests pass without skipped security coverage;
- the Vite production build succeeds; and
- the GitHub Actions workflow passes from a clean checkout.

## Non-goals

- Installing or exposing Laravel Sanctum now.
- Converting kiosk, fingerprint, node, or webhook authentication to sessions or Sanctum.
- Refactoring unrelated large controllers or models.
- Removing `style-src 'unsafe-inline'`.
- Replacing the current Tide integration with a different banking provider.
- Adding a CSP reporting/telemetry product.
