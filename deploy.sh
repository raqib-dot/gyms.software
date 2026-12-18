#!/bin/bash
set -euo pipefail

# =============================================================================
# Deployment script for Gyms Software Main & Client Nodes — NodePanel Deployment
# v1.0 03/03/26 - Initial deployment (RunCloud)
# v1.0 04/03/26 - Add heartbeat
# v2.0 23/07/26 - Ported to NodePanel: dynamic site-user ownership, PHP on PATH
#
# Run as: the site's system user. NodePanel mints one per site (lowercase
# alphanumeric, derived from the site name), so this script never hardcodes a
# username — it chowns to whoever is running it. That keeps it correct on
# NodePanel and still works if run as `runcloud` on a legacy RunCloud node.
# =============================================================================

MIN_REQUIRED_PHP_VERSION="8.5"
TARGET_NODE_VERSION="${DEPLOY_NODE_VERSION:-24.18.0}"
TARGET_NPM_VERSION="${DEPLOY_NPM_VERSION:-11.16.0}"
NVM_INSTALL_VERSION="v0.40.1"

# Owner used for every chown below. Derived from the running user so the site's
# NodePanel system account owns storage, built assets and .env after deploy.
DEPLOY_USER="$(id -un)"
DEPLOY_GROUP="$(id -gn)"

read_env_value() {
  local key="$1"
  if [ ! -f ".env" ]; then
    return 0
  fi

  local raw
  raw="$(sed -n "s/^${key}=//p" .env | head -n1 || true)"
  raw="${raw%\"}"
  raw="${raw#\"}"
  raw="${raw%\'}"
  raw="${raw#\'}"
  printf '%s' "${raw}"
}

normalize_php_version_token() {
  local token
  token="$(echo "${1:-}" | tr '[:upper:]' '[:lower:]' | tr -cd 'a-z0-9')"

  if [[ "${token}" =~ php([0-9])([0-9]) ]]; then
    printf 'php%s%s' "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}"
    return 0
  fi

  if [[ "${token}" =~ ^([0-9])([0-9])$ ]]; then
    printf 'php%s%s' "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}"
    return 0
  fi

  printf ''
}

php_version_for_binary() {
  local bin="$1"
  "${bin}" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true
}

version_gte() {
  local current="$1"
  local required="$2"
  [ "$(printf '%s\n%s\n' "${required}" "${current}" | sort -V | head -n1)" = "${required}" ]
}

# Ask PHP directly whether an extension is loaded. extension_loaded() is the
# canonical, case-insensitive check and — unlike `php -m | grep -q` — runs no
# pipeline, so it can't be poisoned by SIGPIPE under `set -o pipefail`, which
# was reporting present extensions (curl, dom) as missing.
has_php_extension_for_bin() {
  local bin="$1"
  local ext="$2"
  "${bin}" -r "exit(extension_loaded('${ext}') ? 0 : 1);" >/dev/null 2>&1
}

has_php_extension() {
  has_php_extension_for_bin "${PHP_BIN}" "$1"
}

ensure_php_extension() {
  local ext="$1"
  local pkg_suffix="$2"

  if has_php_extension "${ext}"; then
    return 0
  fi

  if ! command -v apt-get >/dev/null 2>&1; then
    return 1
  fi

  local php_series php_compact
  php_series="$("${PHP_BIN}" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
  php_compact="${php_series//./}"

  local -a apt_prefix=()
  if [ "$(id -u)" -eq 0 ]; then
    apt_prefix=()
  elif command -v sudo >/dev/null 2>&1 && sudo -n true >/dev/null 2>&1; then
    apt_prefix=(sudo -n)
  else
    return 1
  fi

  "${apt_prefix[@]}" apt-get update -y >/dev/null 2>&1 || true

  local -a candidates=()
  if [ -n "${php_series}" ]; then
    candidates+=("php${php_series}-${pkg_suffix}")
  fi
  if [ -n "${php_compact}" ]; then
    candidates+=("php${php_compact}-${pkg_suffix}")
  fi
  candidates+=("php-${pkg_suffix}")

  local pkg
  for pkg in "${candidates[@]}"; do
    "${apt_prefix[@]}" apt-get install -y --no-install-recommends "${pkg}" >/dev/null 2>&1 || true
  done

  if command -v phpenmod >/dev/null 2>&1; then
    if [ -n "${php_series}" ]; then
      phpenmod -v "${php_series}" curl dom xml >/dev/null 2>&1 || true
    fi
    phpenmod curl dom xml >/dev/null 2>&1 || true
  fi

  has_php_extension "${ext}"
}

