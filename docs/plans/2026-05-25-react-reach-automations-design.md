# React Reach Automations Design

**Date:** 2026-05-25

## Decision

Replace both Reach Automations pages with a shared React page:

- Software admin: `/admin/reach/automations`
- Gym owner: `/reach/automations`

Blade remains only as the authenticated Laravel shell plus a React mount node and JSON payload. The Automations experience itself is implemented in React and scoped CSS.

## Goals

- Follow the supplied light and dark mockups as the visual source of truth.
- Render the full page in React for both software admins and gym owners.
- Preserve existing authorization, templates, automation definitions, and POST save routes.
- Keep template selection and enabled/paused settings real, backed by the current `ReachAutomationSetting` model.
- Include metric cards, tabs, search/filter controls, workflow table, pagination shell, and recent activity in both light and dark themes.

## Non-Goals

- No new backend automation builder.
- No fake destructive actions.
- No replacement of the shared authenticated sidebar/header layout.
- No new SMS automation engine in this pass.

## Architecture

Create `resources/js/reach-automations/index.jsx` and `resources/css/reach-automations.css`. Both existing controllers build normalized payloads with:

- scope metadata
- route URLs
- CSRF token
- automation workflow rows
- templates
- metric cards
- recent activity
- optional admin-only stats from platform logs

The React page owns UI state for filtering, tab selection, search, pagination, template selection, enabled status, local notices, and form submission. A hidden form posts the current React state to the existing update route.

## Data Flow

Controllers query existing automation definitions, templates, settings, and email logs. Owner data is scoped to the authenticated gym. Admin data is platform scoped with `gym_id = null` settings and all matching platform email logs.

React receives the payload from an inline JSON script. Changes stay local until the user saves. Submission includes the same field names the existing controllers already accept: `automations[key][enabled]` and `automations[key][template_uuid]`.

## UI Design

The page mirrors the mockups:

- compact page header with `Templates` and primary action
- four metric cards with colored icons
- segmented workflow tabs
- search and filters controls
- dense workflow table with channel, status, trigger, performance, and action controls
- recent activity panel
- dark mode with deep surfaces, restrained borders, blue accents, and semantic status colors

Gym owner and software admin use the same visual language. Copy and rows adapt by scope.

## Testing

- Feature tests assert both Blade shells are replaced by React mounts and JSON payloads.
- Source tests assert the React entry, CSS, dark-mode styles, and major component names exist.
- Existing save route behavior remains covered by the unchanged controllers and is smoke-tested by page payload tests.
- Verify with focused PHPUnit tests and `npm run build`.
