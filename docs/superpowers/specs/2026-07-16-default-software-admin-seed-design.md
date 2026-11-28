# Default Software Administrator Seed Design

## Goal

Change the default seeded software administrator to use the approved credentials and ensure rerunning the seeder removes the legacy `admin@gyms.software` login.

## Account State

The seeded account will have:

- Email: `admin@gymsoftware.pro`
- Password: the user-supplied legacy password, stored only as a secure hash
- Role: `software_admin`
- Active status: active
- Approval status: approved

The plaintext password will remain limited to the seeder input and test assertion; the database will contain only its hash.

## Migration Behavior

`DatabaseSeeder` will look for the legacy `admin@gyms.software` user before seeding the new account.

- If the legacy user exists and the new-email user does not, the legacy row will be updated in place. This removes the old login while preserving the user ID, UUID, and related records.
- If the new-email user already exists, it will be updated with the required seeded-account state. Any separate legacy-email row will be deleted so the old login no longer exists.
- If neither account exists, a new software administrator will be created with the new email.

Rerunning the seeder will be idempotent: it will leave one account at the new email and no account at the legacy email.

## Scope

Only the default software administrator portion of `DatabaseSeeder` and its focused automated coverage will change. The test member seed and other seeders will remain unchanged.

## Verification

A focused feature test will arrange a legacy seeded administrator, run `DatabaseSeeder`, and verify:

- no user remains with `admin@gyms.software`;
- exactly one user exists with `admin@gymsoftware.pro`;
- the new account has role `software_admin`;
- the supplied password matches the stored hash;
- the account is active and approved; and
- migration preserves the legacy user's identity when no new-email account already exists.

The focused test will be run once before implementation to confirm it fails for the expected reason and again after implementation to confirm it passes. The relevant broader test suite will then be run for regression coverage.
