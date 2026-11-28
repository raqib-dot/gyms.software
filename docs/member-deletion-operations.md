# Member deletion: operations runbook

## What a delete does

Deleting a member, from the gym's screens or from Software Admin → Users, goes through
`MemberDeletionService`:

1. Their GoCardless or Stripe subscription is cancelled at the provider. If that fails, nothing is
   deleted and the screen says why.
2. Their memberships and their account are soft-deleted.
3. Their places on upcoming classes are given back, and the next person on each waitlist moves up.
   This runs after the delete is saved. A place that cannot be given back is logged
   (`Could not give back a class place when deleting a member`) and staff cancel it on the roster.

Restoring the account from Software Admin brings back the account only. Memberships stay deleted
and a cancelled Direct Debit or card subscription cannot be restarted, so staff add a new
membership.

## What a purge does

Database cleanup (gym Settings), Software Admin → Users → purge soft-deleted, and Admin Settings →
PURGE all remove deleted members the same way (`DatabaseCleanupService::purgeUsers`):

- their profile photo, avatar and ID, waiver and medical documents are deleted from disk;
- their check-in photos are deleted, except photos from a failed PIN or fingerprint attempt. Those
  may show someone else trying the member's PIN, so they are kept and only unlinked from the member;
- audit rows about them stay, without the copies of their details.

A file is only deleted when it is where the app writes that kind of file: `member-photos/` (a gym
folder inside it must be the member's own gym), `avatars/`, `user-documents/`, and
`gyms/{gym id}/check-in-captures/` or `webcam-captures/{gym id}/` for the capture's gym. A photo path from a CSV import
that points anywhere else is ignored, and so is a file another member still points at.

A deleted class type that still has sessions, past or future, is never purged, because purging it
would delete those sessions and the bookings and attendance on them.

## After deploying the Software Admin delete fix (September 2026)

Before this fix, deleting a member from Software Admin → Users removed the account only. Their
memberships kept renewing and their Direct Debit or card subscription kept collecting. Those
members are still being charged until this is run. Do it on every production node, the admin node
included:

1. List who is affected. This changes nothing:

   ```
   php artisan members:stop-billing-for-deleted
   ```

2. Check the list. A member deleted on purpose before a restore or a CSV re-import would come back
   with no membership and no subscription. If the list has anyone like that, do not run `--apply`
   for everyone: run it once per member to stop, with `--user={user id}`.
3. Otherwise stop them all:

   ```
   php artisan members:stop-billing-for-deleted --apply
   ```

   For anyone it could not stop, the gym cancels the subscription in their GoCardless or Stripe
   account, then run `php artisan members:mark-billing-stopped {user id}` and step 3 again.
4. Files left by earlier purges. List them, check, then delete:

   ```
   php artisan members:delete-leftover-files -v
   php artisan members:delete-leftover-files --apply
   ```

5. Old audit rows. The migration takes fingerprint templates, password hashes and unchanged
   personal details out of rows already written. It works for up to two minutes during the deploy,
   then queues `RepairAuditLogSecretsJob` for the rest. Check the log for
   `Finished taking member secrets out of old audit rows.` If the queue is not running, finish it
   by hand from the id the log gives:

   ```
   php artisan audit:hide-member-secrets --after-id={id}
   ```

   To see how many rows it has to look at on a node, before deploying:

   ```sql
   select count(*) from audit_logs
   where auditable_type in ('App\\Models\\User', 'App\\Models\\ServerNode', 'App\\Models\\Pass',
                            'App\\Models\\Incident', 'App\\Models\\MembershipPlan')
     and event in ('created', 'updated', 'deleted');
   ```

Gyms on their own database (multi_db) are only partly covered by the repairs above: their audit
rows lose secrets, but rows about members purged before this fix keep their other details, and
class places held by members deleted before this fix are not given back.
