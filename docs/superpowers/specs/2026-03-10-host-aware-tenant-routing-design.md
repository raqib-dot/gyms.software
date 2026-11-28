# Host-Aware Tenant Routing Design

**Date:** 2026-03-10

**Sub-project:** Tenant website routing foundation

**Goal:** Replace the current tenant-root redirect behavior with a host-aware routing model that lets each active gym own its root host for public pages, while keeping software admin, gym operator, and member surfaces separated and canonical.

## Scope

This spec covers the first implementation cycle only:

- host-first tenant resolution
- canonical host enforcement between platform subdomains and custom domains
- tenant-root public website rendering and fallback behavior
- route-family separation for software admin, gym operator, and member surfaces
- prefixed auth routes for gym operators and members
- package gating for the website module
- regression coverage for routing, auth surfaces, and settings merge behavior

## Out Of Scope

This spec does not include:

- website template gallery
- website editor UI
- owner-side website configuration screens
- public website content builder
- member dashboard features
- member billing, booking, messaging, or renewal flows
- final visual design system for tenant websites

Those follow as later sub-project specs once the routing foundation is stable.

## Current Codebase Constraints

The existing app is a single Laravel codebase with shared tenant structures and existing cluster/BYOD support.

Important current behaviors:

- `routes/web.php` serves marketing on `/` for the admin node and redirects tenant roots away from the node.
- `routes/auth.php` and `AuthenticatedSessionController` currently distinguish only `admin` vs `owner` login surfaces.
- `TenantScope` currently resolves tenant context mainly from the authenticated user or session, not from the request host.
- `CanonicalHostRedirect` only normalizes `www.*` today.
- `Gym` already supports both `subdomain` and `custom_domain`.
- `GymPackage` already exposes package feature flags through `Gym::hasFeature(...)`.
- `users.role = member` already exists and remains the source of truth for members.
- child-node sync already preserves tenant-managed settings and only syncs admin-owned feature flags.

This design builds on those patterns rather than replacing them.

## Approved Product Rules

The following rules were approved during brainstorming:

- Active tenant hosts should render tenant-owned public pages at the root.
- Unknown or inactive tenant hosts return `404`.
- If a valid tenant exists but the website module is unavailable, render a polished holding page with the gym logo centered and a styled `Powered by gyms.software` footer.
- If a site is not yet published, use the same holding-page fallback in phase 1.
- The tenant website only serves public pages.
- Gym owner and staff auth moves to `/gym/login`.
- Member auth moves to `/member/login`.
- On tenant hosts, `/login` returns `404`.
- On tenant hosts, `/admin/login` returns `404`.
- On the master admin host, `/login` returns `404`.
- Software admin auth stays on `/admin/login` and only on the master host.
- When a gym has a custom domain, it becomes canonical for all tenant traffic, including `/gym/*` and `/member/*`.
- Development does not need compatibility redirects for the old tenant `/login`; it can become `404`.

## Architecture Overview

The routing foundation should separate two concerns that are currently blurred:

1. **Host context**
   Determines what the incoming request host represents and which route families may render.

2. **Authenticated tenant scope**
   Determines which gym-scoped data a signed-in user may access.

These concerns must cooperate, but they must not be the same mechanism. Public root rendering should come from host context. Signed-in data isolation should continue to come from tenant scope.

## Request Handling Model

### 1. Host Resolver

Introduce a dedicated host-resolution layer that classifies every web request into one of:

- master admin host
- tenant custom domain
- tenant platform subdomain
- unknown host

Resolution order:

1. match `custom_domain`
2. fall back to `<subdomain>.<platform-base-domain>`
3. otherwise treat as unknown

Only active gyms are valid tenant matches.

### 2. Host Context

Bind a host-level request context with values equivalent to:

- resolved gym or `null`
- host kind
- canonical host
- whether the request is on the master host
- whether the host is valid for tenant rendering

Public controllers, route guards, and auth surface logic should consume this context instead of inferring tenant identity from the signed-in user.

### 3. Canonical Host Enforcement

Canonical host checks run before auth flow decisions.

Rules:

