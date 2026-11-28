# Shared Responsive Conversations Inbox Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Replace the shared Reach conversations Blade workspace with a premium responsive React + TypeScript inbox UI that works for both software admins and gym owners, keeping desktop split view and adding a stacked mobile list -> thread flow.

**Architecture:** Keep the current Laravel routes and controllers as the source of truth, but mount a shared React island inside `resources/views/reach/conversations/_workspace.blade.php`. Serialize the current inbox/thread data through one shared payload builder so both `AdminReachConversationController` and `Reach\ConversationController` feed the same frontend contract. The React workspace handles responsive layout, selection state, mobile navigation, infinite-loading presentation, and the upgraded reply composer UI, while existing reply/download endpoints remain unchanged.

**Tech Stack:** Laravel, Blade, React, TypeScript, Tailwind CSS, Vite, PHPUnit feature/unit tests, existing Reach controllers and models.

---

### Task 1: Lock the shared conversations page shell contract in tests

**Files:**
- Create: `tests/Feature/Reach/ReachConversationWorkspaceShellTest.php`
- Create: `tests/Feature/Admin/AdminReachConversationWorkspaceShellTest.php`
- Modify: `resources/views/reach/conversations/_workspace.blade.php`

**Step 1: Write the failing tests**

Create feature tests that:
- open the gym-owner inbox route and assert the page contains:
  - a React mount node for the conversations workspace
  - a JSON payload script tag
  - the shared conversations page title
