# Deployment Guide

## Production Deployment (NodePanel)

### Prerequisites

1. **Node.js** installed on the production server (for the Vite build)
2. **Supervisor** installed (install via apt on NodePanel hosts) — used for Laravel queue workers (not the kiosk service)
3. If using an external biometric engine, you will need its **Biometric URL** + **API key** (see below)

### Initial Setup (One-time)

#### 1. Configure Environment Variables

Add these to your production `.env` file:

```env
BIOMETRIC_URL=
BIOMETRIC_API_KEY=
BIOMETRIC_TIMEOUT=30

# Match threshold and margin belong to the fingerprint engine, not here. Set
# FINGERPRINT_ENGINE_MATCH_THRESHOLD and FINGERPRINT_ENGINE_MATCH_MARGIN in the
# kiosk service .env instead.

# Soft maintenance mode (custom; separate from Laravel's built-in maintenance mode).
# When true: guests see a 503 maintenance page, while login/password reset, kiosk,
# and payment webhooks continue to work.
MAINTENANCE_MODE=false

# Stripe Connect partner defaults (admin-managed values are persisted in settings
# and synced to nodes; keep env values as bootstrap defaults only).
STRIPE_CONNECT_ENABLED=false
STRIPE_CONNECT_PARTNER_CLIENT_ID=
STRIPE_CONNECT_PARTNER_CLIENT_SECRET=
STRIPE_CONNECT_PARTNER_SCOPE=read_write
STRIPE_CONNECT_AUTHORIZE_BASE_SANDBOX=https://connect.stripe.com/oauth/authorize
STRIPE_CONNECT_AUTHORIZE_BASE_LIVE=https://connect.stripe.com/oauth/authorize
STRIPE_CONNECT_TOKEN_URL_SANDBOX=https://connect.stripe.com/oauth/token
STRIPE_CONNECT_TOKEN_URL_LIVE=https://connect.stripe.com/oauth/token
STRIPE_CONNECT_WEBHOOK_SECRET_SANDBOX=
STRIPE_CONNECT_WEBHOOK_SECRET_LIVE=

# Stripe accounts the platform creates for gyms, as an alternative to the OAuth
# route above where the owner connects an account they already have. Off until
# switched on. The event secret signs the v2 event destination that delivers
# account capability changes to /webhooks/stripe/account-events — a different
# endpoint and a different secret from STRIPE_WEBHOOK_SECRET.
STRIPE_ACCOUNTS_ENABLED=false
STRIPE_ACCOUNTS_EVENT_SECRET=

# The platform's cut of a member payment taken on an account it created. The
# flat part and the cap are in the smallest unit of the charge currency (pence,
# cents). All zero means the platform takes nothing. Never more than half a
# payment, whatever these say.
STRIPE_ACCOUNTS_APPLICATION_FEE_PERCENT=0
STRIPE_ACCOUNTS_APPLICATION_FEE_FIXED_MINOR=0
STRIPE_ACCOUNTS_APPLICATION_FEE_MAX_MINOR=0
```

If config is cached (`php artisan config:cache`), re-cache after changing this value:
```bash
php artisan config:cache
```

Generate a secure API key:
```bash
php artisan tinker
> Illuminate\Support\Str::random(64)
```

#### 2. Deploying kiosk-service (NOT on NodePanel)

`kiosk-service` (the fingerprint engine and the turnstile relay gateway) is designed to run **on-prem / kiosk-side** (typically Windows where the USB scanner and relay board are attached), and should **not** be installed or managed on the NodePanel (Linux) web app host.

See:
- `FINGERPRINT-CLOUDFLARE-TUNNEL.md` (recommended production approach)
- `FINGERPRINT-REMOTE-SETUP.md`


#### 3. Verify Node.js and npm

Ensure Node.js is available:
```bash
node --version  # Node 22+ recommended (Vite 7 requirement)
npm --version
```

### Deployment Workflow

#### NodePanel Git Deployment

NodePanel pulls the configured Git branch before running the site's deploy commands. Configure the deploy commands with owner-neutral entries rather than a repository shell script:

