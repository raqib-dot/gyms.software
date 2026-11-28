#!/usr/bin/env bash
set -euo pipefail

usage() {
  cat <<'EOF'
Usage:
  bash cluster-fix-node-configs.sh [--node-uuid=<uuid>] [--dry-run] [--manual]

Description:
  Run from the admin node repo checkout to repair cluster runtime registry
  configuration on one or all client nodes over SSH.
  Use --manual when nodes do not share SSH keys. The script prints exact
  per-node commands you can run directly on each client.
  This script does not modify application code files.

Options:
  --node-uuid=<uuid>   Fix only one client node UUID (default: all client nodes)
  --dry-run            Print what would run, but do not SSH/execute
  --manual             Do not SSH. Print exact per-node CLI commands to run manually on each node
  --help               Show this help
EOF
}

min_php_version="8.2"
target_node_uuid=""
dry_run=0
manual_mode=0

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

decode_b64() {
  printf '%s' "$1" | "${PHP_BIN}" -r 'echo (string) base64_decode(trim((string) stream_get_contents(STDIN)));'
}

while [ $# -gt 0 ]; do
  case "$1" in
    --node-uuid=*)
      target_node_uuid="${1#*=}"
      ;;
    --node-uuid)
      shift
      target_node_uuid="${1:-}"
      ;;
    --dry-run)
      dry_run=1
      ;;
    --manual)
      manual_mode=1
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

plan_script="$(mktemp)"
cat >"${plan_script}" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$targetNodeUuid = trim((string) (getenv('TARGET_NODE_UUID') ?: ''));
$configService = app(App\Services\ServerNodeLaunchConfigService::class);

$sshUser = trim((string) $configService->bootstrapSshUsername());
$sshKey = (string) $configService->bootstrapSshPrivateKey();
$sshKey = str_replace(["\r\n", "\r"], "\n", $sshKey);
$sshKey = trim($sshKey);
if ($sshKey !== '' && !str_contains($sshKey, "\n") && str_contains($sshKey, '\n')) {
    $sshKey = str_replace('\n', "\n", $sshKey);
}
if ($sshKey !== '') {
    $sshKey .= "\n";
}

$adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
if ($adminUuid === '') {
    fwrite(STDERR, "ERROR: cluster.admin_node_uuid is missing on admin runtime.\n");
    exit(10);
}

$adminNode = App\Models\ServerNode::query()
    ->where('uuid', $adminUuid)
    ->where('is_admin_node', true)
    ->first(['uuid', 'url']);

if (!$adminNode) {
    fwrite(STDERR, "ERROR: cluster.admin_node_uuid does not resolve to an admin node row.\n");
    exit(11);
}

$adminUrl = rtrim(trim((string) ($adminNode->url ?? '')), '/');
if ($adminUrl === '') {
    fwrite(STDERR, "ERROR: Admin node URL is missing in server_nodes.\n");
    exit(12);
}

$query = App\Models\ServerNode::query()
    ->where('is_admin_node', false)
    ->orderBy('id');

if ($targetNodeUuid !== '') {
    $query->where('uuid', $targetNodeUuid);
}

$nodes = $query->get(['id', 'uuid', 'url', 'api_token_encrypted']);
if ($nodes->isEmpty()) {
    fwrite(STDERR, $targetNodeUuid !== ''
        ? "ERROR: Target client node not found: {$targetNodeUuid}\n"
        : "ERROR: No client nodes found in server_nodes.\n");
    exit(13);
}

echo "GLOBAL|"
    . base64_encode($sshUser) . "|"
    . base64_encode($sshKey) . "|"
    . base64_encode($adminUuid) . "|"
    . base64_encode($adminUrl) . PHP_EOL;

