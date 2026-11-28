# Stripe Partner Connect For Gym Owner Member Payments Design

**Date:** 2026-04-04  
**Status:** Approved for planning  
**Authors:** Platform team

## Summary

Implement Stripe gym-owner payments using the same partner-connect architecture already used for GoCardless:

- platform-owned partner configuration on admin,
- gym-owner OAuth connect from gym settings,
- strict node ownership checks (no fallback behavior),
- recurring and one-off member payments running on each gym's connected Stripe account,
- explicit sync behavior between admin and client nodes.

This replaces legacy gym-entered Stripe credential/account fields as the runtime source of truth.

## Goals

1. Gym owners can connect Stripe from `/settings/integrations` without entering partner credentials.
2. Stripe supports both one-off and recurring member payments.
3. Stripe configuration and connection state follow strict node integrity rules.
4. Admin has a Stripe partner overview page equivalent to GoCardless admin experience.
5. Node/admin sync is explicit and queue-safe when admin is unavailable.
6. Runtime and tests remove ambiguous Stripe fallback behavior for gym payment routing.

## Non-Goals

1. Reworking platform subscription billing for gym software plans (existing Stripe billing path remains separate).
2. Supporting mixed fallback from legacy gym Stripe settings during runtime payment execution.
3. Broad refactors unrelated to Stripe partner-connect and node integrity.

## Current-State Findings

1. Stripe gym payment runtime still depends on:
   - `integrations.stripe.secret`,
   - `integrations.stripe.account_id`,
   - optional platform Stripe secret.
2. Gym owner integrations UI still exposes Stripe secret/account ID fields.
3. GoCardless already has:
   - partner OAuth service,
   - gym connection table (`gym_payment_connections`),
   - strict hosting-node checks,
   - admin partner diagnostics and node sync patterns.
4. Stripe recurring member checkout is currently blocked for website checkout paths.

## Target Architecture

## 1. Canonical Platform Stripe Partner Configuration

Platform Stripe Connect settings are admin-owned canonical values, persisted in `settings` rows and synchronized to client nodes:

- `services.stripe_connect.enabled`
- `services.stripe_connect.partner_client_id`
- `services.stripe_connect.partner_client_secret` (encrypted)
- `services.stripe_connect.partner_scope`
- `services.stripe_connect.authorize_base_sandbox`
- `services.stripe_connect.authorize_base_live`
- `services.stripe_connect.token_url_sandbox`
- `services.stripe_connect.token_url_live`
- `services.stripe_connect.webhook_secret_sandbox` (encrypted)
- `services.stripe_connect.webhook_secret_live` (encrypted)

Client nodes must resolve these values from local settings synced from admin. If required values are missing, actions fail with clear setup errors.

## 2. Gym Stripe Connection Source Of Truth

`gym_payment_connections` remains the single source of truth for gym-level Stripe connect state (`provider='stripe'`):

- `provider_account_id`: Stripe connected account ID (`acct_...`)
- `access_token` / `refresh_token`: encrypted OAuth tokens where available
- `token_expires_at`
- `status`: connected/disconnected
- `environment`: sandbox/live
- `metadata`: onboarding and capability snapshot
  - `charges_enabled`
  - `payouts_enabled`
  - `details_submitted`
  - `requirements.currently_due`
  - `requirements.disabled_reason`
  - `onboarding_url`
  - `last_capability_sync_at`

Constraint: one Stripe account maps to one gym in this platform context.

## 3. Strict Node Ownership Model

All connect/test/disconnect and runtime payment resolution paths enforce hosting-node ownership:

1. Gym must be assigned to a hosting node (`server_node_id` required on client-hosted gyms).
2. Current node must be present in `server_nodes` registry.
3. Current node must match gym assignment.
4. Admin node must not operate gym-owner connect actions for client-assigned gyms.

On violation: hard error with explicit message.  
No fallback to master/admin/other node.

## 4. OAuth And Callback Flow

Gym owner journey:

1. Open `/settings/integrations`.
2. Choose Stripe environment (sandbox/live).
3. Click `Connect Stripe`.
4. Redirect to Stripe Connect OAuth authorize URL.
5. Callback validates state and gym context.
6. Save/update Stripe `gym_payment_connections` row.
7. Fetch account capabilities and onboarding status.
8. Redirect back to the gym integrations page with success/error message.

Callback redirect host must be the gym host context (same pattern as GoCardless), not node login/admin login routes.

