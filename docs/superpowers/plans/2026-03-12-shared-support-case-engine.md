# Shared Support Case Engine Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Refactor the current support ticket system into a shared case engine that preserves platform support and adds a new member-to-gym support inbox with portal-only member access and email notifications.

**Architecture:** Keep `SupportTicket` and `SupportTicketMessage` as the shared case primitives, add explicit scope-aware behavior for `platform_support` and `member_support`, and reuse the existing notification and attachment model. Platform support continues to use cluster sync, while member support remains tenant-local and is exposed through new member-portal and gym-side inbox surfaces.

**Tech Stack:** Laravel 12, Blade, PHPUnit, existing session auth, existing support ticket models/controllers/views, member portal routes, gym dashboard routes, notifications, and cluster sync services

---

## Scope Check

This plan covers one coherent subsystem: converting the existing owner-to-admin support ticket flow into a shared case engine and adding member-to-gym support on top of it. It does not include live chat, email reply parsing, SMS channels, or the unrelated `reach conversations` placeholder.

## File Structure

### Create

- `app/Http/Controllers/MemberPortal/MemberSupportCaseController.php`
  Member-facing case list, create, show, reply, close, and reopen actions.

- `app/Http/Controllers/Gym/MemberSupportCaseController.php`
  Gym owner and authorized staff inbox for member-support cases.

- `app/Http/Requests/MemberPortal/StoreMemberSupportCaseRequest.php`
  Validation for member case creation.

- `app/Http/Requests/MemberPortal/ReplyMemberSupportCaseRequest.php`
  Validation for member case replies.

- `app/Http/Requests/Gym/ReplyMemberSupportCaseRequest.php`
  Validation for gym-side replies and status changes.

- `app/Notifications/MemberSupportCaseCreatedNotification.php`
  Notifies gym owner and authorized staff when a member opens a case.

- `app/Notifications/MemberSupportCaseRepliedNotification.php`
  Notifies the opposite side when a member or gym responder replies.

- `app/Notifications/MemberSupportCaseStatusChangedNotification.php`
  Notifies the opposite side when the case is closed or reopened.

- `resources/views/member-portal/support/index.blade.php`
- `resources/views/member-portal/support/create.blade.php`
- `resources/views/member-portal/support/show.blade.php`
  Member-facing support case pages.

- `resources/views/gym/support/member-cases/index.blade.php`
- `resources/views/gym/support/member-cases/show.blade.php`
  Gym-side member-support inbox and thread view.

- `resources/views/emails/member-support-case-created.blade.php`
- `resources/views/emails/member-support-case-replied.blade.php`
- `resources/views/emails/member-support-case-status-changed.blade.php`
  Email templates for member-support notifications.

- `tests/Feature/MemberPortal/MemberSupportCaseFeatureTest.php`
  Covers member case list/create/show/reply/close/reopen behavior.

- `tests/Feature/Gym/MemberSupportInboxFeatureTest.php`
  Covers gym owner and staff inbox behavior, permissions, replies, and status updates.

- `tests/Feature/SupportTicketScopeMigrationTest.php`
  Covers scope backfill, status mapping, and sync gating.

### Modify

- `database/migrations/*support_ticket*.php` or create a new migration
  Add support-case scope fields and neutral responder fields.

- `app/Models/SupportTicket.php`
  Add scope-aware constants, relationships, and query scopes.

- `app/Models/SupportTicketMessage.php`
  Neutralize responder-side semantics.

- `app/Policies/SupportTicketPolicy.php`
  Add scope-aware member and gym responder rules while preserving platform support.

- `app/Services/SupportTicketClusterSyncService.php`
  Skip sync for `member_support` and preserve sync for `platform_support`.

- `app/Http/Controllers/SupportTicketController.php`
  Refactor the current owner-facing platform support flow to the neutral shared engine.

- `app/Http/Controllers/Admin/AdminSupportTicketController.php`
  Refactor admin-side platform support to the neutral shared engine.

- `routes/web.php`
  Add `/member/support/*` and `/gym/support/members/*` routes.