ensure_node_runtime() {
  export NVM_DIR="${NVM_DIR:-$HOME/.nvm}"

  if [ ! -s "${NVM_DIR}/nvm.sh" ]; then
    if ! command -v curl >/dev/null 2>&1; then
      echo "CRITICAL: curl is required to install nvm."
      exit 1
    fi

    echo "Installing nvm ${NVM_INSTALL_VERSION}..."
    curl -fsSL "https://raw.githubusercontent.com/nvm-sh/nvm/${NVM_INSTALL_VERSION}/install.sh" | bash
  fi

  # shellcheck disable=SC1090
  . "${NVM_DIR}/nvm.sh"

  echo "Ensuring Node ${TARGET_NODE_VERSION} via nvm..."
  nvm install "${TARGET_NODE_VERSION}" >/dev/null
  nvm use "${TARGET_NODE_VERSION}" >/dev/null
  nvm alias default "${TARGET_NODE_VERSION}" >/dev/null 2>&1 || true

  if ! command -v npm >/dev/null 2>&1; then
    echo "CRITICAL: npm is missing after nvm Node install."
    exit 1
  fi

  local current_npm
  current_npm="$(npm -v 2>/dev/null || true)"
  if [ "${current_npm}" != "${TARGET_NPM_VERSION}" ]; then
    echo "Updating npm to ${TARGET_NPM_VERSION}..."
    npm install -g "npm@${TARGET_NPM_VERSION}" >/dev/null
  fi

  local resolved_node resolved_npm
  resolved_node="$(node -v 2>/dev/null || true)"
  resolved_npm="$(npm -v 2>/dev/null || true)"

  if [ "${resolved_node}" != "v${TARGET_NODE_VERSION}" ]; then
    echo "CRITICAL: Expected Node v${TARGET_NODE_VERSION}, found ${resolved_node:-missing}."
    exit 1
  fi

  if [ "${resolved_npm}" != "${TARGET_NPM_VERSION}" ]; then
    echo "CRITICAL: Expected npm ${TARGET_NPM_VERSION}, found ${resolved_npm:-missing}."
    exit 1
  fi
}

select_php_binary() {
  local preferred_token="$1"
  local -a candidates=()
  local first_compatible=""

  if [ -n "${preferred_token}" ]; then
    local normalized
    normalized="$(normalize_php_version_token "${preferred_token}")"
    if [ -n "${normalized}" ]; then
      local major_minor="${normalized#php}"
      local major="${major_minor:0:1}"
      local minor="${major_minor:1:1}"
      candidates+=("php${major}.${minor}")
    fi
  fi

  # NodePanel installs PHP via apt (Sury) — versioned binaries land on PATH as
  # php8.5 / php8.4 / php8.3 / php8.2 in /usr/bin, with `php` as the alternatives
  # default. Newest first; fall back to the unqualified `php`.
  candidates+=("php8.5" "php8.4" "php8.3" "php8.2" "php")

  local seen="|"
  for candidate in "${candidates[@]}"; do
    if [[ "${seen}" == *"|${candidate}|"* ]]; then
      continue
    fi
    seen="${seen}${candidate}|"

    if ! command -v "${candidate}" >/dev/null 2>&1; then
      continue
    fi

    local detected_version
    detected_version="$(php_version_for_binary "${candidate}")"
    if [ -z "${detected_version}" ]; then
      continue
    fi

    if version_gte "${detected_version}" "${MIN_REQUIRED_PHP_VERSION}"; then
      if [ -z "${first_compatible}" ]; then
        first_compatible="${candidate}"
      fi

      if has_php_extension_for_bin "${candidate}" "curl" && has_php_extension_for_bin "${candidate}" "dom"; then
        printf '%s' "${candidate}"
        return 0
      fi
    fi
  done

  printf '%s' "${first_compatible}"
}

