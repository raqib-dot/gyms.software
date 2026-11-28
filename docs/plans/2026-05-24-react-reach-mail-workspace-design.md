# React Reach Mail Workspace Design

**Date:** 2026-05-24

## Decision

Replace the current Reach Conversations UI and the current admin Send Email Blade page with one React Mail Workspace. The workspace will use the supplied light and dark mockups as the visual target, while keeping Laravel as the source of truth for mail delivery, replies, recipient search, templates, attachments, and Mailcow/Mailcast settings.

## Goals

- Match the supplied inbox, sent mail, junk mail, compose, and customer-folder mockups at a high standard in light and dark modes.
- Replace the current `resources/js/reach-conversations` workspace with a richer React mail workspace.
- Replace `resources/views/admin/reach/send-email/index.blade.php` with the same React workspace in compose mode.
- Preserve existing routes and actions:
  - `admin.reach.conversations.*`
  - `reach.conversations.*`
  - `admin.reach.send-email.index`
  - `admin.reach.send-email.search`
  - `admin.reach.send-email.send`
  - template, attachment, reply, Mailcow, and Mailcast settings wiring.
- Avoid inventing backend write behavior for mockup-only controls such as junk classification, folder rules, delivery metrics, or resend/duplicate until real backend endpoints exist.

## Non-Goals

- No new mail provider integration.
- No destructive junk/safe/block actions unless existing backend routes already support them.
- No change to Mailcow/Mailcast configuration semantics.
- No replacement of the broader admin layout/sidebar outside the workspace content.
- No real-time websocket sync in this pass.

## Architecture

Create a shared React workspace, tentatively `resources/js/reach-mail/`, mounted from thin Blade shells. The app receives a normalized JSON payload from Laravel and renders mode-specific views:

- `inbox`: conversations list, selected thread, right-side conversation/customer context.
- `sent`: outbound email list, sent-email detail, delivery-performance side panel.
- `junk`: suspicious/spam list, selected message preview, folder drawer.
- `compose`: direct email composer, recipient chips/search, templates/snippets/settings side panel.

Laravel controllers stay responsible for authorization, querying, payload serialization, and form endpoints. React owns layout, local UI state, and progressive interactions. Forms that send mail or replies continue to submit to existing routes, so delivery settings and mail configuration remain wired through the current services.

## Data Flow

### Conversations

`AdminReachConversationController` and `Reach\ConversationController` continue to query `ReachConversation` and `ReachConversationMessage`. Their payload builder expands to include workspace mode, folder counts, customer folder metadata, sidebar counts, and detail-panel summaries where available.

Selecting a conversation continues to load the existing show route and parse the fresh workspace payload from returned HTML, preserving current server-driven behavior.

### Compose

`AdminReachSendEmailController@index` will return the shared React shell with a compose payload:

- send action: `admin.reach.send-email.send`
- search endpoint: `admin.reach.send-email.search`
- templates from `ReachEmailTemplate`
- CSRF token
- optional initial template/body/subject values from old input

Recipient search remains AJAX to the existing search endpoint. The final send remains a normal POST to the existing send route.

### Templates And Settings

Template loading uses the template payload already returned to the compose page. Mail sender identity, reply aliases, and platform mail configuration remain resolved by Laravel services and settings. React displays the values but does not become the source of truth.

## UI Design

The workspace uses a dense operational layout, not a marketing page:

- Global workspace frame aligned with the existing admin shell.
- Mail left rail with Compose, Inbox, Starred, Sent, Drafts, Junk, Archive, customer folders, templates, and storage summary.
- Main list/detail split for inbox, sent, and junk.
- Compose view with toolbar, recipient chips, subject, editor surface, attachments, template controls, and delivery settings.
- Right panels for conversation details, customer folders, recent contacts, tokens, snippets, activity summary, and delivery metrics depending on mode.
- Dark mode mirrors the supplied mockups using dark surfaces, blue accents, muted borders, and semantic status colors.

## Behavior

- Primary navigation switches local workspace mode when possible and uses existing URLs where routes already exist.
- Reply forms submit through existing conversation reply routes.
- Compose sends through existing direct-send route.
- Recipient search debounces and calls the existing search endpoint.
- Template selection fills subject/body locally without changing backend template APIs.
- Junk/safe/block/delete buttons render as disabled or non-destructive placeholders unless a real route exists.
- Folder drawer is UI-first in this pass, backed by derived folder metadata until real folder-rule endpoints exist.

## Accessibility

- Icon buttons must have accessible names.
- Conversation and mail rows support keyboard activation.
- Search, recipients, subject, body, attachments, and send controls have clear labels.
- Status chips use text plus color, not color alone.
- Focus rings remain visible in light and dark modes.

## Testing

- Add source tests that require the new React workspace mount and major mode components.
- Add payload tests for compose routes, conversation routes, template data, reply routes, and current settings values.
- Add controller/view tests that assert the old Blade compose body is replaced by a React mount shell while preserving form/action routes in payload.
- Keep existing conversation reply/download tests intact.
- Verify with `npm run build`.
- Browser-check admin conversations and admin send-email routes in light and dark mode once implemented.

## Risks

- Mockups include controls without existing backend endpoints. These must not silently perform fake writes.
- Current local test DB may be incomplete for DB-backed feature tests, so focused source/payload tests may be more reliable unless the schema is repaired.
- A full visual match requires careful CSS isolation so the new mail workspace does not regress the broader admin shell.