- `resources/views/support-tickets/index.blade.php`
- `resources/views/support-tickets/create.blade.php`
- `resources/views/support-tickets/show.blade.php`
- `resources/views/admin/support-tickets/index.blade.php`
- `resources/views/admin/support-tickets/show.blade.php`
  Update platform support UI to neutral case language where needed.

- `resources/views/member-portal/partials/nav.blade.php`
  Add member support navigation entry.

- `resources/views/layouts/partials/sidebar.blade.php`
- `resources/views/layouts/partials/header.blade.php`
  Add gym-side member support inbox entry and unread counts.

- `tests/Feature/SupportTicketFeatureTest.php`
  Preserve and adapt current platform support coverage to the refactored case engine.

### Notes

- Prefer backward-safe schema additions and backfills over destructive renames in the first pass.
- Keep `created_by` during the migration window if it reduces risk, but use `requester_user_id` in new code.
- Do not wire member support into admin-node queues.
- Do not reuse the `reach conversations` placeholder in this phase.

## Chunk 1: Neutralize The Existing Support Engine

### Task 1: Add failing migration and scope semantics tests

**Files:**
- Create: `tests/Feature/SupportTicketScopeMigrationTest.php`
- Modify: `tests/Feature/SupportTicketFeatureTest.php`
- Test: `tests/Feature/SupportTicketScopeMigrationTest.php`
- Test: `tests/Feature/SupportTicketFeatureTest.php`

- [ ] **Step 1: Write the failing scope and status-mapping tests**

Add coverage that proves:

```php
public function test_existing_platform_support_ticket_backfills_scope_and_requester_fields(): void
{
    $ticket = SupportTicket::factory()->create([
        'created_by' => $owner->id,
        'status' => 'owner_replied',
    ]);

    $ticket = $ticket->fresh();

    $this->assertSame('platform_support', $ticket->scope);
    $this->assertSame($owner->id, $ticket->requester_user_id);
    $this->assertSame('waiting_on_staff', $ticket->status);
}
```

Also add tests that prove:
- platform support still syncs through the cluster service
- member-support tickets do not sync
- existing platform inbox pages keep rendering after the semantic refactor

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SupportTicketScopeMigrationTest.php tests\\Feature\\SupportTicketFeatureTest.php`

Expected: FAIL because the scope fields, neutral statuses, and sync gating do not exist yet.

- [ ] **Step 3: Implement schema additions and neutral model semantics**

Implementation checklist:
- add a new migration that introduces:
  - `scope`
  - `requester_user_id`
  - `assigned_user_id`
  - a neutral responder-side column on `support_ticket_messages`
- backfill existing platform tickets to:
  - `scope = platform_support`
  - `requester_user_id = created_by`
  - `owner_replied -> waiting_on_staff`
  - `answered -> waiting_on_requester`
- update `SupportTicket` constants, default values, casts, scopes, and relationships
- update `SupportTicketMessage` to use neutral responder semantics
- make `SupportTicketClusterSyncService` no-op for `member_support`

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SupportTicketScopeMigrationTest.php tests\\Feature\\SupportTicketFeatureTest.php`

Expected: PASS with the shared scope-aware engine in place and platform support preserved.

- [ ] **Step 5: Commit**

```bash
git add database/migrations app/Models/SupportTicket.php app/Models/SupportTicketMessage.php app/Services/SupportTicketClusterSyncService.php tests/Feature/SupportTicketScopeMigrationTest.php tests/Feature/SupportTicketFeatureTest.php
git commit -m "feat: neutralize support ticket engine"
```

### Task 2: Refactor platform support controllers and policies onto the neutral model

**Files:**
- Modify: `app/Http/Controllers/SupportTicketController.php`
- Modify: `app/Http/Controllers/Admin/AdminSupportTicketController.php`
- Modify: `app/Policies/SupportTicketPolicy.php`
- Modify: `resources/views/support-tickets/index.blade.php`
- Modify: `resources/views/support-tickets/create.blade.php`
- Modify: `resources/views/support-tickets/show.blade.php`
- Modify: `resources/views/admin/support-tickets/index.blade.php`
- Modify: `resources/views/admin/support-tickets/show.blade.php`
- Test: `tests/Feature/SupportTicketFeatureTest.php`

