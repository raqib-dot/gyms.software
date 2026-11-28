# Cluster Platform Integrations Design Summary

**Date:** 2026-04-18

## Goal
Move platform API credentials out of child-node `.env` files and into admin-managed configuration so the admin node is the source of truth for platform `Stripe` billing and `Twilio`, while child nodes fetch and locally cache those values.

## Approved Decisions
- `Stripe platform billing` stays on the existing admin billing screen.
- `Twilio` is managed by software admin under a new admin `Settings -> Integrations` page.
- Child nodes do not ask operators for `Stripe` or `Twilio` API credentials.
- Child nodes fetch both configs from the admin node over the internal cluster API.
- Child nodes keep a local cached copy in their own database so short admin-node outages do not immediately break billing or SMS.
- Admin node remains the canonical source of truth.
- Existing admin-node env values remain a temporary fallback during rollout, but child-node env values become deprecated.

## Architecture
### Source of truth
- Admin node:
  - `Stripe billing` stored in the `settings` table and edited through the existing admin billing UI.
  - `Twilio` stored in the `settings` table and edited through a new admin integrations UI.
- Child node:
  - runtime uses the latest successful admin-fetched config
  - fallback uses the locally cached `settings` copy

### Runtime resolution
- `StripeBillingConfigService`
  - admin node: read `settings` first, fall back to env/config if settings do not exist yet
  - child node: fetch `/api/internal/config/stripe`, cache locally in `settings`, apply to runtime config, fall back to cached `settings` if admin is unreachable
- `TwilioConfigService` (new)
  - admin node: read `settings` first, fall back to env/config if settings do not exist yet
  - child node: fetch `/api/internal/config/twilio`, cache locally in `settings`, apply to runtime config, fall back to cached `settings` if admin is unreachable

### Storage keys
Use `Setting` rows so secrets can be encrypted and cached uniformly.

Recommended keys:
- `services.stripe.billing_enabled`
- `services.stripe.key`
- `services.stripe.secret`
- `services.stripe.webhook_secret`
- `services.twilio.account_sid`
- `services.twilio.auth_token`
- `services.twilio.webhook_base_url`

Secret keys must use the `encrypted` setting type:
- `services.stripe.secret`
- `services.stripe.webhook_secret`
- `services.twilio.auth_token`

## Admin UX
### Stripe
Keep the existing admin billing page and route structure:
- `/admin/billing`
- existing update/test actions remain in place

Behavior change:
- saving billing settings writes to the `settings` table instead of editing `.env`
- reading billing settings uses `settings` first, env fallback second

### Twilio
Add a new software-admin page under admin settings:
- `GET /admin/settings/integrations`
- `PUT /admin/settings/integrations/twilio`
- `POST /admin/settings/integrations/twilio/test`

Fields:
- `Account SID`
- `Auth Token`
- `Webhook Base URL`

UX rules:
- blank secret field means keep existing token
- explicit clear option removes the stored token
- `Test Twilio` checks API connectivity and reports a human-readable result

## Cluster API
Keep existing Stripe config route and add a Twilio equivalent.

Admin-served routes:
- `GET /api/internal/config/stripe`
- `GET /api/internal/config/twilio`

Payload shape:
- Stripe:
  - `billing_enabled`
  - `key`
  - `secret`
  - `webhook_secret`
- Twilio:
  - `account_sid`
  - `auth_token`
  - `webhook_base_url`

## Application Wiring
### Stripe
- `AdminBillingController` becomes database-backed for save/read operations.
- `StripeBillingConfigService` stops persisting fetched config into child `.env` files.
- all current billing consumers continue to call `StripeBillingConfigService`

### Twilio
- add `TwilioConfigService`
- `TwilioService` resolves credentials through `TwilioConfigService` before creating the SDK client
- SMS addon, webhook validation, number search, purchase, and send flows continue to use `TwilioService`

## Error Handling
- Admin node unreachable on child node:
  - use cached local DB copy if present
  - otherwise fail with a clear platform-integration-not-configured error
- Invalid Twilio credentials:
  - `Test Twilio` returns actionable error text
  - runtime Twilio failures continue to be surfaced where they occur
- Empty admin Twilio config:
  - SMS purchase/send/search/webhook validation should fail clearly instead of silently falling back to missing env state

## Rollout Plan
1. Add DB-backed resolution for Stripe and Twilio.
2. Keep admin-node env fallback temporarily so live systems do not break before the new settings are saved.
3. Stop child nodes from writing secrets into `.env`.
4. Add admin Twilio integrations UI.
5. Verify child fetch + cache behavior.
6. Deprecate child `TWILIO_*` env usage in docs.

## Out of Scope
- Per-node Twilio accounts
- Per-node Stripe platform billing credentials
- Automatic secret rotation workflows
- Migrating Stripe Connect partner settings in this change
