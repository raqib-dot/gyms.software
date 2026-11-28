# Master-Node Gym Login Resume Design

**Problem**

Gym owners who start self-signup on the master host can get stranded after email verification if they leave before choosing a package. The old root `/login` fallback is gone, `/admin/login` is reserved for software admins, and `/gym/login` currently requires a tenant host.

**Approved Outcome**

- `https://gyms.software/gym/login` becomes a master-host gym-owner auth entrypoint.
- Pre-onboarding gym owners who have not yet been assigned a hosting node resume the registration flow on the master host.
- Provisioned gym owners who authenticate on the master host see a branded handoff page with their tenant URL and are told to use that URL for future sign-in.
- No other master-host `/gym/*` pages become available through this change.
- Tenant-host `/gym/login` behavior stays intact.
- Password recovery links stay on the `gym` surface and route users back to `/gym/login` instead of the dead root `/login`.

**Behavior Rules**

1. Master-host `/gym/login`
   - Renders on the master host.
   - Accepts gym-owner authentication only.
   - Does not open the rest of the gym app on the master host.

2. Interrupted self-signup owner
   - Must be a `gym_owner`.
   - Must be `pre_onboarding`.
   - Must have verified the registration email.
   - Must not have completed onboarding checkout.
   - Gym must still have `server_node_id = null`.
   - After login, resume at the current onboarding stage, with package selection as the default resume point for this flow.

3. Provisioned gym owner on master-host `/gym/login`
   - Authenticate successfully.
   - Show a dedicated handoff page on the master host.
   - Present the owner’s gym URL from `regionalServerUrl()`.
   - Use modern branded UI, clear messaging, and a strong CTA to open the tenant URL.

4. Tenant-host behavior
   - Existing tenant-host gym-owner and staff login behavior remains unchanged.

5. Recovery flow
   - `Forgot password?` from gym login uses a `surface=gym` hint.
   - Forgot-password, expired-link, and reset success flows route back to `/gym/login` when that surface is active.

**Implementation Notes**

- Route gating must allow `/gym/login` on both master and tenant hosts without opening other master-host `/gym/*` pages.
- The login controller should distinguish:
  - master-host gym-owner resume
  - master-host provisioned owner handoff
  - existing tenant-host gym/member/admin flows
- WebAuthn should follow the same master-host owner policy to avoid behavior drift.

**Testing**

- Master-host `/gym/login` renders.
- Interrupted pre-onboarding owner can log in on the master host and is redirected to package selection.
- Provisioned owner logging in on the master host is redirected to the new handoff page.
- Non-owner gym users remain blocked from master-host `/gym/login`.
- Gym-surface forgot/reset links point back to `/gym/login`.
