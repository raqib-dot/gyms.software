# Shared Support Case Engine Design

**Date:** 2026-03-12

**Sub-project:** Refactor the existing support ticket system into a shared case engine that powers both platform support and member-to-gym support.

**Goal:** Reuse the current `SupportTicket` / `SupportTicketMessage` foundation to support two inbox scopes: `platform_support` between gym owners and software admins, and `member_support` between members and gym owners or authorized staff, with portal-only access for members and email notifications mirroring the current support flow.

## Scope

This spec covers:

- refactoring the existing support ticket model into a neutral case engine
- preserving the current platform support queue for gym owner to software admin support
- adding a new member-support queue for member to gym communication
- member portal case list, create, detail, reply, close, and reopen flows
- gym-side member-support inbox for gym owners and authorized staff
- permission and policy changes for dual-scope support
- email notifications for case creation, replies, closure, and reopen events
- unread indicators and counts for both member and gym surfaces
- migration and backfill from owner/admin-specific semantics to neutral support-case semantics
- limiting cluster sync to platform support only

## Out Of Scope

This spec does not include:

- live chat or real-time messaging
- inbound email reply parsing
- SMS, WhatsApp, or push-message channels
- public anonymous support forms
- software admin access to gym member-support inboxes by default
- SLA automation, escalation rules, or routing workflows beyond basic assignment readiness
- repurposing the placeholder `reach conversations` feature in this phase

## Approved Product Rules

The following rules are approved:

- Member-to-gym communication should be case-based, not a persistent general chat thread.
- Members open and reply to cases only from the authenticated `/member/*` portal.
- Email notifications should be included in the same spirit as the existing admin support system.
- Gym owners and authorized staff should respond to member cases from a gym-side inbox.
- The current gym-owner to software-admin support flow should continue to exist.
- The right long-term approach is a shared case engine, not a second duplicate messaging subsystem.
- Member-support cases remain tenant-local and should not be synced to the admin node.

## Current Codebase Baseline

The repo already has a meaningful support foundation:

- `app/Models/SupportTicket.php`
  - stores the ticket header, status, priority, category, impact level, creator, and timestamps
- `app/Models/SupportTicketMessage.php`
  - stores threaded messages and attachments
- `app/Http/Controllers/SupportTicketController.php`
  - powers gym-owner-facing support creation, listing, show, and reply
- `app/Http/Controllers/Admin/AdminSupportTicketController.php`
  - powers the software-admin queue and replies
- `app/Policies/SupportTicketPolicy.php`
  - currently hard-codes gym owner and software admin semantics
- `app/Services/SupportTicketClusterSyncService.php`
  - syncs owner-originated platform tickets up to the admin node and admin updates back down
- `resources/views/support-tickets/*`
  - owner-facing inbox UI
- `resources/views/admin/support-tickets/*`
  - software-admin-facing queue UI
- `tests/Feature/SupportTicketFeatureTest.php`
  - broad regression coverage for the current support flow

The key issue is not lack of infrastructure. It is that the current system is semantically locked to:

- requester = gym owner
- responder = software admin
- statuses = owner/admin wording
- sync behavior = always platform-oriented

That makes it unsuitable for member support without a neutral refactor.

## Architecture

### Shared Case Engine

The recommended architecture is to keep `SupportTicket` and `SupportTicketMessage` as the core case engine and add explicit scope-aware behavior on top.

Two scopes should exist:

- `platform_support`
  - requester: gym owner
  - responders: software admins
  - sync: yes, through the existing cluster sync service
- `member_support`
  - requester: member
  - responders: gym owner and authorized staff
  - sync: no, because both sides already live on the same tenant host

This preserves the working support infrastructure while avoiding a second parallel ticketing implementation.

### Neutral Support Semantics

The current language in the support subsystem is too actor-specific. The engine should move to neutral semantics:

- requester
- staff responder
- waiting on requester
- waiting on staff

That makes the system intelligible for both platform and member support.

Recommended ticket statuses:

- `open`
- `waiting_on_staff`
- `waiting_on_requester`
- `closed`

Recommended message-side semantics:

- replace `is_admin_reply` with a neutral responder-side concept
- either:
  - `is_staff_reply`, or
  - a more explicit `author_role` / `message_side`

The exact column choice should optimize for minimum migration risk while removing platform-only wording from new code paths.

## Data Model

### Support Ticket

`support_tickets` should remain the case header table, but gain a few new fields:

- `scope`
  - `platform_support`
  - `member_support`
- `requester_user_id`
  - canonical requester
- `assigned_user_id`
  - reserved for gym-side responder assignment and future workflow improvements

Existing fields to keep:

- `gym_id`
- `subject`
- `priority`
- `category`
- `notify_via_email`
- `last_reply_at`
- `closed_at`
- `closed_by`

`created_by` can remain temporarily for backward compatibility and historical continuity, but `requester_user_id` should become the source of truth in new code.