- [ ] **Step 1: Write the failing policy and controller behavior tests**

Add or update coverage that proves:
- platform requester can still create and reply to `platform_support` tickets
- software admin can still reply and close `platform_support` tickets
- platform support unread notifications and inbox filters still work after the status rename

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SupportTicketFeatureTest.php`

Expected: FAIL because controllers, filters, and policy logic still rely on owner/admin-specific status names and access rules.

- [ ] **Step 3: Implement the neutral platform-support refactor**

Implementation checklist:
- make the owner-facing controller explicitly operate on `scope = platform_support`
- make the admin-facing controller explicitly operate on `scope = platform_support`
- update policy methods to be scope-aware
- preserve existing routes while neutralizing copy from owner/admin wording to requester/staff wording where appropriate
- keep the current attachment behavior intact

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SupportTicketFeatureTest.php`

Expected: PASS with the current platform support flow stable on the new semantics.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/SupportTicketController.php app/Http/Controllers/Admin/AdminSupportTicketController.php app/Policies/SupportTicketPolicy.php resources/views/support-tickets/index.blade.php resources/views/support-tickets/create.blade.php resources/views/support-tickets/show.blade.php resources/views/admin/support-tickets/index.blade.php resources/views/admin/support-tickets/show.blade.php tests/Feature/SupportTicketFeatureTest.php
git commit -m "feat: refactor platform support onto shared case semantics"
```

## Chunk 2: Member Portal Support Cases

### Task 3: Add the member-facing support case surface

**Files:**
- Create: `app/Http/Controllers/MemberPortal/MemberSupportCaseController.php`
- Create: `app/Http/Requests/MemberPortal/StoreMemberSupportCaseRequest.php`
- Create: `app/Http/Requests/MemberPortal/ReplyMemberSupportCaseRequest.php`
- Create: `resources/views/member-portal/support/index.blade.php`
- Create: `resources/views/member-portal/support/create.blade.php`
- Create: `resources/views/member-portal/support/show.blade.php`
- Modify: `routes/web.php`
- Modify: `resources/views/member-portal/partials/nav.blade.php`
- Create: `tests/Feature/MemberPortal/MemberSupportCaseFeatureTest.php`
- Test: `tests/Feature/MemberPortal/MemberSupportCaseFeatureTest.php`

- [ ] **Step 1: Write the failing member-support portal tests**

Add coverage that proves:

```php
public function test_member_can_create_and_view_their_own_support_case(): void
{
    $response = $this->actingAs($member)->post($this->tenantUrl('/member/support'), [
        'subject' => 'Need help with billing',
        'category' => 'billing',
        'message' => 'My renewal looks wrong.',
    ]);

    $ticket = SupportTicket::query()->where('scope', 'member_support')->firstOrFail();

    $response->assertRedirect($this->tenantUrl('/member/support/' . $ticket->id));
    $this->assertSame($member->id, $ticket->requester_user_id);
}
```

Also add:
- member can only see their own cases
- member can reply to their own open case
- member can close and reopen their own case
- guest access redirects to `/member/login`

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortal\\MemberSupportCaseFeatureTest.php`

Expected: FAIL because the member support routes, controller, and views do not exist.

- [ ] **Step 3: Implement the member portal support flow**

Implementation checklist:
- add protected `/member/support`, `/member/support/create`, `/member/support/{ticket}` routes inside the existing member route group
- create cases with `scope = member_support`
- use `requester_user_id` as source of truth
- support replies, close, and reopen actions
- keep attachments and `notify_via_email` behavior aligned with the current support system
- add a member support nav item in the member portal shell

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortal\\MemberSupportCaseFeatureTest.php`

Expected: PASS for member create, list, show, reply, close, reopen, and visibility rules.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/MemberPortal/MemberSupportCaseController.php app/Http/Requests/MemberPortal/StoreMemberSupportCaseRequest.php app/Http/Requests/MemberPortal/ReplyMemberSupportCaseRequest.php resources/views/member-portal/support/index.blade.php resources/views/member-portal/support/create.blade.php resources/views/member-portal/support/show.blade.php resources/views/member-portal/partials/nav.blade.php routes/web.php tests/Feature/MemberPortal/MemberSupportCaseFeatureTest.php
git commit -m "feat: add member portal support cases"
```