## 5. Member Payment Runtime

One-off:

- Stripe Checkout `mode=payment` on gym connected account.

Recurring:

- Stripe Checkout `mode=subscription` on gym connected account for recurring plans.
- Persist provider mapping for lifecycle and reconciliation.

Availability logic:

- Stripe marked healthy only when connection row exists, is connected, and account readiness meets required capabilities for selected flow.
- If not ready, show actionable reason in surface availability and integrations UI.

## 6. Webhook And Reconciliation

Stripe webhooks for gym payments must resolve gym by connected account identity (event account context -> connection row) before applying state changes.

Rules:

1. Missing mapping: hard failure and diagnostics log.
2. Ambiguous mapping: hard failure and diagnostics log.
3. Valid mapping: update only that gym’s local ledger/intent/profile/subscription state.
4. Sync summary state to admin using existing node->admin sync/queue patterns.

## UI/UX Design

## Admin (`/admin/billing/stripe`)

Add Stripe partner overview equivalent to GoCardless:

1. Partner config form (client id/secret, endpoints, webhook secrets by environment).
2. Registration values panel (redirect URLs per node, webhook URLs).
3. Health checks + test actions (sandbox/live).
4. Gym connection summary across nodes.
5. Admin disconnect action relayed to host node.
6. Clear sync error visibility when nodes are unreachable.

## Gym Owner (`/settings/integrations`)

Replace Stripe secret/account fields with partner-connect controls:

1. Environment selector.
2. Connect/reconnect/disconnect buttons.
3. Test integration button.
4. Status badges:
   - Connected
   - Setup required
   - Verification in review
   - Not connected
5. If setup incomplete, show `Complete setup in Stripe` action link.

Copy is customer-focused and concise; no partner internals shown unnecessarily.

## Error Handling Model

All key failures are explicit, actionable, and non-fallback:

1. Platform setup missing on node:
   - "Platform Stripe partner configuration is incomplete on this node. Contact support/admin."
2. Gym node mismatch:
   - "Stripe connect is blocked: this gym is assigned to a different hosting node."
3. Missing gym assignment:
   - "Stripe connect is blocked: this gym is not assigned to a hosting node."
4. Incomplete Stripe onboarding:
   - "Stripe connected, but onboarding is incomplete. Complete setup in Stripe before taking payments."
5. Runtime mapping failures:
   - account not linked or linked ambiguously -> hard failure + diagnostics.

## Data Migration And Rollout

Phased rollout:

1. Introduce Stripe partner config storage and sync endpoints.
2. Introduce Stripe gym connection controller/service/UI.
3. Switch availability/runtime reads to Stripe connection rows.
4. Enable recurring Stripe checkout flow.
5. Wire webhook mapping and reconciliation by connected account.
6. Remove legacy Stripe gym credential fields from UI and runtime paths.

Legacy Stripe setting values are not used as runtime fallback after cutover.

## Testing Strategy

Required coverage:

1. Gym-owner Stripe connect lifecycle (start/callback/disconnect/test).
2. Callback host redirect and status messaging.
3. Node mismatch and missing assignment hard-error tests.
4. Incomplete onboarding blocked states.
5. One-off and recurring Stripe checkout flows on connected account.
6. Webhook account->gym mapping and failure diagnostics.
7. Admin partner page config save/test/sync and remote node summaries.
8. Internal API admin-only and client-only boundaries.

## Documentation Updates Required

Update:

- `README.md`
- `node_notes.md`
- `DEPLOYMENT.md`
- `.env.master.example.2`
- `.env.slave.example.2`
- operational runbooks for node sync and Stripe partner setup

## Risks And Mitigations

1. OAuth misconfiguration (redirect mismatch):
   - show generated redirect URLs in admin page; add test button and validation messaging.
2. Node drift:
   - enforce strict registry checks and queue-backed config sync retries.
3. Misleading connected state for incomplete Stripe accounts:
   - capability-based readiness checks and setup-required status.
4. Cross-gym leakage:
   - enforce unique mapping by provider account ID and strict account->gym resolution in webhooks/runtime.

## Acceptance Criteria

1. Gym owners connect Stripe via OAuth from integrations page without entering partner credentials.
2. Stripe recurring + one-off payments both execute for members on connected gym account.
3. Node mismatch cases fail hard with explicit messages.
4. Admin Stripe partner page shows config health and connected gyms across nodes.
5. No runtime fallback path reads legacy Stripe gym fields after cutover.