### Support Ticket Message

`support_ticket_messages` already has the right shape for threaded replies and attachments. The only required evolution is neutral responder semantics.

Recommended responsibilities remain:

- ticket reference
- author user id
- body
- reply-side marker
- attachments

Attachments should continue to use the same storage structure and payload shape that already exists.

## Surface Design

### Member Portal

Members should get a dedicated support area under `/member/support`.

Recommended pages:

- `/member/support`
  - case list for the authenticated member only
  - status, subject, last reply time, unread indicator
- `/member/support/create`
  - subject, category, message, optional attachments, email notifications toggle
- `/member/support/{ticket}`
  - threaded case detail
  - reply form
  - close or reopen actions

The member surface should be portal-only. Email notifications should link back into the authenticated member portal and should not expose magic anonymous access.

### Gym Owner And Staff Surface

Gym responders should get a dedicated inbox under `/gym/support/members`.

Recommended pages:

- `/gym/support/members`
  - filterable queue for `member_support` cases within the responder's gym
  - filters for status, priority, category, assignee, and unread
- `/gym/support/members/{ticket}`
  - case thread
  - member summary card
  - responder reply form
  - status updates
  - assignment controls if available in this phase

The detail page should provide enough member context to make support efficient without turning into a full CRM:

- member name and email
- membership status
- next billing date if present
- most recent visit snapshot
- latest booked class summary when available

### Platform Support Surface

The current owner to software-admin support flow should remain, but its implementation should run through the same shared engine.

That means the existing:

- `support-tickets.*`
- `admin.support-tickets.*`

routes and views should continue to work, but their internal semantics should be upgraded to the neutral model.

## Authorization

Authorization should be explicit by scope.

### Platform Support

- requester can create and reply:
  - gym owner
- responder can view and reply:
  - software admin

### Member Support

- requester can create and reply:
  - member
- responder can view and reply:
  - gym owner
  - authorized staff with a dedicated permission such as `manage_member_support`

Important rule:

- software admins should not automatically gain access to member-support queues

This is a gym-local inbox, not a platform support queue.

## Notification Model

The system should reuse the existing notification pattern:

- in-app unread notifications
- email notifications when enabled
- links back into the correct authenticated surface

Recommended notification events for member support:

- member case created
  - notify gym owner and authorized staff
- gym reply
  - notify the member
- member reply
  - notify assigned responder or owner/staff responders
- case closed
  - notify the opposite side
- case reopened
  - notify the opposite side

Email behavior should mirror the existing support model:

- no inbound parsing in this phase
- no action by email reply
- all email CTAs drive the user back into the app

## Sync Behavior

Only `platform_support` should use `SupportTicketClusterSyncService`.

`member_support` must remain local to the tenant environment because:

- requester and responders already exist in the same tenant
- the admin node should not become the data broker for member support
- it avoids unnecessary replication and privacy scope creep

This means the sync service should become scope-aware and simply no-op for member-support cases.

## Migration Strategy

The migration needs to preserve current support history.

Recommended backfill:

- every existing ticket gets:
  - `scope = platform_support`
  - `requester_user_id = created_by`
- status mapping:
  - `open` -> `open`
  - `owner_replied` -> `waiting_on_staff`
  - `answered` -> `waiting_on_requester`
  - `closed` -> `closed`

Message-side backfill should convert existing admin replies into the new neutral responder marker.

The migration should be backward-safe:

- schema addition first
- application logic updated to read new fields
- old fields kept long enough to avoid breaking existing flows
- cleanup or column removal deferred until after the new engine is fully stable

## Error Handling And Empty States

The new surfaces should behave intentionally:

- members with no cases should see a polished empty state with a clear CTA to create a case
- gym responders with no member cases should see an empty queue state, not a blank table
- unauthorized staff should receive a normal permission failure, not a partial view
- closed cases should remain readable but disallow reply until reopened
- missing ticket scope or malformed state should fail closed rather than leak tickets across surfaces

## Testing Strategy

The test boundary for this phase should prove both backward compatibility and new behavior.

Critical coverage:

- existing platform support flow still works after refactor
- existing support ticket tests remain green or are updated without reducing coverage
- members can only see their own `member_support` cases
- members can create, reply to, close, and reopen their own cases
- gym owner and authorized staff can view and reply to `member_support` cases for their gym
- unauthorized staff cannot access the member-support inbox
- platform sync still runs for `platform_support`
- platform sync does not run for `member_support`
- email notifications and unread counts are correct on both scopes

## Rollout Order

Recommended rollout:

1. neutralize the case engine and migrate platform support onto scope-aware semantics
2. add member-support scope and member portal pages
3. add gym-side member-support inbox
4. add notifications, unread counters, and responder permissions
5. harden regression coverage across both support scopes

This keeps the platform support queue stable while the shared engine is generalized, then layers the member-support experience on top of it.