foreach ($nodes as $node) {
    $error = '';
    $nodeUrl = rtrim(trim((string) ($node->url ?? '')), '/');
    $nodeToken = '';
    $sshHost = '';
    $appPath = '';

    if ($nodeUrl === '') {
        $error = 'Node URL is missing in server_nodes.';
    }

    if ($error === '') {
        $cipher = $node->api_token_encrypted;
        if (!is_string($cipher) || trim($cipher) === '') {
            $error = 'Node api_token_encrypted is missing.';
        } else {
            try {
                $nodeToken = trim((string) decrypt($cipher));
            } catch (Throwable $e) {
                $error = 'Failed to decrypt node token: ' . mb_substr($e->getMessage(), 0, 160);
            }
            if ($error === '' && $nodeToken === '') {
                $error = 'Decrypted node token is empty.';
            }
        }
    }

    $launch = App\Models\ServerNodeLaunch::query()
        ->where('server_node_id', $node->id)
        ->latest('id')
        ->first(['vultr_instance_ip', 'state_payload']);

    if ($error === '' && !$launch) {
        $error = 'No launch record found for node.';
    }

    if ($error === '' && $launch) {
        $sshHost = trim((string) ($launch->vultr_instance_ip ?? ''));
        if (!filter_var($sshHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $error = 'Launch record has no valid Vultr IPv4.';
        }

        $state = is_array($launch->state_payload) ? $launch->state_payload : [];
        $runtime = is_array($state['runtime'] ?? null) ? $state['runtime'] : [];
        $webapp = is_array($runtime['webapp'] ?? null) ? $runtime['webapp'] : [];
        $appPath = trim((string) ($webapp['path'] ?? ''));
    }

    echo "NODE|"
        . base64_encode((string) $node->uuid) . "|"
        . base64_encode($nodeUrl) . "|"
        . base64_encode($nodeToken) . "|"
        . base64_encode($sshHost) . "|"
        . base64_encode($appPath) . "|"
        . base64_encode($error) . PHP_EOL;
}
PHP

plan_output="$(TARGET_NODE_UUID="${target_node_uuid}" "${PHP_BIN}" "${plan_script}")"
rm -f "${plan_script}"

ssh_user=""
ssh_key=""
admin_uuid=""
admin_url=""
key_file=""

success_count=0
failed_count=0
skipped_count=0
manual_count=0

while IFS='|' read -r kind v1 v2 v3 v4 v5 v6; do
  [ -n "${kind}" ] || continue

  if [ "${kind}" = "GLOBAL" ]; then
    ssh_user="$(decode_b64 "${v1}")"
    ssh_key="$(decode_b64 "${v2}")"
    admin_uuid="$(decode_b64 "${v3}")"
    admin_url="$(decode_b64 "${v4}")"

    if [ -z "${ssh_user}" ]; then
      echo "ERROR: Bootstrap SSH username is missing (cluster.launch.bootstrap_ssh.username)." >&2
      exit 20
    fi
    if [ "${manual_mode}" -eq 0 ] && [ -z "${ssh_key}" ]; then
      echo "ERROR: Bootstrap SSH private key is missing (cluster.launch.bootstrap_ssh.private_key)." >&2
      echo "       If you prefer manual per-node execution, run with --manual." >&2
      exit 21
    fi

    if [ "${manual_mode}" -eq 0 ]; then
      key_file="$(mktemp)"
      printf '%s\n' "${ssh_key}" >"${key_file}"
      chmod 600 "${key_file}"
      if ! ssh-keygen -y -f "${key_file}" >/dev/null 2>&1; then
        echo "ERROR: Bootstrap SSH private key is invalid/unreadable by OpenSSH (libcrypto)." >&2
        echo "       Update cluster.launch.bootstrap_ssh.private_key in /admin/settings, or run with --manual." >&2
        rm -f "${key_file}"
        exit 22
      fi
    fi
    continue
  fi

  if [ "${kind}" != "NODE" ]; then
    continue
  fi

  node_uuid="$(decode_b64 "${v1}")"
  node_url="$(decode_b64 "${v2}")"
  node_token="$(decode_b64 "${v3}")"
  ssh_host="$(decode_b64 "${v4}")"
  app_path="$(decode_b64 "${v5}")"
  node_error="$(decode_b64 "${v6}")"

  if [ -n "${node_error}" ]; then
    echo "[FAIL] ${node_uuid}: ${node_error}"
    failed_count=$((failed_count + 1))
    continue
  fi

  manual_cmd="php artisan cluster:sync-runtime-registry --node-id=$(printf '%q' "${node_uuid}") --node-url=$(printf '%q' "${node_url}") --node-token=$(printf '%q' "${node_token}") --admin-node-uuid=$(printf '%q' "${admin_uuid}") --admin-url=$(printf '%q' "${admin_url}") --json && php artisan optimize:clear"
  verify_cmd="php artisan cluster:diagnose-node $(printf '%q' "${node_uuid}") --json"

  if [ "${manual_mode}" -eq 1 ]; then
    echo "[MAN ] ${node_uuid} (${ssh_user}@${ssh_host})"
    echo "       Run on node (repo root):"
    echo "       ${manual_cmd}"
    echo "       Verify on admin:"
    echo "       ${verify_cmd}"
    manual_count=$((manual_count + 1))
    continue
  fi

  remote_exec_user=""
  if [[ "${app_path}" =~ ^/home/([^/]+)/webapps/ ]]; then
    remote_exec_user="${BASH_REMATCH[1]}"
  fi
  if [ -z "${remote_exec_user}" ]; then
    remote_exec_user="runcloud"
  fi

  remote_inner_script=$(cat <<EOF
set -euo pipefail
APP_PATH=$(printf '%q' "${app_path}")
EXPECTED_APP_URL=$(printf '%q' "${node_url}")
if [ -n "\$APP_PATH" ] && [ -d "\$APP_PATH" ] && [ -f "\$APP_PATH/artisan" ]; then
  :
else
  MATCHES=()
  for CANDIDATE in /home/*/webapps/*; do
    [ -d "\$CANDIDATE" ] || continue
    [ -f "\$CANDIDATE/artisan" ] || continue
    [ -f "\$CANDIDATE/.env" ] || continue
    CURRENT_APP_URL=\$(sed -n 's/^APP_URL=//p' "\$CANDIDATE/.env" | head -n1)
    CURRENT_APP_URL="\${CURRENT_APP_URL%\"}"
    CURRENT_APP_URL="\${CURRENT_APP_URL#\"}"
    CURRENT_APP_URL=\${CURRENT_APP_URL%\'}
    CURRENT_APP_URL=\${CURRENT_APP_URL#\'}
    if [ "\$CURRENT_APP_URL" = "\$EXPECTED_APP_URL" ]; then
      MATCHES+=("\$CANDIDATE")
    fi
  done

  if [ "\${#MATCHES[@]}" -eq 1 ]; then
    APP_PATH="\${MATCHES[0]}"
  elif [ "\${#MATCHES[@]}" -eq 0 ]; then
    echo "Unable to auto-detect app path for APP_URL=\$EXPECTED_APP_URL." >&2
    exit 31
  else
    echo "Ambiguous app paths for APP_URL=\$EXPECTED_APP_URL: \${MATCHES[*]}" >&2
    exit 32
  fi
fi

cd "\$APP_PATH"
MIN_REQUIRED_PHP="8.2"
PHP_BIN=""
for BIN in php85 php8.5 php84 php8.4 php83 php8.3 php82 php8.2 php; do
  command -v "\$BIN" >/dev/null 2>&1 || continue
  VER="\$("\$BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
  [ -n "\$VER" ] || continue
  if [ "\$(printf '%s\n%s\n' "\$MIN_REQUIRED_PHP" "\$VER" | sort -V | head -n1)" = "\$MIN_REQUIRED_PHP" ]; then
    PHP_BIN="\$BIN"
    break
  fi
done
if [ -z "\$PHP_BIN" ]; then PHP_BIN="php"; fi
"\$PHP_BIN" artisan cluster:sync-runtime-registry --node-id=$(printf '%q' "${node_uuid}") --node-url=$(printf '%q' "${node_url}") --node-token=$(printf '%q' "${node_token}") --admin-node-uuid=$(printf '%q' "${admin_uuid}") --admin-url=$(printf '%q' "${admin_url}") --json
"\$PHP_BIN" artisan optimize:clear >/dev/null 2>&1 || true
EOF
)

  remote_script=""
  if [ "${ssh_user}" = "root" ] && [ "${remote_exec_user}" != "root" ]; then
    remote_script=$(cat <<EOF
set -euo pipefail
if id -u $(printf '%q' "${remote_exec_user}") >/dev/null 2>&1; then
  su -s /bin/bash - $(printf '%q' "${remote_exec_user}") -c $(printf '%q' "bash -lc $(printf '%q' "${remote_inner_script}")")
else
  echo "WARN: target app user '$(printf '%q' "${remote_exec_user}")' not found; executing as root." >&2
  bash -lc $(printf '%q' "${remote_inner_script}")
fi
EOF
)
  else
    remote_script="bash -lc $(printf '%q' "${remote_inner_script}")"
  fi

  echo "[RUN ] ${node_uuid} (${ssh_user}@${ssh_host}, exec_as=${remote_exec_user})"
  if [ "${dry_run}" -eq 1 ]; then
    dry_path="${app_path}"
    if [ -z "${dry_path}" ]; then
      dry_path="<auto-detect by APP_URL>"
    fi
    echo "       dry-run: would repair app_path=${dry_path}"
    skipped_count=$((skipped_count + 1))
    continue
  fi

  if output=$(ssh \
    -o BatchMode=yes \
    -o PreferredAuthentications=publickey \
    -o PasswordAuthentication=no \
    -o StrictHostKeyChecking=no \
    -o UserKnownHostsFile=/dev/null \
    -i "${key_file}" \
    "${ssh_user}@${ssh_host}" \
    "bash -lc $(printf '%q' "${remote_script}")" 2>&1); then
    echo "[ OK ] ${node_uuid}"
    success_count=$((success_count + 1))
  else
    echo "[FAIL] ${node_uuid}: SSH/repair command failed"
    echo "${output}" | sed 's/^/       /'
    echo "       Manual fallback command (run on node repo root):"
    echo "       ${manual_cmd}"
    failed_count=$((failed_count + 1))
  fi
done <<< "${plan_output}"

if [ -n "${key_file}" ] && [ -f "${key_file}" ]; then
  rm -f "${key_file}"
fi

echo
echo "Summary:"
echo "  Success: ${success_count}"
echo "  Failed : ${failed_count}"
echo "  Skipped: ${skipped_count}"
echo "  Manual : ${manual_count}"

if [ "${failed_count}" -gt 0 ]; then
  exit 1
fi
