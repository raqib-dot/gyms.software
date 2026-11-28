# Cluster Recovery Runbook (Manual Promote)

## Scope
- Active-standby admin control-plane recovery
- Backup-based metadata restore
- Manual promotion to avoid split-brain

## Preconditions
- Same codebase deployed on replacement node
- Database backups available
- Latest cluster registry backup file available (`cluster:backup-registry`)

## Recovery Steps
1. Provision replacement server with application dependencies.
2. Restore latest database backup to replacement environment.
3. Import cluster registry metadata:
   - Dry run: `php artisan cluster:restore-registry --path=/path/to/backup --dry-run`
   - Apply: `php artisan cluster:restore-registry --path=/path/to/backup`
4. Promote replacement node as admin:
   - `php artisan cluster:promote-admin --node-uuid=<uuid> --admin-url=https://admin-host`
5. Rotate client node API tokens:
   - `php artisan cluster:promote-admin --node-uuid=<uuid> --admin-url=https://admin-host --rotate-tokens`
   - Redistribute each token to corresponding node securely.
6. Repoint admin DNS hostname to replacement node.
7. Run smoke checks:
   - `php artisan cluster:show-runtime-context`
   - `php artisan cluster:diagnose-node <node-uuid> --json`
8. Repair any runtime-registry or gym-assignment drift:
   - On each client node: `bash ./cluster-fix-local-node.sh --dry-run` then `bash ./cluster-fix-local-node.sh`
   - From admin (manual fan-out output): `bash ./cluster-fix-node-configs.sh --manual`
9. Re-run diagnostics for every client node:
   - `php artisan cluster:diagnose-node <node-uuid> --json`
10. Announce control-plane recovery completion.

## Notes
- Tenant authentication is node-local in `cluster.auth_strategy=local`; tenant login should remain available during admin outages.
- Do not automate promotion without quorum/fencing controls.
- Strict-node policy is intentional: missing/mismatched node metadata must fail with clear errors rather than falling back to admin/master routing.
