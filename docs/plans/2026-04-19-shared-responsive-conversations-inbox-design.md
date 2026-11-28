# Shared Responsive Conversations Inbox Design Summary

**Date:** 2026-04-19

## Goal
Redesign the shared Reach conversations inbox for both software admins and gym owners into a premium, production-ready messaging workspace that keeps the efficient split-view desktop experience while becoming fully mobile-friendly and responsive.

## Approved Decisions
- Use one shared conversations UI for both software admin and gym-owner Reach inboxes.
- Keep the existing Laravel Reach routes, controllers, reply actions, and attachment download flows.
- Replace the current shared Blade workspace with a React + TypeScript island mounted inside the existing page.
- Desktop keeps a split-pane inbox layout.
- Tablet keeps the split pane with a narrower list and tighter spacing.
- Mobile switches to a stacked list -> thread navigation pattern.
- Preserve selected conversation state, search state, and list scroll position when moving between list and thread views on mobile.
- Keep the aesthetic polished, modern, and enterprise-grade.
- Do not include bonus features in this change:
  - no swipe gestures
  - no pull-to-refresh
  - no extra mobile-only experiments beyond the approved responsive model

## Existing Repo Context
- Shared inbox routes already exist for both scopes:
  - `reach.conversations.*`
  - `admin.reach.conversations.*`
- Both scopes currently render through the same shared Blade workspace:
  - `resources/views/reach/conversations/_workspace.blade.php`
- The admin page includes that same shared partial:
  - `resources/views/admin/reach/conversations/index.blade.php`
- The owner page also includes the same shared partial:
  - `resources/views/reach/conversations/index.blade.php`
- The repo already uses a React island pattern with lazy mounting from `resources/js/app.js`.
- Vite already supports React, so a new TSX inbox surface can be introduced without changing the build toolchain.

## Architecture
### Rendering model
- Keep the current Laravel page routes and server rendering.
- Replace the body of `resources/views/reach/conversations/_workspace.blade.php` with:
  - a mount node for the React inbox workspace
  - a JSON payload script tag containing normalized initial data
  - optional minimal fallback markup only if needed for resilience
- Add a new lazy-mounted React entrypoint from `resources/js/app.js`, following the same pattern used by the existing dashboard React islands.

### Shared React island
- Create a dedicated conversations frontend area under `resources/js/reach-conversations/`.
- Use one shared React app for both software admin and gym-owner inboxes.
- Pass role-aware configuration from Blade into the app:
  - current scope: `admin` or `gym`
  - route names/URLs for list, show, reply, and attachments
  - initial folder state: `inbox` or `events`
  - current search query
  - selected conversation id
  - whether admin-only metadata is available

### Server payload
- Normalize current server-side conversation data into a single typed payload contract.
- Prefer a shared serializer/helper so both controllers produce the same payload structure without duplicating view logic.
- Keep reply posting and attachment downloading on the existing backend endpoints.

## Frontend Component Model
- `ConversationsWorkspace`
- `ConversationsToolbar`
- `ConversationListPane`
- `ConversationList`
- `ConversationListItem`
- `ConversationThreadPane`
- `ConversationThreadHeader`
- `MessageCard`
- `ReplyComposer`
- `ConversationEmptyState`
- `ConversationSkeletons`

### Supporting hooks/utilities
- `useConversationWorkspaceState`
- `useConversationListWindow`
- `useAutoResizeTextarea`
- `usePreservedScrollPosition`
- `types.ts`
- `payload.ts` or `normalizers.ts`

## Responsive Behavior
### Desktop (`lg+`)
- Keep a premium split-view layout.
- Left pane width: approximately `380px`.
- Right pane fills remaining space.
- Sticky workspace header.
- Independent scrolling:
  - list pane scrolls internally
  - thread pane scrolls internally
- Reply composer remains pinned near the bottom of the thread pane.

### Tablet (`md`)
- Keep the split-pane model.
- Narrow the list pane to approximately `320px`.
- Reduce spacing density slightly while preserving readability.
- Keep the same interaction model as desktop.

### Mobile (`sm`)
- Switch to a single-column stacked navigation model.
- Default screen is the conversation list.
- Selecting a conversation transitions to a full-screen thread view.
- Thread view includes a back button that returns to the list.
- Returning to the list preserves:
  - selected conversation
  - search query
  - active tab
  - list scroll position

## Interaction And State
### Workspace state
- `activeTab`
- `searchQuery`
- `selectedConversationId`
- `mobileView` with values `list` or `thread`
- `loadingMore`
- `hasMore`
- `composerText`
- `composerAttachments`
- `submittingReply`
- `unreadMap`

### List behavior
- Sticky search/filter region at the top of the list pane.
- Tabs for `Inbox` and `Events`.
- Infinite-loading list behavior driven by `IntersectionObserver`.
- Large touch targets on mobile.
- Clear visual distinction for:
  - hovered items
  - selected item
  - unread item
  - empty state
  - loading state
  - end-of-list state

### Thread behavior
- Sticky thread header with:
  - sender name
  - sender email
  - conversation subject
  - status/tag chips where available
  - quick actions
- Distinct inbound/outbound message presentation.
- Attachments rendered as clean chips/cards.
- Message body spacing optimized for narrow screens as well as wide screens.

### Composer behavior
- Desktop/tablet:
  - pinned within the thread pane
  - full reply controls
- Mobile:
  - fixed at the bottom of the viewport/thread screen
  - auto-resizing textarea
  - simplified attachment action
  - strong send button
  - spacing that stays usable when the keyboard is open

## Visual Direction
- Neutral premium surfaces with subtle layering.
- Strong spacing rhythm and crisp typography.
- Light borders and restrained shadows.
- Readable information hierarchy over decorative effects.
- Smooth, minimal transitions only where helpful.
- Structure should remain dark-mode friendly even if this change does not fully redesign dark mode.

## Accessibility
- Focusable conversation rows with clear focus styles.
- Explicit labels on mobile back button, send button, attachment control, and quick actions.
- Semantic regions for list pane and thread pane where practical.
- Sufficient touch target size on mobile.
- Strong contrast for unread states, metadata, and action controls.

## Performance
- Keep the list rendering optimized for large datasets by windowing or rendering only the visible slice.
- Memoize list items and message cards where helpful.
- Avoid unnecessary full-workspace re-renders when typing in the composer.
- Keep the initial implementation compatible with the existing server-driven payload instead of introducing new API waterfalls.

## Testing Strategy
- Feature tests for both scopes to verify:
  - the page renders the React mount node
  - the payload script is present
  - route/config values are serialized correctly
- Unit tests for any new payload serializer/helper.
- Lightweight source/layout tests for the new TSX workspace if needed, consistent with existing repo patterns for view/source assertions.
- Build verification via `npm run build`.

## Out Of Scope
- Swipe-back gestures
- Pull-to-refresh
- New JSON API endpoints
- Replacing reply submission with a fully client-driven send flow
- Real-time websocket inbox sync
- Reworking the backend data model for conversations

## Rollout Notes
- This change should be delivered through the shared workspace so both software admin and gym-owner inboxes improve together.
- Existing URLs and reply/download behavior must remain stable.
- The implementation should prioritize compatibility with the current Reach mail flow over introducing new backend dependencies.
