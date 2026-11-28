#!/usr/bin/env bash
set -euo pipefail

usage() {
  cat <<'EOF'
Usage:
  bash cluster-fix-local-node.sh [options]

Description:
  Run directly on a client node checkout to repair strict cluster runtime
  registry metadata and gym node assignments in the local database.
  This script only updates runtime/assignment metadata and cache state.
  It does not overwrite application code files.

Options:
  --dry-run                  Show what would be changed without writing DB updates
  --skip-runtime-sync        Skip `artisan cluster:sync-runtime-registry`
  --gym-uuid=<uuid>          Repair only one gym UUID (default: all local gyms)
  --node-id=<uuid>           Override runtime sync node UUID
  --node-url=<url>           Override runtime sync node URL
  --node-token=<token>       Override runtime sync node token
  --admin-node-uuid=<uuid>   Override runtime sync admin node UUID
  --admin-url=<url>          Override runtime sync admin URL
  --help                     Show this help

Examples:
  bash ./cluster-fix-local-node.sh --dry-run
  bash ./cluster-fix-local-node.sh
  bash ./cluster-fix-local-node.sh --gym-uuid=7ecb90e1-7b79-4de2-9ef0-36bd3572ad6a
EOF
}

min_php_version="8.2"
dry_run=0
skip_runtime_sync=0
gym_uuid=""
node_id=""
node_url=""
node_token=""
admin_node_uuid=""
admin_url=""

select_php_bin() {
  local detected=""
  local version=""
  local candidate=""

  for candidate in php85 php8.5 php84 php8.4 php83 php8.3 php82 php8.2 php; do
    if ! command -v "${candidate}" >/dev/null 2>&1; then
      continue
    fi

    version="$("${candidate}" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    if [ -z "${version}" ]; then
      continue
    fi

    if [ "$(printf '%s\n%s\n' "${min_php_version}" "${version}" | sort -V | head -n1)" = "${min_php_version}" ]; then
      detected="${candidate}"
      break
    fi
  done

  if [ -z "${detected}" ]; then
    return 1
  fi

  printf '%s' "${detected}"
}

while [ $# -gt 0 ]; do
  case "$1" in
    --dry-run)
      dry_run=1
      ;;
    --skip-runtime-sync)
      skip_runtime_sync=1
      ;;
    --gym-uuid=*)
      gym_uuid="${1#*=}"
      ;;
    --gym-uuid)
      shift
      gym_uuid="${1:-}"
      ;;
    --node-id=*)
      node_id="${1#*=}"
      ;;
    --node-id)
      shift
      node_id="${1:-}"
      ;;
    --node-url=*)
      node_url="${1#*=}"
      ;;
    --node-url)
      shift
      node_url="${1:-}"
      ;;
    --node-token=*)
      node_token="${1#*=}"
      ;;
    --node-token)
      shift
      node_token="${1:-}"
      ;;
    --admin-node-uuid=*)
      admin_node_uuid="${1#*=}"
      ;;
    --admin-node-uuid)
      shift
      admin_node_uuid="${1:-}"
      ;;
    --admin-url=*)
      admin_url="${1#*=}"
      ;;
    --admin-url)
      shift
      admin_url="${1:-}"
      ;;
    --help|-h)
      usage
      exit 0
      ;;
    *)
      echo "ERROR: Unknown option: $1" >&2
      usage
      exit 2
      ;;
  esac
  shift
done

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${script_dir}"

if [ ! -f "artisan" ]; then
  echo "ERROR: artisan not found. Run this script from project root." >&2
  exit 3
fi

PHP_BIN="$(select_php_bin || true)"
if [ -z "${PHP_BIN}" ]; then
  echo "ERROR: No PHP CLI found with version >= ${min_php_version}." >&2
  exit 4
fi

echo "[INFO] Using PHP binary: ${PHP_BIN}"

runtime_cmd=("${PHP_BIN}" artisan cluster:sync-runtime-registry --json)
if [ -n "${node_id}" ]; then
  runtime_cmd+=("--node-id=${node_id}")
fi
if [ -n "${node_url}" ]; then
  runtime_cmd+=("--node-url=${node_url}")
fi
if [ -n "${node_token}" ]; then
  runtime_cmd+=("--node-token=${node_token}")
fi
if [ -n "${admin_node_uuid}" ]; then
  runtime_cmd+=("--admin-node-uuid=${admin_node_uuid}")
fi
if [ -n "${admin_url}" ]; then
  runtime_cmd+=("--admin-url=${admin_url}")
fi

