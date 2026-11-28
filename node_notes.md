# Node Notes (Admin + Client)

This document describes strict node behavior for this project: node identity, node-to-node auth, and required environment/runtime settings.

## 1) Node architecture

### Admin node (`NODE_ROLE=admin`)
- Control plane responsibilities:
  - owns the `server_nodes` registry
  - validates signed internal API requests
  - receives client heartbeats
  - orchestrates tenant provisioning/migration
- May host local tenants when `CLUSTER_ADMIN_HOSTS_TENANTS=true`.

### Client node (`NODE_ROLE=client`)
- Tenant-serving responsibilities:
  - serves gym-facing routes (dashboard, classes, kiosk, API, etc.)
  - sends heartbeats to the admin node
  - calls admin internal APIs for auth/config/orchestration
  - executes migration/provision operations initiated by admin workflows

## 2) Strict node routing policy (no node fallbacks)

- Source of truth for node URL/token identity is the server registry (`server_nodes`) plus runtime node UUID settings (`cluster.node_id`, `cluster.admin_node_uuid`).
- Node selection must not silently fall back to another node, `APP_URL`, or guessed hostnames.
- If the required node registry metadata is missing or invalid, the request/operation must fail with a clear error.
- `CLUSTER_ADMIN_URL` is bootstrap compatibility input only. It must not be treated as authoritative node-routing truth once registry/runtime state is available.

## 3) Internal auth between nodes

Internal routes live under `routes/internal.php` (`/api/internal/*`) and use HMAC signature middleware.

Each internal request includes:
- `X-Cluster-Node-Id`
- `X-Cluster-Timestamp`
- `X-Cluster-Nonce`
- `X-Cluster-Signature`

### Required mapping rules

1. Client `NODE_ID` must match the client node UUID in `server_nodes`.
2. Client `CLUSTER_API_TOKEN` must match that node's token record on admin.
3. Client `CLUSTER_ADMIN_URL` must point to the admin node host used for control-plane calls.

If any rule fails, internal requests are rejected.

## 4) Required env variables by node role

Use the role templates shipped in this repo:
- `.env.master.example` (admin template name kept for compatibility)
- `.env.slave.example` (client template name kept for compatibility)

### Admin required core
- `NODE_ROLE=admin`
- `NODE_ID=<admin node uuid>`
- `APP_URL=<admin public url>`
- `CLUSTER_ADMIN_URL=<same admin public url>`
- DB/Redis/session/queue basics
- `CLUSTER_HEARTBEAT_STALE_AFTER` (default `135`)
- `CLUSTER_HEARTBEAT_ALERT_ENABLED` (default `true`)
- `CLUSTER_HEARTBEAT_ALERT_INTERVAL` (default `300`)
- `CLUSTER_HEARTBEAT_ALERT_RECIPIENTS` (optional CSV)

### Client required core
- `NODE_ROLE=client`
- `NODE_ID=<client node uuid from admin registry>`
- `CLUSTER_ADMIN_URL=<admin public url>`
- `CLUSTER_API_TOKEN=<this client node token from admin registry>`
- DB/Redis/session/queue basics
- Recommended: `CLUSTER_HEARTBEAT_INTERVAL`, `CLUSTER_AUTH_CACHE_TTL`
- Recommended: `CLUSTER_HEARTBEAT_STALE_AFTER` aligned with admin

### Login surfaces (strict)
- `/admin/login` is software-admin only.
- `/login` is gym-owner/staff/member.
- Cross-node auth must respect the owning node and must not reroute to unrelated nodes.

## 5) Setup flow (admin first, then client)

### Step A: Admin setup
1. Copy `.env.master.example` to `.env`.
2. Fill required app/DB/cluster values.
3. Run:
   - `php artisan key:generate`
   - `php artisan config:clear`
   - `php artisan migrate`

### Step B: Register client node in admin
1. Create/register a server node in the admin UI.
2. Record:
   - node UUID
   - node API token

### Step C: Client setup
1. Copy `.env.slave.example` to `.env`.
2. Set:
   - `NODE_ID=<server node uuid>`
   - `CLUSTER_API_TOKEN=<server node token>`
   - `CLUSTER_ADMIN_URL=<admin app url>`
3. Run:
   - `php artisan key:generate`
   - `php artisan config:clear`
   - `php artisan migrate`