if [ ! -f ".env" ]; then
  echo "CRITICAL: .env file is missing! Deployment aborted."
  exit 1
fi
if [ ! -r ".env" ]; then
  echo "CRITICAL: .env is not readable by $(whoami). Fix ownership (${DEPLOY_USER}:${DEPLOY_GROUP}) and permissions (640)."
  exit 1
fi

if command -v flock >/dev/null 2>&1; then
  DEPLOY_LOCK_FILE=".nodepanel-deploy.lock"
  exec 9>"${DEPLOY_LOCK_FILE}"

  if ! flock -n 9; then
    echo "CRITICAL: Another deployment is already running. Wait for it to finish before retrying."
    exit 1
  fi
fi

# PHP version override: DEPLOY_PHP_VERSION env wins; otherwise read a PHP_VERSION
# key from .env, falling back to the legacy RUN_CLOUD_PHP_VERSION key.
PREFERRED_PHP_TOKEN="${DEPLOY_PHP_VERSION:-}"
if [ -z "${PREFERRED_PHP_TOKEN}" ]; then
  PREFERRED_PHP_TOKEN="$(read_env_value "PHP_VERSION")"
fi
if [ -z "${PREFERRED_PHP_TOKEN}" ]; then
  PREFERRED_PHP_TOKEN="$(read_env_value "RUN_CLOUD_PHP_VERSION")"
fi

PHP_BIN="$(select_php_binary "${PREFERRED_PHP_TOKEN}")"
if [ -z "${PHP_BIN}" ]; then
  echo "CRITICAL: No compatible PHP CLI found (required >= ${MIN_REQUIRED_PHP_VERSION})."
  echo "Detected default PHP: $(php -v 2>/dev/null | head -n1 || echo 'not available')"
  exit 1
fi

PHP_VER="$("${PHP_BIN}" -r 'echo PHP_VERSION;')"
echo "Using PHP binary: ${PHP_BIN} (PHP ${PHP_VER})"

if ! ensure_php_extension "curl" "curl"; then
  echo "CRITICAL: Required PHP extension ext-curl is missing for ${PHP_BIN}."
  echo "Loaded modules:"
  "${PHP_BIN}" -m 2>/dev/null || true
  exit 1
fi

if ! ensure_php_extension "dom" "xml"; then
  echo "CRITICAL: Required PHP extension ext-dom is missing for ${PHP_BIN}."
  echo "Loaded modules:"
  "${PHP_BIN}" -m 2>/dev/null || true
  exit 1
fi

if ! command -v composer >/dev/null 2>&1; then
  echo "CRITICAL: composer is not installed on this server."
  exit 1
fi

# NodePanel checks out the commit it is deploying before it runs this script, and
# names it in NODEPANEL_DEPLOY_SHA. It fetches with a deploy key it deletes again
# straight afterwards, so origin cannot be reached over SSH from here: on
# 2026-11-28 the fetch below failed with "Permission denied (publickey)", with
# the new code already live on the old assets. There is nothing left to fetch in
# that case, so only run by hand does this script fetch and pull for itself.
PANEL_SHA="${NODEPANEL_DEPLOY_SHA:-}"

if [ -n "${PANEL_SHA}" ]; then
  CHECKED_OUT_SHA="$(git rev-parse HEAD)"
  if [ "${CHECKED_OUT_SHA}" != "${PANEL_SHA}" ]; then
    echo "CRITICAL: NodePanel is deploying ${PANEL_SHA} but ${CHECKED_OUT_SHA} is checked out. Deployment aborted."
    exit 1
  fi

  TARGET_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
  echo "Deploying branch: ${TARGET_BRANCH} (${PANEL_SHA}, checked out by NodePanel)"