## Chunk 3: Gym-Side Member Inbox

### Task 4: Add the gym owner and staff member-support inbox

**Files:**
- Create: `app/Http/Controllers/Gym/MemberSupportCaseController.php`
- Create: `app/Http/Requests/Gym/ReplyMemberSupportCaseRequest.php`
- Create: `resources/views/gym/support/member-cases/index.blade.php`
- Create: `resources/views/gym/support/member-cases/show.blade.php`
- Modify: `routes/web.php`
- Modify: `app/Policies/SupportTicketPolicy.php`
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
- Modify: `resources/views/layouts/partials/header.blade.php`
- Create: `tests/Feature/Gym/MemberSupportInboxFeatureTest.php`
- Test: `tests/Feature/Gym/MemberSupportInboxFeatureTest.php`

- [ ] **Step 1: Write the failing gym inbox tests**

Add coverage that proves:

```php
public function test_gym_owner_can_view_and_reply_to_member_support_cases(): void
{
    $response = $this->actingAs($owner)->get('/gym/support/members');

    $response->assertOk()->assertSee('Member support');
}
```

Also add:
- authorized staff with `manage_member_support` can access the inbox
- unauthorized staff cannot access the inbox
- gym responders only see `member_support` cases for their own gym
- gym responders can reply, close, reopen, and optionally assign cases

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Gym\\MemberSupportInboxFeatureTest.php`

Expected: FAIL because the gym-side inbox routes, permissions, and views do not exist.

- [ ] **Step 3: Implement the gym-side member-support inbox**

Implementation checklist:
- add `/gym/support/members` and `/gym/support/members/{ticket}` routes
- add a new policy path for member-support responders
- gate access to gym owner and staff with the dedicated permission
- show queue filters for status, priority, category, unread, and assignee if implemented
- show member context on the thread page:
  - membership status
  - next billing date if present
  - recent visits snapshot
  - latest booking snapshot when available
- add gym navigation entry and unread count surfaces

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Gym\\MemberSupportInboxFeatureTest.php tests\\Feature\\MemberPortal\\MemberSupportCaseFeatureTest.php`

Expected: PASS for gym inbox permissions and responder workflow, with no regression to member-side case access.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Gym/MemberSupportCaseController.php app/Http/Requests/Gym/ReplyMemberSupportCaseRequest.php resources/views/gym/support/member-cases/index.blade.php resources/views/gym/support/member-cases/show.blade.php routes/web.php app/Policies/SupportTicketPolicy.php resources/views/layouts/partials/sidebar.blade.php resources/views/layouts/partials/header.blade.php tests/Feature/Gym/MemberSupportInboxFeatureTest.php
git commit -m "feat: add gym member support inbox"
```

## Chunk 4: Notifications, Unread State, And Regression Coverage

### Task 5: Add member-support notifications and finish regression coverage

**Files:**
- Create: `app/Notifications/MemberSupportCaseCreatedNotification.php`
- Create: `app/Notifications/MemberSupportCaseRepliedNotification.php`
- Create: `app/Notifications/MemberSupportCaseStatusChangedNotification.php`
- Create: `resources/views/emails/member-support-case-created.blade.php`
- Create: `resources/views/emails/member-support-case-replied.blade.php`
- Create: `resources/views/emails/member-support-case-status-changed.blade.php`
- Modify: `app/Http/Controllers/MemberPortal/MemberSupportCaseController.php`
- Modify: `app/Http/Controllers/Gym/MemberSupportCaseController.php`
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
- Modify: `resources/views/layouts/partials/header.blade.php`
- Modify: `tests/Feature/SupportTicketFeatureTest.php`
- Modify: `tests/Feature/MemberPortal/MemberSupportCaseFeatureTest.php`
- Modify: `tests/Feature/Gym/MemberSupportInboxFeatureTest.php`
- Test: `tests/Feature/SupportTicketFeatureTest.php`
- Test: `tests/Feature/MemberPortal/MemberSupportCaseFeatureTest.php`
- Test: `tests/Feature/Gym/MemberSupportInboxFeatureTest.php`

- [ ] **Step 1: Write the failing notification and unread-count tests**

Add coverage that proves:
- member case creation notifies gym responders
- gym reply notifies the member
- close and reopen actions notify the opposite side
- unread counts appear on the relevant member and gym navigation surfaces
- platform support notifications still behave as before

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SupportTicketFeatureTest.php tests\\Feature\\MemberPortal\\MemberSupportCaseFeatureTest.php tests\\Feature\\Gym\\MemberSupportInboxFeatureTest.php`