### Step D: Verify connectivity
1. On client:
   - `php artisan cluster:heartbeat`
2. Expected:
   - `Heartbeat sent successfully.`
3. Ensure scheduler runs every minute on every node:
   - `php artisan schedule:run`
4. On admin:
   - `php artisan cluster:monitor-heartbeats`
   - `php artisan cluster:diagnose-node <server_node_id>`

## 6) Fingerprint service URLs (not cluster node routing)

Two separate integrations exist:

### A) Server-side biometric engine API (HTTP)
Used by `BiometricService` for enroll/verify/identify.
- `BIOMETRIC_URL`
- `BIOMETRIC_API_KEY`
- `BIOMETRIC_TIMEOUT`
- `BIOMETRIC_MATCH_THRESHOLD`
- `BIOMETRIC_MATCH_MARGIN`

### B) Browser websocket bridge (scanner capture)
Used by kiosk frontend for local scanner transport.
- `KIOSK_FINGERPRINT_WS_URL` (for example `ws://127.0.0.1:8765`)
- `KIOSK_USE_REMOTE_BRIDGE`

`KIOSK_FINGERPRINT_WS_URL` is not `BIOMETRIC_URL`.

## 7) Quick troubleshooting

### `Unknown cluster node` on admin
- `NODE_ID` does not match any registered node UUID.

### `Invalid cluster signature` / 403
- `CLUSTER_API_TOKEN` mismatch for that node.

### Heartbeat cannot reach admin
- wrong `CLUSTER_ADMIN_URL`, DNS, network, or firewall issue.

### Node routing/integrations fail after migration
- verify gym assignment points to the intended node
- verify `server_nodes.url` for that node is correct
- verify Cloudflare origin/hostname records are updated for that node
- do not rely on fallback hosts; fix the authoritative node record

## 8) Keep node config clean

- Keep role-specific env values only.
- Keep node identity explicit (`NODE_ID`, `CLUSTER_ADMIN_URL`, node token on clients).
- Treat missing registry/runtime node metadata as an error to fix, not a signal to guess another node.

## 9) Repair scripts (repo root)

Use these scripts after node launch/migration if verify diagnostics report runtime registry mismatch, missing node role, or missing gym-node assignment rows.

### A) Client-local repair (recommended first)

Run on each client node shell, from the app repo root:

```bash
bash ./cluster-fix-local-node.sh --dry-run
bash ./cluster-fix-local-node.sh
```

What it does:
- runs `cluster:sync-runtime-registry`
- shows runtime context
- repairs local gym assignment rows (`server_node_id`, `pending_server_node_id`) to the current node
- clears Laravel caches

It does not overwrite app code files.

### B) Admin-driven repair fan-out

Run on admin repo root:

```bash
bash ./cluster-fix-node-configs.sh --dry-run
bash ./cluster-fix-node-configs.sh --manual
```

- `--manual` prints exact per-node commands to run when nodes do not share SSH keys.
- SSH mode requires bootstrap SSH username/private key in cluster launch settings.

### C) Post-repair verification

Run on admin:

```bash
php artisan cluster:diagnose-node <node-uuid> --json
php artisan cluster:show-runtime-context --json
```

Expected:
- node role/ID match
- no "Current node is not registered in server_nodes" failures
- gyms assigned to the correct `server_node_id`

## 10) Engineering guardrails for new work

When adding any node-aware feature:
- Use `server_nodes` + runtime node UUID settings as the only routing truth.
- Do not add fallback node host/token resolution (no APP_URL/admin URL guessing).
- Fail fast on node assignment mismatches (`gym.server_node_id` vs current node).
- For client-node platform config (for example GoCardless partner config), treat admin-synced settings as canonical and queue/retry sync jobs when admin is unavailable.
- For gym payment connections (for example GoCardless), use OAuth connection rows as the only source of truth. Do not read legacy per-gym raw token fields.
- For Stripe Connect gym payment routing, use `gym_payment_connections` (`provider='stripe'`) and `provider_account_id` as the only source of truth.
- Platform Stripe Connect partner settings are admin-owned and synced to client nodes (`/api/internal/config/stripe-connect/sync`); do not hard-code node-specific partner credentials.
- If admin is unavailable, queue and surface the pending state; do not silently use stale local values.