else
  echo "Fetching latest code..."
  git fetch origin --prune --tags

  # Determine target branch
  if [ -n "${DEPLOY_BRANCH:-}" ]; then
    TARGET_BRANCH="$DEPLOY_BRANCH"
  else
    REMOTE_HEAD="$(git symbolic-ref --quiet --short refs/remotes/origin/HEAD 2>/dev/null || true)"
    TARGET_BRANCH="${REMOTE_HEAD#origin/}"
  fi

  if [ -z "${TARGET_BRANCH:-}" ]; then
    if git show-ref --verify --quiet refs/remotes/origin/main; then
      TARGET_BRANCH="main"
    elif git show-ref --verify --quiet refs/remotes/origin/master; then
      TARGET_BRANCH="master"
    else
      echo "CRITICAL: Could not determine deployment branch. Set DEPLOY_BRANCH explicitly."
      exit 1
    fi
  fi

  echo "Deploying branch: ${TARGET_BRANCH}"

  CURRENT_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
  if [ "${CURRENT_BRANCH}" != "${TARGET_BRANCH}" ]; then
    echo "Switching local branch from ${CURRENT_BRANCH} to ${TARGET_BRANCH}..."
    if git show-ref --verify --quiet "refs/heads/${TARGET_BRANCH}"; then
      git checkout "${TARGET_BRANCH}"
    else
      git checkout -b "${TARGET_BRANCH}" "origin/${TARGET_BRANCH}"
    fi
  fi
fi

# Safety check: prevent deploying over uncommitted changes
if ! git diff --quiet || ! git diff --cached --quiet; then
  echo "CRITICAL: Working tree has local tracked changes. Deployment aborted to avoid data loss."
  git status --short
  exit 1
fi

if [ -z "${PANEL_SHA}" ]; then
  echo "Pulling latest commits (fast-forward only)..."
  git pull --ff-only origin "${TARGET_BRANCH}"
fi

echo "Installing Composer dependencies (production)..."
"${PHP_BIN}" "$(command -v composer)" install --no-interaction --prefer-dist --optimize-autoloader --no-dev --no-progress

# Migrate before the asset step, not after it. The new code is live from the
# checkout (NodePanel's, or the pull above), so it serves requests for as long as
# the assets take. With the migrations after that step, an asset build that died
# left the new code on the old schema: on 2026-10-01 push 099a4a0b had a new
# route returning 500 on a missing table until deploy.sh was re-run by hand.
# New code with the previous assets is the smaller problem, and it happens
# during the asset step whichever order these run in.
echo "Running migrations..."
"${PHP_BIN}" artisan migrate --force --no-interaction

# The line above only migrates this node's own database. Gyms running their own
# database migrate from database/migrations/tenant, and without this they keep
# the schema they were provisioned with while the code moves on without them.
# A node that is not multi-db prints one line and exits.
echo "Running tenant migrations..."
"${PHP_BIN}" artisan tenant:migrate --no-interaction

echo "Verifying critical schema..."
"${PHP_BIN}" <<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$missing = [];
foreach ([
    'support_tickets',
    'support_ticket_messages',
    'gym_payment_connections',
    'member_billing_profiles',
    'billing_intents',
] as $table) {
    if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
        $missing[] = $table;
    }
}

if ($missing !== []) {
    fwrite(STDERR, 'CRITICAL: Missing required tables after migration: '.implode(', ', $missing).PHP_EOL);
    exit(1);
}

echo "Critical schema verification passed.".PHP_EOL;
PHP

# These assets are identical on every node, so CI builds them once and publishes
# them to the build-assets branch. Taking them from there means this box never
# runs vite — which is where three outages came from. Matching on the commit SHA
# keeps a node from ever serving assets built from different code, and anything
# missing or mismatched still falls through to building here.
#
# CI publishes about 1.5-2 minutes after a push, and NodePanel starts this script
# within seconds of it, so the assets are often still on their way. Wait for
# them before building: on 2026-10-01 the fallback build ran about 90 seconds
# before CI published and was killed on this 950 MB node.
# DEPLOY_CI_ASSETS_WAIT_SECONDS=0 turns the wait off.
HEAD_SHA="$(git rev-parse HEAD)"
ASSETS_FROM_CI=0
rm -rf public/build.new