if [ "${skip_runtime_sync}" -eq 1 ]; then
  echo "[SKIP] Runtime registry sync (--skip-runtime-sync)"
elif [ "${dry_run}" -eq 1 ]; then
  printf "[DRY ] Runtime registry sync command: "
  printf "%q " "${runtime_cmd[@]}"
  printf "\n"
else
  echo "[RUN ] Sync runtime registry"
  "${runtime_cmd[@]}"
fi

if [ "${dry_run}" -eq 1 ]; then
  echo "[DRY ] Runtime context command: ${PHP_BIN} artisan cluster:show-runtime-context --json"
else
  echo "[RUN ] Show runtime context"
  "${PHP_BIN}" artisan cluster:show-runtime-context --json
fi

repair_script="$(mktemp)"
cat >"${repair_script}" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$dryRun = (string) getenv('LOCAL_FIX_DRY_RUN') === '1';
$gymUuid = trim((string) (getenv('LOCAL_FIX_GYM_UUID') ?: ''));

$nodeUuid = trim((string) config('cluster.node_id', ''));
if ($nodeUuid === '') {
    fwrite(STDERR, "ERROR: CLUSTER_NODE_ID is missing on this node.\n");
    exit(41);
}

$node = App\Models\ServerNode::query()
    ->where('uuid', $nodeUuid)
    ->where('is_admin_node', false)
    ->first();

if (!$node) {
    fwrite(STDERR, "ERROR: This client node is missing from server_nodes for uuid={$nodeUuid}.\n");
    exit(42);
}

$query = App\Models\Gym::query();
if ($gymUuid !== '') {
    $query->where('uuid', $gymUuid);
}

$scopeCount = (clone $query)->count();
if ($scopeCount === 0) {
    if ($gymUuid !== '') {
        fwrite(STDERR, "ERROR: Gym not found for uuid={$gymUuid}.\n");
        exit(43);
    } else {
        echo json_encode([
            'success' => true,
            'dry_run' => $dryRun,
            'node_id' => (int) $node->id,
            'node_uuid' => (string) $node->uuid,
            'scope_count' => 0,
            'missing_assignment_count' => 0,
            'pending_assignment_count' => 0,
            'mismatch_assignment_count' => 0,
            'updated_missing_assignments' => 0,
            'cleared_pending_assignments' => 0,
            'message' => 'No gyms found on this node; nothing to repair.',
        ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);
    }
}

$missingCount = (clone $query)
    ->whereNull('server_node_id')
    ->count();

$pendingCount = (clone $query)
    ->where('server_node_id', (int) $node->id)
    ->whereNotNull('pending_server_node_id')
    ->count();

$mismatchCount = (clone $query)
    ->whereNotNull('server_node_id')
    ->where('server_node_id', '!=', (int) $node->id)
    ->count();

$updatedMissing = 0;
$clearedPending = 0;

if (!$dryRun) {
    $updatedMissing = (clone $query)
        ->whereNull('server_node_id')
        ->update([
            'server_node_id' => (int) $node->id,
            'pending_server_node_id' => null,
        ]);

    $clearedPending = (clone $query)
        ->where('server_node_id', (int) $node->id)
        ->whereNotNull('pending_server_node_id')
        ->update([
            'pending_server_node_id' => null,
        ]);
}

echo json_encode([
    'success' => true,
    'dry_run' => $dryRun,
    'node_id' => (int) $node->id,
    'node_uuid' => (string) $node->uuid,
    'scope_count' => $scopeCount,
    'missing_assignment_count' => $missingCount,
    'pending_assignment_count' => $pendingCount,
    'mismatch_assignment_count' => $mismatchCount,
    'updated_missing_assignments' => $updatedMissing,
    'cleared_pending_assignments' => $clearedPending,
], JSON_UNESCAPED_SLASHES) . PHP_EOL;
PHP

echo "[RUN ] Repair gym node assignment rows"
if output=$(LOCAL_FIX_DRY_RUN="${dry_run}" LOCAL_FIX_GYM_UUID="${gym_uuid}" "${PHP_BIN}" "${repair_script}" 2>&1); then
  echo "${output}"
else
  rm -f "${repair_script}"
  echo "${output}" >&2
  exit 5
fi

rm -f "${repair_script}"

if [ "${dry_run}" -eq 1 ]; then
  echo "[DRY ] Cache clear command: ${PHP_BIN} artisan optimize:clear"
else
  echo "[RUN ] Clear framework caches"
  "${PHP_BIN}" artisan optimize:clear >/dev/null 2>&1 || true
fi

echo "[DONE] Node-local repair flow completed."
