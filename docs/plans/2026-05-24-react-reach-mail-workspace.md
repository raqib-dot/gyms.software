# React Reach Mail Workspace Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Replace the current Reach Conversations and admin Send Email Blade UI with a polished React mail workspace matching the provided light and dark mockups while preserving all existing Laravel routes, mail settings, reply, attachment, template, and recipient-search wiring.

**Architecture:** Laravel remains the source of truth for querying conversations, templates, users, reply actions, attachment downloads, CSRF, and direct-send form submission. Blade renders a thin mount shell and JSON payload; React renders the inbox, sent, junk, compose, right panels, folder drawer, and form interactions on top of the existing routes. Mockup-only controls are UI-safe no-ops unless a current route already exists.

**Tech Stack:** Laravel Blade/controllers, PHP payload normalizers, React 19, Vite dynamic imports, lucide-react icons, Tailwind utility classes plus scoped CSS in `resources/css/app.css`, PHPUnit source/payload tests, `npm run build`, browser screenshot verification.

---

### Task 1: Add Mail Workspace Mount Contract Tests

**Files:**
- Modify: `tests/Unit/ReachConversationsMountSourceTest.php`
- Modify: `tests/Unit/ReachConversationWorkspaceBladeShellTest.php`
- Create: `tests/Unit/ReachMailWorkspaceSourceTest.php`

**Step 1: Write the failing tests**

Assert these behaviors before implementation:

```php
public function test_app_mounts_reach_mail_workspace(): void
{
    $content = file_get_contents(base_path('resources/js/app.js')) ?: '';

    $this->assertStringContainsString('reach-mail-root', $content);
    $this->assertStringContainsString('initReachMailWorkspace', $content);
    $this->assertStringContainsString('./reach-mail/index.tsx', str_replace("'", '"', $content));
}

public function test_shared_blade_shell_exposes_mail_payload(): void
{
    $content = file_get_contents(base_path('resources/views/reach/conversations/_workspace.blade.php')) ?: '';

    $this->assertStringContainsString('reach-mail-root', $content);
    $this->assertStringContainsString('reach-mail-payload', $content);
}

public function test_workspace_source_contains_required_modes_and_panels(): void
{
    $workspace = file_get_contents(base_path('resources/js/reach-mail/ReachMailWorkspace.tsx')) ?: '';

    foreach (['inbox', 'sent', 'junk', 'compose'] as $mode) {
        $this->assertStringContainsString($mode, $workspace);
    }

    $this->assertStringContainsString('CustomerFoldersPanel', $workspace);
    $this->assertStringContainsString('ComposeMailPanel', $workspace);
    $this->assertStringContainsString('ConversationDetailPanel', $workspace);
}
```

**Step 2: Run tests to verify red**

Run: `php artisan test tests/Unit/ReachConversationsMountSourceTest.php tests/Unit/ReachConversationWorkspaceBladeShellTest.php tests/Unit/ReachMailWorkspaceSourceTest.php`

Expected: failures mentioning `reach-mail-root`, `reach-mail-payload`, or missing `resources/js/reach-mail/ReachMailWorkspace.tsx`.

**Step 3: Implement minimal mount wiring**

Create `resources/js/reach-mail/index.tsx`, `resources/js/reach-mail/ReachMailWorkspace.tsx`, and update `resources/js/app.js` with:

```js
const initReachMailWorkspace = async () => {
    const mountNode = document.getElementById('reach-mail-root');
    if (!mountNode) {
        return;
    }

    const { mountReachMailWorkspace } = await import('./reach-mail/index.tsx');
    mountReachMailWorkspace(mountNode);
};
```

Update the shared Blade shell to expose `reach-mail-root` and `reach-mail-payload` while preserving the existing `$workspacePayload` variable.

**Step 4: Run tests to verify green**

Run the same PHPUnit command and expect all three tests to pass.

**Step 5: Commit**

```bash
git add resources/js/app.js resources/js/reach-mail tests/Unit/ReachConversationsMountSourceTest.php tests/Unit/ReachConversationWorkspaceBladeShellTest.php tests/Unit/ReachMailWorkspaceSourceTest.php resources/views/reach/conversations/_workspace.blade.php
git commit -m "feat: add reach mail workspace mount"
```

### Task 2: Create a Unified Mail Payload

**Files:**
- Create: `app/Support/ReachMailWorkspacePayload.php`
- Modify: `app/Support/ReachConversationWorkspacePayload.php`
- Modify: `app/Http/Controllers/Admin/AdminReachConversationController.php`
- Modify: `app/Http/Controllers/Reach/ConversationController.php`
- Modify: `app/Http/Controllers/Admin/AdminReachSendEmailController.php`
- Create: `tests/Unit/ReachMailWorkspacePayloadTest.php`

