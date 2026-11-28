# Exact Platform Design Parity Research

## Decision 1: Rewrite the existing 003 Spec Kit feature

**Decision**: Keep `specs/003-current-platform-design-parity/` and rewrite it as the exact-redo plan.

**Rationale**: The branch and docs already point to the platform-wide parity effort. A second competing spec would split the source of truth. Rewriting the existing plan makes the prior closure explicitly superseded.

**Alternatives considered**:

- Create `004-exact-design-parity-redo`: rejected because it would leave the corrected requirement separated from the current branch and checklist.
- Continue from completed tasks: rejected because completed checkboxes now represent the wrong acceptance standard.

## Decision 2: Pricing is the first mandatory redo slice

**Decision**: Start implementation with `/pricing`, `/en/pricing`, and `/fr/pricing`.

**Rationale**: Pricing is the known concrete mismatch. The design reference uses static `pr-*` pricing structures, while production uses `pricing-*` Tailwind-style structures, add-on sections, and a different hero. Fixing pricing first validates the new exactness standard.

## Decision 3: Existing screenshots are before evidence

**Decision**: Existing files in `screenshots/design-parity/` are not final evidence. Final exact screenshots go under `screenshots/design-parity/exact/`.

**Rationale**: The previous checklist showed that screenshots can exist while the page still does not match the UI exactly. A separate exact folder makes stale evidence harder to confuse with closure evidence.

## Decision 4: Eliminate ordinary browser-page variants

**Decision**: `Variant accepted with reason` is removed as a closure status for ordinary browser-rendered pages.

**Rationale**: The phrase allowed broad "family" matches to pass. The user now wants exact designs. Browser pages must be `Matched` or remain open.

**Allowed replacement**: `Renderer-constrained match` for email/PDF/receipt/hardware cases only.

## Decision 5: Keep production behavior while matching structure

**Decision**: Exact visual structure wins, but production truth remains intact.

**Rationale**: Static design files often contain demo package names, members, metrics, or tenant copy. Production cannot lie about prices, billing, auth state, legal copy, or hardware state. The implementation maps live data into the exact design structure.

## Decision 6: Private design system remains private

**Decision**: Production recreates the design output and does not import files from `resources/design-system/`.

**Rationale**: The private design system is source material, not a public asset package. Boundary tests remain part of final verification.

## Decision 7: Slice implementation by route family

**Decision**: Implement in small route-family slices with a commit after each verified slice.

**Rationale**: The platform is broad. Small slices keep regressions contained and make screenshots, tests, and checklist evidence easier to review.