```bash
set -euo pipefail
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
npm ci --no-audit --no-fund
npm run build
php artisan migrate --force
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan queue:restart
```

New nodes launched by the platform receive this deployment hook automatically.

The admin node is the exception: its deploy command is `bash deploy.sh`. NodePanel has already checked the commit out by then and has deleted the deploy key it used, so `deploy.sh` does not fetch or pull when `NODEPANEL_DEPLOY_SHA` is set. It takes the CI-built assets from the `build-assets` branch over HTTPS, which needs no key while the repository is public. If the repository is made private, give the site user its own read-only key first, or every deploy will wait five minutes and then build on the node.

#### Manual Deployment Steps

If you need to deploy manually:

```bash
# Standard Laravel deployment
BRANCH="${DEPLOY_BRANCH:-main}"  # use "master" if your default branch is master
git pull origin "$BRANCH"
composer install --no-dev --optimize-autoloader
npm ci --legacy-peer-deps
npm run build
php artisan migrate --force
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan queue:restart
```

### Verifying Deployment

If your biometric engine is hosted on-prem (recommended), verify that separately per `FINGERPRINT-CLOUDFLARE-TUNNEL.md`.

### Troubleshooting

#### NodePanel deploy / Laravel issues

- Verify the NodePanel git binding's deploy commands contain the owner-neutral commands documented above.
- Confirm Node and npm are available for the deploy user: `node -v`, `npm -v`.
- If the frontend build fails, re-run on the server to see the real error:
  - `npm ci --legacy-peer-deps && npm run build`
- If migrations fail, check Laravel logs: `storage/logs/laravel.log`.

#### Production error: `Table '...support_tickets' doesn't exist`

If you see an error like:

`SQLSTATE[42S02]: Base table or view not found: 1146 Table 'gym_saas.support_tickets' doesn't exist`

Run these commands from app root on production:

```bash
php artisan migrate --force
php artisan tinker --execute="dump(config('database.default')); dump(DB::connection()->getDatabaseName()); dump(Schema::hasTable('support_tickets')); dump(Schema::hasTable('support_ticket_messages'));"
```

Expected final booleans: `true`, `true`.

If they are still `false`, check migration tracking vs real tables:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '%support_ticket%';
SHOW TABLES LIKE 'support_tickets';
SHOW TABLES LIKE 'support_ticket_messages';
```

If migration rows exist but tables are missing, remove only those two migration rows and rerun the targeted migrations:

```bash
php artisan migrate --path=database/migrations/2026_02_21_090000_create_support_tickets_table.php --force
php artisan migrate --path=database/migrations/2026_02_21_090100_create_support_ticket_messages_table.php --force
```

#### Biometric engine issues (on-prem / kiosk-side)

This NodePanel host does **not** run `kiosk-service`. Verify the engine where it runs (kiosk/on-prem machine) using:
- `FINGERPRINT-CLOUDFLARE-TUNNEL.md` (recommended)
- `FINGERPRINT-REMOTE-SETUP.md`

#### Cluster/node runtime mismatch after launch or migration

If node verification reports runtime mismatch (`NODE_ID`, `NODE_ROLE`, or "Current node is not registered in server_nodes"):

```bash
# On each client node (repo root)
bash ./cluster-fix-local-node.sh --dry-run
bash ./cluster-fix-local-node.sh
```

If nodes do not share SSH keys, print manual per-node commands from admin:

```bash
bash ./cluster-fix-node-configs.sh --manual
```

References:
- `node_notes.md`
- `docs/cluster-recovery-runbook.md`


### Rollback

If you need to roll back:

```bash
git checkout <previous-commit>
bash deploy.sh
```

### Security Notes (biometrics)

- Do not expose ports 8765/8766 directly to the public internet.
- Use Cloudflare Tunnel / Access or a VPN for any cross-site connectivity.
- Keep `BIOMETRIC_API_KEY` secret and rotate it if you suspect exposure.

### Support

For issues with:
- **Deployment workflow**: NodePanel Git Deployment or the manual commands above
- **Service logs**: `storage/logs/laravel.log`
- **Biometric engine**: see the fingerprint docs above