- open the software-admin inbox route and assert the same shell exists for admin scope
- assert the rendered HTML includes scope-aware payload markers such as:
  - `admin` vs `gym`
  - `indexRoute`
  - `showRoute`
  - `replyRoute`

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Reach\ReachConversationWorkspaceShellTest.php tests\Feature\Admin\AdminReachConversationWorkspaceShellTest.php
```

Expected: FAIL because the current workspace is still static Blade markup with no mount shell/payload script.

**Step 3: Write minimal implementation**

Update `resources/views/reach/conversations/_workspace.blade.php` to render only:
- a wrapper element
- a mount node, for example:
```blade
<div id="reach-conversations-root" class="min-h-[calc(100vh-10rem)]"></div>
```
- a payload script tag, for example:
```blade
<script id="reach-conversations-payload" type="application/json">
    {!! json_encode($workspacePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}
</script>
```

Keep the existing page titles in:
- `resources/views/reach/conversations/index.blade.php`
- `resources/views/admin/reach/conversations/index.blade.php`

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Reach\ReachConversationWorkspaceShellTest.php tests\Feature\Admin\AdminReachConversationWorkspaceShellTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/views/reach/conversations/_workspace.blade.php resources/views/reach/conversations/index.blade.php resources/views/admin/reach/conversations/index.blade.php tests/Feature/Reach/ReachConversationWorkspaceShellTest.php tests/Feature/Admin/AdminReachConversationWorkspaceShellTest.php
git commit -m "feat: add shared conversations workspace mount shell"
```

### Task 2: Add a shared payload serializer for admin and gym inboxes

**Files:**
- Create: `app/Support/ReachConversationWorkspacePayload.php`
- Modify: `app/Http/Controllers/Reach/ConversationController.php`
- Modify: `app/Http/Controllers/Admin/AdminReachConversationController.php`
- Create: `tests/Unit/ReachConversationWorkspacePayloadTest.php`

**Step 1: Write the failing test**

Create a unit test for `ReachConversationWorkspacePayload` that asserts:
- it normalizes conversation summaries into a consistent shape
- it normalizes selected thread messages with attachments
- it includes scope-aware route names/URLs
- it includes folder/search/selected id values
- it includes admin-only flags without breaking gym-owner payloads

Example target payload shape:
```php
[
    'scope' => 'admin',
    'folder' => 'inbox',
    'search' => '',
    'selectedConversationId' => 'uuid-value',
    'routes' => [
        'index' => '/admin/reach/conversations',
        'reply' => '/admin/reach/conversations/{uuid}/reply',
    ],
    'conversations' => [
        [
            'id' => 'uuid',
            'name' => 'Jane Member',
            'email' => 'jane@example.com',
            'subject' => 'Membership help',
            'preview' => 'Can you help...',
            'timestamp' => '2026-04-19T08:30:00+01:00',
            'unreadCount' => 2,
        ],
    ],
]
```

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationWorkspacePayloadTest.php
```

Expected: FAIL because the serializer does not exist yet.

**Step 3: Write minimal implementation**

Create `app/Support/ReachConversationWorkspacePayload.php` with methods similar to:
```php
public static function make(array $input): array
private static function mapConversation(ReachConversation $conversation): array
private static function mapMessage(ReachConversationMessage $message): array
private static function mapAttachment(ReachConversationAttachment $attachment): array
```

Update both controllers to build:
```php
$workspacePayload = ReachConversationWorkspacePayload::make([
    'scope' => 'admin',
    'folder' => $folder,
    'search' => $search,
    'conversations' => $conversations,
    'selectedConversation' => $selectedConversation,
    'replySubject' => $replySubject,
    'routes' => [...],
    'showAdminColumns' => true,
]);
```

Pass `$workspacePayload` into the view instead of exposing many raw view variables.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationWorkspacePayloadTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add app/Support/ReachConversationWorkspacePayload.php app/Http/Controllers/Reach/ConversationController.php app/Http/Controllers/Admin/AdminReachConversationController.php tests/Unit/ReachConversationWorkspacePayloadTest.php
git commit -m "feat: add shared conversations workspace payload builder"
```

### Task 3: Register the conversations React island in the shared app bundle

**Files:**
- Modify: `resources/js/app.js`
- Create: `resources/js/reach-conversations/index.tsx`
- Create: `tests/Unit/ReachConversationsMountSourceTest.php`

**Step 1: Write the failing test**

Create a lightweight unit/source test that asserts:
- `resources/js/app.js` looks for `reach-conversations-root`
- the conversations entry file exports a mount function
- the payload is read from `reach-conversations-payload`

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsMountSourceTest.php
```

Expected: FAIL because the mount logic and entrypoint do not exist.

**Step 3: Write minimal implementation**

In `resources/js/reach-conversations/index.tsx`:
```tsx
import { createRoot } from 'react-dom/client';
import { ConversationsWorkspace } from './workspace';

const readPayload = () => {
    const node = document.getElementById('reach-conversations-payload');
    return node ? JSON.parse(node.textContent || '{}') : {};
};

export const mountReachConversations = (mountNode: HTMLElement) => {
    const root = createRoot(mountNode);
    root.render(<ConversationsWorkspace initialPayload={readPayload()} />);
};
```

In `resources/js/app.js`, add:
```js
const initReachConversations = async () => {
    const mountNode = document.getElementById('reach-conversations-root');
    if (!mountNode) {
        return;
    }

    const { mountReachConversations } = await import('./reach-conversations/index.tsx');
    mountReachConversations(mountNode);
};
```

Call `initReachConversations()` from `initAppEnhancements()`.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsMountSourceTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/js/app.js resources/js/reach-conversations/index.tsx tests/Unit/ReachConversationsMountSourceTest.php
git commit -m "feat: register reach conversations react island"
```

### Task 4: Build the responsive workspace shell with desktop/tablet/mobile layout switching

**Files:**
- Create: `resources/js/reach-conversations/workspace.tsx`
- Create: `resources/js/reach-conversations/types.ts`
- Create: `resources/js/reach-conversations/hooks/useConversationWorkspaceState.ts`
- Create: `resources/js/reach-conversations/components/ConversationsToolbar.tsx`
- Create: `resources/js/reach-conversations/components/ConversationListPane.tsx`
- Create: `resources/js/reach-conversations/components/ConversationThreadPane.tsx`
- Create: `tests/Unit/ReachConversationsWorkspaceSourceTest.php`

**Step 1: Write the failing test**

Create a source-level unit test that asserts the workspace source contains:
- a desktop split layout hook such as `lg:grid-cols-[380px_minmax(0,1fr)]`
- a tablet-adjusted layout hook such as `md:grid-cols-[320px_minmax(0,1fr)]`
- a mobile navigation state like `mobileView`
- a mobile back button label like `Back to conversations`

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsWorkspaceSourceTest.php
```

Expected: FAIL because the responsive workspace shell does not exist.

**Step 3: Write minimal implementation**

Create `resources/js/reach-conversations/types.ts` with payload and UI types:
```ts
export type WorkspaceScope = 'admin' | 'gym';
export type WorkspaceTab = 'inbox' | 'events';
export type MobileView = 'list' | 'thread';
```

Create `useConversationWorkspaceState.ts` with state for:
- `activeTab`
- `searchQuery`
- `selectedConversationId`
- `mobileView`
- `loadingMore`
- `hasMore`
- `composerText`

Create `workspace.tsx` with:
- a top-level responsive container
- desktop/tablet split layout
- conditional mobile list/thread screens
- shared selected conversation lookup

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsWorkspaceSourceTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/js/reach-conversations/workspace.tsx resources/js/reach-conversations/types.ts resources/js/reach-conversations/hooks/useConversationWorkspaceState.ts resources/js/reach-conversations/components/ConversationsToolbar.tsx resources/js/reach-conversations/components/ConversationListPane.tsx resources/js/reach-conversations/components/ConversationThreadPane.tsx tests/Unit/ReachConversationsWorkspaceSourceTest.php
git commit -m "feat: add responsive conversations workspace shell"
```

### Task 5: Implement the conversations list pane with mobile-safe navigation and infinite loading

**Files:**
- Create: `resources/js/reach-conversations/components/ConversationList.tsx`
- Create: `resources/js/reach-conversations/components/ConversationListItem.tsx`
- Create: `resources/js/reach-conversations/components/ConversationListSkeleton.tsx`
- Create: `resources/js/reach-conversations/hooks/useConversationListWindow.ts`
- Modify: `resources/js/reach-conversations/workspace.tsx`
- Create: `tests/Unit/ReachConversationsListSourceTest.php`

**Step 1: Write the failing test**

Create a source test that asserts:
- list pane includes sticky search/filter UI
- conversation rows expose selected/unread states
- the list uses `IntersectionObserver` for load-more behavior
- mobile touch targets use minimum-height classes like `min-h-11` or equivalent

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsListSourceTest.php
```

Expected: FAIL because the list components do not exist.

**Step 3: Write minimal implementation**

Implement:
- `ConversationListItem.tsx`
  - sender name
  - subject
  - preview
  - timestamp
  - unread badge
  - selected state
- `ConversationList.tsx`
  - sticky top search/tabs
  - rendered list window
  - loading skeleton rows
  - empty state
  - end-of-list state
- `useConversationListWindow.ts`
  - hold current visible count
  - append more rows when a sentinel intersects

When a conversation is tapped on mobile:
```ts
setSelectedConversationId(id);
setMobileView('thread');
```

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsListSourceTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/js/reach-conversations/components/ConversationList.tsx resources/js/reach-conversations/components/ConversationListItem.tsx resources/js/reach-conversations/components/ConversationListSkeleton.tsx resources/js/reach-conversations/hooks/useConversationListWindow.ts resources/js/reach-conversations/workspace.tsx tests/Unit/ReachConversationsListSourceTest.php
git commit -m "feat: add responsive conversations list pane"
```

### Task 6: Implement the thread pane, mobile back flow, and premium message presentation

**Files:**
- Create: `resources/js/reach-conversations/components/ConversationThreadHeader.tsx`
- Create: `resources/js/reach-conversations/components/MessageCard.tsx`
- Create: `resources/js/reach-conversations/components/ConversationEmptyState.tsx`
- Modify: `resources/js/reach-conversations/components/ConversationThreadPane.tsx`
- Modify: `resources/js/reach-conversations/workspace.tsx`
- Create: `tests/Unit/ReachConversationsThreadSourceTest.php`

**Step 1: Write the failing test**

Create a source test that asserts:
- thread pane includes a mobile back button
- thread header is sticky
- inbound and outbound messages have distinct presentation hooks
- the empty state for no selected conversation exists

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsThreadSourceTest.php
```

Expected: FAIL because the thread components are not implemented yet.

**Step 3: Write minimal implementation**

Implement:
- `ConversationThreadHeader.tsx`
  - mobile back button with `aria-label="Back to conversations"`
  - sender name/email
  - subject
  - route-aware action buttons
- `MessageCard.tsx`
  - direction-aware card tone and alignment
  - timestamp
  - body
  - attachments section
- `ConversationThreadPane.tsx`
  - sticky header
  - scrollable message region
  - empty state when no conversation is selected

On mobile back:
```ts
setMobileView('list');
restoreListScroll();
```

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsThreadSourceTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/js/reach-conversations/components/ConversationThreadHeader.tsx resources/js/reach-conversations/components/MessageCard.tsx resources/js/reach-conversations/components/ConversationEmptyState.tsx resources/js/reach-conversations/components/ConversationThreadPane.tsx resources/js/reach-conversations/workspace.tsx tests/Unit/ReachConversationsThreadSourceTest.php
git commit -m "feat: add responsive conversations thread pane"
```

### Task 7: Implement the responsive reply composer without changing backend reply behavior

**Files:**
- Create: `resources/js/reach-conversations/components/ReplyComposer.tsx`
- Create: `resources/js/reach-conversations/hooks/useAutoResizeTextarea.ts`
- Modify: `resources/js/reach-conversations/components/ConversationThreadPane.tsx`
- Create: `tests/Unit/ReachConversationsComposerSourceTest.php`

**Step 1: Write the failing test**

Create a source test that asserts:
- the composer includes an auto-resizing textarea hook
- the composer includes attachment and send controls
- mobile sticky/fixed bottom behavior exists
- the send button uses the current backend reply action instead of a fake-only handler

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsComposerSourceTest.php
```

Expected: FAIL because the new composer does not exist.

**Step 3: Write minimal implementation**

Implement `ReplyComposer.tsx` using a real HTML form that posts to the route from payload:
```tsx
<form method="POST" action={replyAction} encType="multipart/form-data">
    <input type="hidden" name="_token" value={csrfToken} />
    <textarea name="body" ... />
    <input type="file" name="attachments[]" multiple hidden ref={fileInputRef} />
    <button type="submit">Send</button>
</form>
```

Add:
- auto-resizing textarea
- mobile-safe bottom spacing
- large touch-friendly send button
- subject field only if the existing flow still requires it in this workspace

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\ReachConversationsComposerSourceTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/js/reach-conversations/components/ReplyComposer.tsx resources/js/reach-conversations/hooks/useAutoResizeTextarea.ts resources/js/reach-conversations/components/ConversationThreadPane.tsx tests/Unit/ReachConversationsComposerSourceTest.php
git commit -m "feat: add responsive conversations reply composer"
```

### Task 8: Polish accessibility, visual hierarchy, and end-to-end verification

**Files:**
- Modify as needed:
  - `resources/js/reach-conversations/**/*.tsx`
  - `resources/views/reach/conversations/_workspace.blade.php`
  - `tests/Feature/Reach/ReachConversationWorkspaceShellTest.php`
  - `tests/Feature/Admin/AdminReachConversationWorkspaceShellTest.php`

**Step 1: Add the final failing expectations**

Extend the focused tests to check for:
- sticky toolbar behavior hooks
- mobile back button label
- list/thread shell presence in the rendered page
- preserved role-aware payload fields required by the frontend

**Step 2: Run focused tests to verify current gaps**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Reach\ReachConversationWorkspaceShellTest.php tests\Feature\Admin\AdminReachConversationWorkspaceShellTest.php tests\Unit\ReachConversationWorkspacePayloadTest.php tests\Unit\ReachConversationsMountSourceTest.php tests\Unit\ReachConversationsWorkspaceSourceTest.php tests\Unit\ReachConversationsListSourceTest.php tests\Unit\ReachConversationsThreadSourceTest.php tests\Unit\ReachConversationsComposerSourceTest.php
```

Expected: some failures or styling gaps before final polish is complete.

**Step 3: Make the final implementation adjustments**

Polish:
- typography and spacing
- subtle borders/shadows
- focus states
- sticky behavior
- mobile-safe spacing around the composer
- unread/selected styling

Do not add out-of-scope features:
- no swipe gestures
- no pull-to-refresh

**Step 4: Run the full focused verification suite**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Reach\ReachConversationWorkspaceShellTest.php tests\Feature\Admin\AdminReachConversationWorkspaceShellTest.php tests\Unit\ReachConversationWorkspacePayloadTest.php tests\Unit\ReachConversationsMountSourceTest.php tests\Unit\ReachConversationsWorkspaceSourceTest.php tests\Unit\ReachConversationsListSourceTest.php tests\Unit\ReachConversationsThreadSourceTest.php tests\Unit\ReachConversationsComposerSourceTest.php
npm run build
```

Expected:
- PHPUnit: all targeted tests pass
- Vite build completes successfully

**Step 5: Commit**

```bash
git add resources/js/reach-conversations resources/js/app.js resources/views/reach/conversations/_workspace.blade.php app/Support/ReachConversationWorkspacePayload.php app/Http/Controllers/Reach/ConversationController.php app/Http/Controllers/Admin/AdminReachConversationController.php tests/Feature/Reach/ReachConversationWorkspaceShellTest.php tests/Feature/Admin/AdminReachConversationWorkspaceShellTest.php tests/Unit/ReachConversationWorkspacePayloadTest.php tests/Unit/ReachConversationsMountSourceTest.php tests/Unit/ReachConversationsWorkspaceSourceTest.php tests/Unit/ReachConversationsListSourceTest.php tests/Unit/ReachConversationsThreadSourceTest.php tests/Unit/ReachConversationsComposerSourceTest.php
git commit -m "feat: deliver responsive shared conversations inbox"
```