**Step 1: Write the failing test**

Test the new payload contract without a database dependency:

```php
public function test_mail_payload_preserves_existing_routes_and_compose_settings(): void
{
    $payload = ReachMailWorkspacePayload::make([
        'mode' => 'compose',
        'conversationPayload' => ['routes' => ['index' => '/admin/reach/conversations']],
        'compose' => [
            'routes' => ['send' => '/admin/reach/send-email', 'search' => '/admin/reach/send-email/users/search'],
            'templates' => [['id' => 'welcome', 'name' => 'Welcome', 'subject' => 'Hello', 'body' => 'Hi']],
            'old' => ['subject' => 'Draft subject', 'body' => 'Draft body', 'recipientIds' => [7]],
        ],
    ]);

    $this->assertSame('compose', $payload['mode']);
    $this->assertSame('/admin/reach/conversations', $payload['routes']['conversations']);
    $this->assertSame('/admin/reach/send-email', $payload['compose']['routes']['send']);
    $this->assertSame('/admin/reach/send-email/users/search', $payload['compose']['routes']['search']);
    $this->assertSame('Welcome', $payload['compose']['templates'][0]['name']);
    $this->assertSame('Draft subject', $payload['compose']['old']['subject']);
}
```

**Step 2: Run test to verify red**

Run: `php artisan test tests/Unit/ReachMailWorkspacePayloadTest.php`

Expected: failure because `ReachMailWorkspacePayload` does not exist.

**Step 3: Implement minimal payload**

`ReachMailWorkspacePayload::make()` returns:

```php
[
    'mode' => 'inbox',
    'theme' => 'system',
    'scope' => 'admin',
    'routes' => [
        'conversations' => null,
        'compose' => null,
    ],
    'conversation' => $conversationPayload,
    'compose' => [
        'routes' => ['send' => null, 'search' => null, 'templates' => null],
        'templates' => [],
        'old' => ['subject' => '', 'body' => '', 'recipientIds' => []],
        'settings' => ['fromEmail' => '', 'replyToEmail' => ''],
    ],
]
```

Keep `ReachConversationWorkspacePayload::make()` intact for conversation mapping and wrap it rather than replacing route behavior.

**Step 4: Run test to verify green**

Run: `php artisan test tests/Unit/ReachMailWorkspacePayloadTest.php`

Expected: pass.

**Step 5: Commit**

```bash
git add app/Support/ReachMailWorkspacePayload.php app/Support/ReachConversationWorkspacePayload.php app/Http/Controllers/Admin/AdminReachConversationController.php app/Http/Controllers/Reach/ConversationController.php app/Http/Controllers/Admin/AdminReachSendEmailController.php tests/Unit/ReachMailWorkspacePayloadTest.php
git commit -m "feat: add unified reach mail payload"
```

### Task 3: Replace Send Email Blade With React Shell

**Files:**
- Modify: `resources/views/admin/reach/send-email/index.blade.php`
- Modify: `tests/Unit/ReachConversationWorkspaceBladeShellTest.php`

**Step 1: Write the failing test**

Add assertions that the direct-send page no longer owns inline recipient/template JavaScript:

```php
public function test_send_email_view_uses_react_mail_workspace_shell(): void
{
    $content = file_get_contents(base_path('resources/views/admin/reach/send-email/index.blade.php')) ?: '';

    $this->assertStringContainsString("@include('reach.conversations._workspace')", $content);
    $this->assertStringNotContainsString('recipient-search', $content);
    $this->assertStringNotContainsString('template-load-btn', $content);
    $this->assertStringNotContainsString('fetch(`{{ route', $content);
}
```

**Step 2: Run test to verify red**

Run: `php artisan test tests/Unit/ReachConversationWorkspaceBladeShellTest.php`

Expected: failure because the old Blade form and inline JavaScript are still present.

**Step 3: Implement minimal Blade replacement**

Make `resources/views/admin/reach/send-email/index.blade.php`:

```blade
@extends('layouts.app')

@section('title', 'Compose Mail')

@section('content')
    @include('reach.conversations._workspace')
@endsection
```

The controller must pass `$workspacePayload` with mode `compose`.

**Step 4: Run test to verify green**

Run the same PHPUnit command and expect pass.

**Step 5: Commit**

```bash
git add resources/views/admin/reach/send-email/index.blade.php tests/Unit/ReachConversationWorkspaceBladeShellTest.php
git commit -m "feat: replace send email blade with mail workspace"
```

### Task 4: Build React Data Model and Utilities

**Files:**
- Create: `resources/js/reach-mail/types.ts`
- Create: `resources/js/reach-mail/utils.ts`
- Create: `tests/js/reach-mail-utils.test.mjs`

**Step 1: Write the failing JS test**

Test route interpolation, initials, HTML stripping, and folder counts:

```js
import { strict as assert } from 'node:assert';
import { initialsFor, plainTextFromHtml, summarizeFolders } from '../../resources/js/reach-mail/utils.ts';

assert.equal(initialsFor('Premium Fitness'), 'PF');
assert.equal(plainTextFromHtml('<p>Hello<br>Team</p>'), 'Hello Team');
assert.deepEqual(summarizeFolders([{ unreadCount: 2 }, { unreadCount: 3 }]).inbox, 5);
```

**Step 2: Run test to verify red**

Run: `node tests/js/reach-mail-utils.test.mjs`

Expected: module not found.

**Step 3: Implement utility module**

Export pure functions only; keep browser-specific APIs out of utility tests.

**Step 4: Run test to verify green**

Run: `node tests/js/reach-mail-utils.test.mjs`

Expected: pass.

**Step 5: Commit**

```bash
git add resources/js/reach-mail/types.ts resources/js/reach-mail/utils.ts tests/js/reach-mail-utils.test.mjs
git commit -m "feat: add reach mail utilities"
```

### Task 5: Implement Inbox, Sent, Junk, and Detail Views

**Files:**
- Create: `resources/js/reach-mail/components/MailShell.tsx`
- Create: `resources/js/reach-mail/components/MailSidebar.tsx`
- Create: `resources/js/reach-mail/components/MailMetrics.tsx`
- Create: `resources/js/reach-mail/components/MailList.tsx`
- Create: `resources/js/reach-mail/components/ConversationDetailPanel.tsx`
- Create: `resources/js/reach-mail/components/SentMailPanel.tsx`
- Create: `resources/js/reach-mail/components/JunkMailPanel.tsx`
- Create: `resources/js/reach-mail/components/CustomerFoldersPanel.tsx`
- Modify: `resources/js/reach-mail/ReachMailWorkspace.tsx`
- Modify: `tests/Unit/ReachMailWorkspaceSourceTest.php`

**Step 1: Write failing source assertions**

Assert mockup-critical labels and route preservation:

```php
$sources = implode("\n", array_map('file_get_contents', [
    base_path('resources/js/reach-mail/components/MailShell.tsx'),
    base_path('resources/js/reach-mail/components/MailSidebar.tsx'),
    base_path('resources/js/reach-mail/components/ConversationDetailPanel.tsx'),
    base_path('resources/js/reach-mail/components/JunkMailPanel.tsx'),
    base_path('resources/js/reach-mail/components/SentMailPanel.tsx'),
    base_path('resources/js/reach-mail/components/CustomerFoldersPanel.tsx'),
]));

foreach (['Customer Folders', 'Mailbox Overview', 'Activity Timeline', 'Why is this in Junk?', 'Email Performance', 'Quick Reply'] as $label) {
    $this->assertStringContainsString($label, $sources);
}

$this->assertStringContainsString('conversation.displayRoute', $sources);
$this->assertStringContainsString('attachment.downloadUrl', $sources);
```

**Step 2: Run test to verify red**

Run: `php artisan test tests/Unit/ReachMailWorkspaceSourceTest.php`

Expected: missing component files/labels.

**Step 3: Implement components**

Use static, memoized arrays for mockup folder/category/sidebar data. Use payload conversations for real list rows and selected detail. Use anchors for existing conversation routes and attachment download URLs. Use disabled buttons or `type="button"` for junk/safe/block/delete controls that do not have current backend routes.

**Step 4: Run test to verify green**

Run: `php artisan test tests/Unit/ReachMailWorkspaceSourceTest.php`

Expected: pass.

**Step 5: Commit**

```bash
git add resources/js/reach-mail tests/Unit/ReachMailWorkspaceSourceTest.php
git commit -m "feat: build reach mail conversation views"
```

### Task 6: Implement Compose View With Existing Send/Search/Template Wiring

**Files:**
- Create: `resources/js/reach-mail/components/ComposeMailPanel.tsx`
- Create: `resources/js/reach-mail/hooks/useRecipientSearch.ts`
- Modify: `resources/js/reach-mail/ReachMailWorkspace.tsx`
- Modify: `tests/Unit/ReachMailWorkspaceSourceTest.php`

**Step 1: Write failing source assertions**

Assert the React compose form uses existing form field names and routes:

```php
$compose = file_get_contents(base_path('resources/js/reach-mail/components/ComposeMailPanel.tsx')) ?: '';
$hook = file_get_contents(base_path('resources/js/reach-mail/hooks/useRecipientSearch.ts')) ?: '';

$this->assertStringContainsString('recipient_ids[]', $compose);
$this->assertStringContainsString('name="subject"', $compose);
$this->assertStringContainsString('name="body"', $compose);
$this->assertStringContainsString('compose.routes.send', $compose);
$this->assertStringContainsString('compose.routes.search', $hook);
$this->assertStringContainsString('Load Template', $compose);
$this->assertStringContainsString('Send Email', $compose);
```

**Step 2: Run test to verify red**

Run: `php artisan test tests/Unit/ReachMailWorkspaceSourceTest.php`

Expected: missing compose fields/hook.

**Step 3: Implement compose**

Render a normal POST form:

```tsx
<form method="post" action={compose.routes.send}>
    <input type="hidden" name="_token" value={payload.csrfToken} />
    {recipients.map((recipient) => (
        <input key={recipient.id} type="hidden" name="recipient_ids[]" value={recipient.id} />
    ))}
    <input name="subject" value={subject} onChange={...} />
    <textarea name="body" value={body} onChange={...} />
</form>
```

Recipient search calls `compose.routes.search` with `X-Requested-With: XMLHttpRequest`. Template buttons populate subject/body from the payload.

**Step 4: Run test to verify green**

Run: `php artisan test tests/Unit/ReachMailWorkspaceSourceTest.php`

Expected: pass.

**Step 5: Commit**

```bash
git add resources/js/reach-mail/components/ComposeMailPanel.tsx resources/js/reach-mail/hooks/useRecipientSearch.ts resources/js/reach-mail/ReachMailWorkspace.tsx tests/Unit/ReachMailWorkspaceSourceTest.php
git commit -m "feat: wire compose mail workspace"
```

### Task 7: Add Scoped Styling for Mockup Fidelity

**Files:**
- Modify: `resources/css/app.css`
- Modify: `resources/js/reach-mail/ReachMailWorkspace.tsx`
- Create: `tests/Unit/ReachMailWorkspaceStylesSourceTest.php`

**Step 1: Write failing style-source test**

Assert scoped class names and responsive/dark-mode rules:

```php
$css = file_get_contents(base_path('resources/css/app.css')) ?: '';

foreach (['.reach-mail-shell', '.reach-mail-dark', '.reach-mail-list', '.reach-mail-compose', '.reach-mail-folders', '@media (max-width: 1024px)'] as $selector) {
    $this->assertStringContainsString($selector, $css);
}
```

**Step 2: Run test to verify red**

Run: `php artisan test tests/Unit/ReachMailWorkspaceStylesSourceTest.php`

Expected: missing selectors.

**Step 3: Implement CSS**

Add scoped rules under a `/* Reach mail workspace */` block. Match the mockups with:
- Dense 3-column desktop layout and stacked tablet/mobile behavior.
- Light and dark palettes.
- Stable row heights and non-shifting action bars.
- Drawer/panel layout for customer folders.
- No external images or blocked remote assets.

**Step 4: Run test to verify green**

Run: `php artisan test tests/Unit/ReachMailWorkspaceStylesSourceTest.php`

Expected: pass.

**Step 5: Commit**

```bash
git add resources/css/app.css resources/js/reach-mail/ReachMailWorkspace.tsx tests/Unit/ReachMailWorkspaceStylesSourceTest.php
git commit -m "feat: style reach mail workspace"
```

### Task 8: Build and Browser Verification

**Files:**
- Potential fixes only in files touched by Tasks 1-7.

**Step 1: Run focused tests**

Run:

```bash
php artisan test tests/Unit/ReachMailWorkspacePayloadTest.php tests/Unit/ReachMailWorkspaceSourceTest.php tests/Unit/ReachMailWorkspaceStylesSourceTest.php tests/Unit/ReachConversationsMountSourceTest.php tests/Unit/ReachConversationWorkspaceBladeShellTest.php
node tests/js/reach-mail-utils.test.mjs
```

Expected: all pass.

**Step 2: Run frontend build**

Run: `npm run build`

Expected: Vite build exits 0.

**Step 3: Browser QA**

Start the local app if needed, then use the Browser plugin to inspect:
- `/admin/reach/conversations`
- `/admin/reach/send-email`

Check desktop and mobile widths for:
- Inbox/detail/side panel visible and not overlapping.
- Compose form uses the React layout and posts to the existing send route.
- Dark mode renders the mockup-inspired dark workspace.
- No blocked remote logo assets, remote fonts, or `srcdoc` warnings introduced by this work.

**Step 4: Final cleanup**

Run: `git status --short`

Confirm only intended mail/conversation files and committed plan files changed, plus pre-existing unrelated onboarding files.

**Step 5: Commit any verification fixes**

```bash
git add <fixed-files>
git commit -m "fix: polish reach mail workspace verification"
```