- `www.*` normalization remains in place.
- if a tenant has a custom domain, every tenant request canonicalizes there
- platform subdomains remain valid only when no custom domain is set
- unknown or inactive tenant hosts short-circuit to `404`

Canonicalization must apply to:

- `/`
- public tenant pages
- `/gym/*`
- `/member/*`

For non-GET requests, redirects should preserve method semantics the same way the existing canonical redirect middleware already does.

### 4. Surface Router

Route access is determined by host context plus path family.

#### Master admin host

- `/` renders the platform marketing site
- `/admin/login` is the only software admin login surface
- `/login` returns `404`
- tenant public pages do not render here
- tenant operator/member apps do not render here

#### Tenant canonical host

- root namespace is reserved for public tenant pages only
- `/login` returns `404`
- `/admin/login` returns `404`
- `/gym/*` is the gym operator app
- `/member/*` is the member app

#### Unknown or inactive host

- return `404`

## Route Families

### Public tenant routes

These routes are host-aware and available only on tenant hosts:

- `/`
- `/about`
- `/classes`
- `/memberships`
- `/contact`
- future public content pages

These pages may render only public content. They must not become alternate entry points into the app.

### Gym operator routes

The existing owner/staff app should be remounted under `/gym/*`.

Examples:

- `/gym/login`
- `/gym/dashboard`
- `/gym/members`
- `/gym/classes`
- `/gym/settings`

Phase 1 should move the operator surface rather than trying to preserve root-level app URLs on tenant hosts.

### Member routes

Create a separate member route family under `/member/*`.

Phase 1 only needs the routing and login boundary:

- `/member/login`
- `/member/forgot-password`
- `/member/reset-password/...`
- `/member/two-factor-challenge`
- `/member/dashboard` as the future landing route

The portal itself is a later project, but the route family exists now so the host model is stable.

### Software admin routes

Software admin remains under `/admin/*` on the master host only.

## Auth Surface Model

Phase 1 should keep a single Laravel session guard (`web`) and enforce surfaces at the route/controller layer.

This is preferred over adding multiple guards immediately because:

- all identities already live in one `users` table
- login logging and IP blocking already operate on the existing flow
- two-factor and password reset flows already exist
- a multi-guard split would add session/cookie complexity before it is needed

### Surface matrix

- `software_admin` may authenticate only through the `admin` surface
- `gym_owner` and `gym_trainer` may authenticate only through the `gym` surface
- `member` may authenticate only through the `member` surface

### Auth journey prefixing

Every surface should own its full auth journey, not just its login page.

Required prefixed flows:

- login
- forgot password
- reset password
- two-factor challenge
- logout

This removes ambiguity and prevents Laravel redirects from falling back to root-level auth paths.

### Post-login destinations

- software admin -> existing software admin dashboard on the master host
- gym owner/staff -> `/gym/dashboard`
- member -> `/member/dashboard`

### Legacy root login behavior

After the operator app moves under `/gym/*`:

- tenant-host `/login` returns `404`
- tenant-host `/admin/login` returns `404`
- master-host `/login` returns `404`

## Website Module State Model

The tenant root should render from a small explicit state machine.

### Admin-owned package entitlement

Use package gating for the website module via a new package feature flag:

- `features.website_enabled`

This belongs with other package-level features and is safe to sync from admin-owned package settings.

### Tenant-managed website configuration

Store website configuration under a dedicated tenant-managed namespace inside `gyms.settings`, for example:

- `settings.website.template_key`
- `settings.website.status` with `draft` or `published`
- `settings.website.theme`
- `settings.website.navigation`

Phase 1 should keep this configuration minimal. No template-builder schema is needed yet.

### Root rendering decisions

Order of evaluation:

1. unknown or inactive host -> `404`
2. known tenant on non-canonical host -> redirect to canonical host
3. known tenant without website entitlement -> holding page
4. known tenant with website entitlement but unpublished website -> holding page
5. known tenant with published website -> render tenant website

### Holding page behavior

The fallback holding page is rendered when:

- the gym is active and resolved
- but the website module is unavailable, or
- the website exists only in draft state