CI_ASSETS_WAIT_SECONDS="${DEPLOY_CI_ASSETS_WAIT_SECONDS:-300}"
if ! [[ "${CI_ASSETS_WAIT_SECONDS}" =~ ^[0-9]+$ ]]; then
  echo "WARNING: DEPLOY_CI_ASSETS_WAIT_SECONDS must be a whole number of seconds; using 300."
  CI_ASSETS_WAIT_SECONDS=300
fi
CI_ASSETS_POLL_SECONDS=15
CI_ASSETS_COMMIT=""
ci_assets_branch_seen=0
ci_assets_wait_started="${SECONDS}"

# Under NodePanel there is no SSH key here (see PANEL_SHA above), so ask GitHub
# over HTTPS first, which needs none while the repository is public. If it is
# ever made private this falls back to origin, and the site user then needs a
# read-only key of its own or every deploy waits and builds on the node.
CI_ASSETS_HTTPS_URL=""
if [[ "$(git remote get-url origin 2>/dev/null || true)" =~ ^(ssh://)?git@github\.com[:/](.+)$ ]]; then
  CI_ASSETS_HTTPS_URL="https://github.com/${BASH_REMATCH[2]}"
fi

fetch_ci_assets() {
  if [ -n "${CI_ASSETS_HTTPS_URL}" ] \
    && GIT_TERMINAL_PROMPT=0 git fetch --quiet --depth 1 "${CI_ASSETS_HTTPS_URL}" build-assets 2>/dev/null; then
    return 0
  fi

  git fetch --quiet --depth 1 origin build-assets
}

while :; do
  ci_assets_fetched=0
  ci_assets_subject=""
  if fetch_ci_assets; then
    ci_assets_fetched=1
    ci_assets_branch_seen=1
    ci_assets_subject="$(git log -1 --format=%s FETCH_HEAD 2>/dev/null || true)"
    if [[ "${ci_assets_subject}" == *"${HEAD_SHA}"* ]]; then
      CI_ASSETS_COMMIT="$(git rev-parse FETCH_HEAD)"
      break
    fi
  fi

  ci_assets_waited=$(( SECONDS - ci_assets_wait_started ))
  ci_assets_remaining=$(( CI_ASSETS_WAIT_SECONDS - ci_assets_waited ))
  if [ "${ci_assets_remaining}" -le 0 ]; then
    break
  fi

  ci_assets_sleep=$(( ci_assets_remaining < CI_ASSETS_POLL_SECONDS ? ci_assets_remaining : CI_ASSETS_POLL_SECONDS ))
  if [ "${ci_assets_fetched}" -eq 1 ]; then
    echo "Waiting for CI assets for ${HEAD_SHA}; build-assets has \"${ci_assets_subject}\". Checking again in ${ci_assets_sleep}s (${ci_assets_waited}s of ${CI_ASSETS_WAIT_SECONDS}s)."
  else
    echo "Waiting for CI assets for ${HEAD_SHA}; could not fetch build-assets. Trying again in ${ci_assets_sleep}s (${ci_assets_waited}s of ${CI_ASSETS_WAIT_SECONDS}s)."
  fi
  sleep "${ci_assets_sleep}"
done

ci_assets_waited=$(( SECONDS - ci_assets_wait_started ))
if [ -n "${CI_ASSETS_COMMIT}" ]; then
  mkdir -p public/build.new
  if git archive "${CI_ASSETS_COMMIT}" build 2>/dev/null | tar -x --strip-components=1 -C public/build.new 2>/dev/null \
    && [ -f public/build.new/manifest.json ]; then
    ASSETS_FROM_CI=1
    echo "Using assets built in CI for ${HEAD_SHA} after ${ci_assets_waited}s (no build needed here)."
  else
    echo "CI assets for ${HEAD_SHA} could not be unpacked; building here instead."
    rm -rf public/build.new
  fi
elif [ "${ci_assets_branch_seen}" -eq 1 ]; then
  echo "CI has not published assets for ${HEAD_SHA} after ${ci_assets_waited}s; building here instead."
else
  echo "No build-assets branch available after ${ci_assets_waited}s; building here instead."
fi

if [ "${ASSETS_FROM_CI}" -eq 0 ]; then

# Node and npm are only needed when no matching prebuilt assets are available.
ensure_node_runtime
echo "Node version: $(node -v 2>/dev/null || echo 'not installed')"
echo "NPM version: $(npm -v 2>/dev/null || echo 'not installed')"

echo "Installing NPM dependencies (clean install)..."
# npm ci removes an existing node_modules directory itself.
npm ci --no-audit --no-fund --prefer-offline --progress=false

# Protect committed lockfile if npm ci modified it (edge case with old npm)
if ! git diff --quiet -- package-lock.json 2>/dev/null; then
  echo "NOTICE: package-lock.json was modified by npm ci → restoring committed version."
  git checkout -- package-lock.json
fi

echo "Building frontend assets (Vite)..."
# 1536 was not enough: V8 aborted with "Ineffective mark-compacts near heap
# limit" partway through the transform and the deploy left the site with no
# assets at all. 3072 completes in about 2m30s on this node, leaning on the
# swap that is already configured.
export NODE_OPTIONS=--max-old-space-size=3072

# Build alongside the live assets rather than on top of them. This used to
# delete public/build first, so any build failure took every tenant site and
# every kiosk to a 500 and left them there until someone noticed.
rm -rf public/build.new
if ! npm run build -- --outDir public/build.new --emptyOutDir; then
  echo "CRITICAL: Vite build failed. Live assets untouched. Deployment aborted."
  rm -rf public/build.new
  exit 1
fi

if [ ! -f "public/build.new/manifest.json" ]; then
  echo "CRITICAL: Vite build produced no manifest.json. Live assets untouched. Deployment aborted."
  rm -rf public/build.new
  exit 1
fi

fi

echo "Swapping in the new assets..."
rm -rf public/build.old
if [ -d public/build ]; then
  mv public/build public/build.old
fi
mv public/build.new public/build
rm -rf public/build.old

echo "Fixing permissions..."

# Laravel writable directories
chown -R "${DEPLOY_USER}:${DEPLOY_GROUP}" storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} +
find storage bootstrap/cache -type f -exec chmod 664 {} +

# Built assets + common public dirs
for path in public/build public/vendor public/storage; do
  if [ -d "${path}" ]; then
    chown -R "${DEPLOY_USER}:${DEPLOY_GROUP}" "${path}"
    find "${path}" -type d -exec chmod 755 {} +
    find "${path}" -type f -exec chmod 644 {} +
  fi
done

# .env should never be world-readable
chown "${DEPLOY_USER}:${DEPLOY_GROUP}" .env 2>/dev/null || true
chmod 640 .env 2>/dev/null || true

# Create storage symlink if needed
"${PHP_BIN}" artisan storage:link || true

echo "Syncing cluster runtime settings from environment..."
"${PHP_BIN}" <<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$nodeRole = strtolower(trim((string) config('cluster.node_role', 'admin')));
$nodeId = trim((string) config('cluster.node_id', ''));
$adminUrl = rtrim(trim((string) config('cluster.admin_url', config('app.url', ''))), '/');

if (class_exists(\App\Models\Setting::class)) {
    \App\Models\Setting::set('cluster.runtime_role', $nodeRole !== '' ? $nodeRole : 'admin');
    \App\Models\Setting::set('cluster.auth_strategy', 'local');

    if ($nodeId !== '') {
        \App\Models\Setting::set('cluster.node_uuid', $nodeId);
    }

    if ($adminUrl !== '') {
        \App\Models\Setting::set('cluster.admin_base_url', $adminUrl);
    }
}

echo "Cluster runtime settings synced.".PHP_EOL;
PHP

echo "Clearing caches & optimizing for production..."
"${PHP_BIN}" artisan optimize:clear
"${PHP_BIN}" artisan view:clear

# Compile the blades now rather than making the first visitor to each page wait
# for it. Measured on the kiosk register page — a 2,600-line template — that
# first hit cost 1.6s against 0.75s once compiled.
"${PHP_BIN}" artisan view:cache

# config:cache measured no difference on this node (0.63-0.83s cached vs
# 0.64-0.78s uncached) so it stays off — it only adds a cache the deploy would
# have to keep in step. route:cache cannot be enabled at all while routes/web.php
# and routes/browser-api.php define closure routes (/privacy, /terms,
# /acceptable-use, /plans and the locale variant); route:cache refuses to
# serialize those.
#"${PHP_BIN}" artisan event:cache   # optional - remove if you don't use events heavily

echo "Restarting queue workers..."
"${PHP_BIN}" artisan queue:restart

echo "Ensuring scheduler cron configuration..."
APP_DIR="$(pwd)"
SCHEDULE_ENTRY="* * * * * cd ${APP_DIR} && ${PHP_BIN} artisan schedule:run >> /dev/null 2>&1"

if command -v crontab >/dev/null 2>&1; then
  CURRENT_CRON="$(crontab -l 2>/dev/null || true)"

  HAS_APP_SCHEDULER="$(
    printf "%s\n" "${CURRENT_CRON}" | awk -v app="${APP_DIR}" '
      index($0, "artisan schedule:run") && index($0, app) { found=1 }
      END { print found + 0 }
    '
  )"

  # NodePanel runs the scheduler from /etc/cron.d/nodepanel-site-<id>, not the
  # user crontab, and those lines name the user in field six. Reading only the
  # crontab added a second schedule:run on supernova at every deploy, so the
  # scheduler ran twice a minute. A system cron line that runs schedule:run as
  # this user, or from this app's directory, counts as already present.
  SYSTEM_SCHEDULER_FILE=""
  for cron_file in /etc/cron.d/*; do
    [ -f "${cron_file}" ] && [ -r "${cron_file}" ] || continue
    if awk -v app="${APP_DIR}" -v user="${DEPLOY_USER}" '
      /^[[:space:]]*#/ { next }
      index($0, "artisan schedule:run") && ($6 == user || index($0, app)) { found=1 }
      END { exit !found }
    ' "${cron_file}"; then
      SYSTEM_SCHEDULER_FILE="${cron_file}"
      break
    fi
  done

  if [ -n "${SYSTEM_SCHEDULER_FILE}" ]; then
    echo "Scheduler cron already present in ${SYSTEM_SCHEDULER_FILE}"
  elif [ "${HAS_APP_SCHEDULER}" = "1" ]; then
    echo "Scheduler cron already present for: ${APP_DIR}"
  else
    TMP_CRON_FILE="$(mktemp)"
    printf "%s\n" "${CURRENT_CRON}" > "${TMP_CRON_FILE}"
    printf "%s\n" "${SCHEDULE_ENTRY}" >> "${TMP_CRON_FILE}"

    if crontab "${TMP_CRON_FILE}"; then
      echo "Scheduler cron installed:"
      echo "  ${SCHEDULE_ENTRY}"
    else
      echo "WARNING: Failed to install scheduler cron via crontab."
      echo "Add this cron entry manually (or an equivalent NodePanel Cron Job):"
      echo "  ${SCHEDULE_ENTRY}"
    fi

    rm -f "${TMP_CRON_FILE}"
  fi
else
  echo "WARNING: crontab command is unavailable; verify a NodePanel Cron Job runs schedule:run every minute."
  echo "Recommended command:"
  echo "  ${SCHEDULE_ENTRY}"
fi

# Optional: if using supervisor for queue workers
# sudo supervisorctl restart all || true
# Or for specific: sudo supervisorctl restart laravel-worker:* || true

# Optional: if using Laravel Horizon
# "${PHP_BIN}" artisan horizon:terminate || true

# Every node builds its own assets, and a build that dies leaves that node
# serving 500s on every page until a person notices. Three outages were found
# that way. This says so instead. It reports rather than fails the deploy: this
# node is already finished, and the answer usually concerns a different one.
echo ""
echo "Checking every node is serving its assets..."
"${PHP_BIN}" artisan cluster:check-assets || echo "WARNING: one or more nodes are not serving their built assets (see above)."

echo ""
echo "Deployment completed successfully!"
echo "→ Branch: ${TARGET_BRANCH}"
echo "→ Owner:  ${DEPLOY_USER}:${DEPLOY_GROUP}"
echo "→ Date:   $(date '+%Y-%m-%d %H:%M:%S')"