Expected: FAIL because member-support notification classes and unread handling do not exist yet.

- [ ] **Step 3: Implement notification dispatch and unread indicators**

Implementation checklist:
- add notification classes and email views for member-support events
- send notifications only to the correct audience for the case scope
- preserve current platform support notifications
- surface unread counts in member and gym navigation/header areas
- keep all email CTAs pointing back to the correct authenticated surface

- [ ] **Step 4: Run the focused shared-support suite**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SupportTicketScopeMigrationTest.php tests\\Feature\\SupportTicketFeatureTest.php tests\\Feature\\MemberPortal\\MemberSupportCaseFeatureTest.php tests\\Feature\\Gym\\MemberSupportInboxFeatureTest.php`

Expected: PASS across platform and member-support case flows.

- [ ] **Step 5: Run the relevant route and member regressions**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantAuthSurfaceRoutingTest.php tests\\Feature\\MemberPortalAccessTest.php tests\\Feature\\MemberPortalDashboardTest.php tests\\Feature\\MemberPortalHistoryPagesTest.php`

Expected: PASS with member portal routing and dashboard behavior preserved.

- [ ] **Step 6: Commit**

```bash
git add app/Notifications/MemberSupportCaseCreatedNotification.php app/Notifications/MemberSupportCaseRepliedNotification.php app/Notifications/MemberSupportCaseStatusChangedNotification.php resources/views/emails/member-support-case-created.blade.php resources/views/emails/member-support-case-replied.blade.php resources/views/emails/member-support-case-status-changed.blade.php app/Http/Controllers/MemberPortal/MemberSupportCaseController.php app/Http/Controllers/Gym/MemberSupportCaseController.php resources/views/layouts/partials/sidebar.blade.php resources/views/layouts/partials/header.blade.php tests/Feature/SupportTicketFeatureTest.php tests/Feature/MemberPortal/MemberSupportCaseFeatureTest.php tests/Feature/Gym/MemberSupportInboxFeatureTest.php
git commit -m "feat: add shared support case notifications"
```

## Final Verification

- [ ] **Step 1: Run the focused shared-support suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\SupportTicketScopeMigrationTest.php tests\Feature\SupportTicketFeatureTest.php tests\Feature\MemberPortal\MemberSupportCaseFeatureTest.php tests\Feature\Gym\MemberSupportInboxFeatureTest.php
```

Expected: PASS

- [ ] **Step 2: Run the member portal and auth regressions**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\TenantAuthSurfaceRoutingTest.php tests\Feature\MemberPortalAccessTest.php tests\Feature\MemberPortalDashboardTest.php tests\Feature\MemberPortalHistoryPagesTest.php
```

Expected: PASS

- [ ] **Step 3: Verify route registration**

Run:

```bash
php artisan route:list --path=member/support
php artisan route:list --path=gym/support/members
php artisan route:list --path=support/tickets
```

Expected:
- member support routes exist
- gym-side member support routes exist
- platform support routes still exist

- [ ] **Step 4: Commit any final cleanup**

```bash
git add .
git commit -m "test: finalize shared support case coverage"
```

Plan complete and saved to `docs/superpowers/plans/2026-03-12-shared-support-case-engine.md`. Ready to execute?