Requirements:

- centered gym branding/logo
- high-polish presentation
- styled `Powered by gyms.software` footer
- no login buttons in the root experience

## Public Module Visibility

Public website sections must be gated by both availability and data.

Examples:

- classes pages render only if classes are enabled and relevant class data exists
- memberships/packages pages render only if the website module is enabled and the gym exposes public offerings
- contact/location content renders only if the gym has usable public details

This prevents dead public pages on partially configured tenants.

## Data And Settings Boundaries

### Keep existing member records

Do not create a separate `members` identity store for auth.

Use the existing `users` table with `role = member` as the canonical member identity source.

### Preserve tenant-managed settings during sync

Admin-side sync and provisioning must continue to distinguish:

- admin-owned package entitlement and package-assignment metadata
- tenant-managed settings such as `settings.website.*`

The existing child-node sync pattern that preserves tenant-managed namespaces should be reused here. Package assignment and package-derived entitlement may change from admin-owned flows. Tenant website configuration must not be overwritten by admin-side updates or child-node provision merges.

## Middleware And Controller Responsibilities

The implementation plan should decompose the design into focused units, but the responsibilities are:

- host resolver: resolves request host to master, tenant, or unknown
- host context binder: exposes resolved gym and host metadata to the request lifecycle
- canonical host enforcer: applies `www` normalization and custom-domain precedence
- surface gate: allows or rejects route families based on host kind and path family
- tenant scope: remains responsible for signed-in data isolation, not public root rendering
- auth surface logic: resolves `admin`, `gym`, or `member` login surface and enforces the role matrix

The important constraint is that public rendering and auth entry points must not depend on the signed-in user to decide what a host is allowed to serve.

## Error Handling

Phase 1 should define explicit behaviors instead of redirecting generically.

- unknown host -> `404`
- inactive tenant host -> `404`
- tenant-host `/login` -> `404`
- tenant-host `/admin/login` -> `404`
- master-host `/login` -> `404`
- non-canonical tenant host -> redirect to canonical host
- valid tenant without website entitlement -> holding page
- valid tenant with unpublished website -> holding page

Auth failures continue to use the existing failed-login behavior on valid auth surfaces only.

## Testing Requirements

The implementation must extend the existing feature-test style already used in this repo.

### Host resolution coverage

Add coverage for:

- master host marketing root
- active tenant platform subdomain root
- active tenant custom-domain root
- platform subdomain redirecting to custom domain when custom domain exists
- inactive tenant host returning `404`
- unknown host returning `404`
- holding-page rendering when website is disabled
- holding-page rendering when website is draft/unpublished

### Auth surface coverage

Add coverage for:

- `/admin/login` only on the master host
- `/gym/login` only on canonical tenant hosts
- `/member/login` only on canonical tenant hosts
- tenant-host `/login` returning `404`
- tenant-host `/admin/login` returning `404`
- master-host `/login` returning `404`
- role-to-surface mismatches failing safely

### Redirect behavior

Add coverage for:

- unauthenticated `/gym/*` routes redirecting to `/gym/login`
- unauthenticated `/member/*` routes redirecting to `/member/login`
- software admin routes still redirecting to `/admin/login`

### Settings and sync coverage

Add coverage for:

- package-based website entitlement remaining effective through package assignment and package catalog resolution
- tenant-managed `settings.website.*` surviving child-node provision merges
- tenant-managed `settings.website.*` not being overwritten by admin-side updates

## Delivery Boundary

This spec is complete when the routing foundation is implemented and verified.

Success means:

- active tenant roots no longer bounce to platform marketing
- custom domains are canonical for all tenant traffic
- public tenant pages own the tenant root
- software admin, gym operator, and member auth surfaces are explicitly separated
- tenant fallback behavior is deterministic and safe
- regression coverage protects the new routing model

It does not require the later website builder or member portal features to exist yet.

## Follow-On Specs

Once this sub-project lands, the next two specs should be:

1. tenant website templates and owner-side website configuration
2. member portal and member dashboard functionality under `/member/*`

Those specs can then build on a stable host and route model instead of reopening routing architecture.
