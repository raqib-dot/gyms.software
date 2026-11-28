# SMS Alpha Sender ID Design

**Goal:** Add end-to-end Twilio alphanumeric sender ID support so gyms can send branded one-way SMS to supported countries, track country registration readiness, and safely fall back to phone numbers where alpha sender delivery is unsupported or not yet approved.

## Current State

- The app already provisions a Twilio Messaging Service per gym when an SMS number is purchased.
- Outbound SMS still sends with a raw `from` number, so Twilio Messaging Service sender selection is bypassed.
- There is no country support catalog or registration workflow for alpha sender IDs.
- Inbound SMS and STOP handling depend on a real Twilio phone number and must keep doing so because alpha sender IDs are one-way only.

## Verified Twilio Constraints

- Twilio selects alphanumeric sender IDs through a Messaging Service, not through a normal phone-number `from` send.
- A Messaging Service can have one default alpha sender and country-specific destination alpha senders.
- Some countries support dynamic alpha sender delivery immediately, while others require preregistration.
- The United States and Canada do not support alphanumeric sender IDs.
- Missing preregistration can surface as Twilio error `30018`.

Sources:

- https://www.twilio.com/docs/messaging/services/alphanumeric-sender-ids-in-messaging-services
- https://www.twilio.com/docs/messaging/api/message-resource
- https://www.twilio.com/docs/messaging/api/alphasender-resource
- https://www.twilio.com/docs/messaging/api/destination-alphasender-resource
- https://www.twilio.com/docs/api/errors/30018

## Recommended Architecture

### 1. Sender Routing

- Keep each gym's purchased phone number and Messaging Service.
- Change outbound sends to use `messagingServiceSid` whenever the addon has one.
- Let Twilio choose the sender for the destination country.
- Use app-side country and registration state to decide what sender we expect to be used and what the UI should report.
- Fall back to the raw `from` number only if the addon has no Messaging Service SID yet.

### 2. Platform Country Catalog

Create a platform-level catalog for alpha sender support with one row per destination country. This must be separate from destination pricing so pricing imports cannot overwrite regulatory metadata.

Suggested fields:

- `iso_code`
- `country_name`
- `support_status` enum: `supported`, `unsupported`, `paused`
- `registration_requirement` enum: `none`, `required`, `optional`, `conditional`
- `requirement_summary`
- `requires_registration`
- `sort_order`

This table will be seeded from the country list provided for this project.

### 3. Gym-Level Alpha Sender Setup

Add alpha sender configuration to the existing gym SMS addon record.

Suggested addon fields:

- `alpha_sender_id`
- `alpha_sender_status` enum: `not_configured`, `ready`, `pending_review`, `partially_ready`, `blocked`
- `twilio_alpha_sender_sid`
- `alpha_sender_last_synced_at`
- `alpha_sender_last_error`

Assumption: each gym chooses one sender ID string and uses that same sender branding across supported countries.

### 4. Per-Country Registration Records

Add a tenant-level table for gym alpha sender registrations.

Suggested fields:

- `gym_sms_addon_id`
- `country_iso`
- `sender_id`
- `status` enum: `not_needed`, `requested`, `pending`, `approved`, `rejected`, `paused`, `unsupported`
- `twilio_destination_alpha_sender_sid`
- `admin_notes`
- `submitted_at`
- `reviewed_at`
- `approved_at`

This record is the source of truth for whether the app should treat a preregistration country as send-ready for a given gym.

### 5. UI Flow

#### Gym owner UI

Extend the SMS addon page with:

- alpha sender ID input
- sender ID validation help
- a country table showing:
  - supported dynamically
  - registration required
  - unsupported
  - the gym's current registration status for that country
- a way to request registration for eligible countries

#### Admin UI

Extend the SMS Packages admin area with:

- a new alpha sender countries page for the platform support matrix
- a new alpha sender registrations page listing gym requests
- admin actions to approve, reject, pause, or note registrations
- a sync action that attaches the alpha sender to the gym's Messaging Service when appropriate

### 6. Twilio Sync Strategy

- When a gym saves a valid alpha sender ID, create or replace the Messaging Service's default `AlphaSender`.
- When a country registration is approved, create or replace a `DestinationAlphaSender` for that country on the gym's Messaging Service.
- If a gym changes the alpha sender ID, clear existing Twilio alpha sender attachments for that service and rebuild them from current approved state.

### 7. Send Behavior Rules

- Dynamic supported country:
  - send through Messaging Service
  - expected sender display is the gym alpha sender ID
- Supported but preregistration required:
  - if approved, send through Messaging Service and expect alpha sender
  - if not approved, still send through Messaging Service so Twilio can fall back, but mark UI status as not alpha-ready
- Unsupported country:
  - send through Messaging Service and expect Twilio phone-number fallback

### 8. Message Logging and Webhooks

- Keep storing `SmsMessage` rows as today.
- Add optional columns for:
  - `sender_mode` (`phone_number`, `alpha_sender`)
  - `twilio_error_code`
  - `twilio_error_message`
- Extend the status webhook handler to persist Twilio error details when present.
- If error `30018` arrives for a preregistration country, surface that in the registration record as attention-needed context without automatically mutating approved registrations.

### 9. Validation Rules

Validate alpha sender IDs to Twilio's documented format:

- maximum 11 characters
- must include letters
- allowed characters only

Also prevent configuration if:

- the addon has no Messaging Service SID yet
- the addon has no active SMS setup

## Testing Strategy

- feature tests for outbound member SMS using Messaging Service routing
- feature tests for OTP sends using Messaging Service routing
- feature tests for owner alpha sender configuration and registration requests
- feature tests for admin registration review actions
- feature tests for fallback behavior in unsupported countries
- feature tests for preregistration countries before and after approval
- webhook tests for status updates with error codes

## Assumptions

- Each gym uses one alpha sender ID string across countries.
- Registrations are reviewed and tracked in-app, even if some Twilio preregistration steps still require Console-side or support-side completion.
- The provided country list is the initial source of truth for the app seed data.
