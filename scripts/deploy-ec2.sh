#!/usr/bin/env bash
# ==============================================================================
# scripts/deploy-ec2.sh
# Deploys a tested git commit to the single-host EC2 production stack via AWS SSM.
# ==============================================================================

set -euo pipefail

INSTANCE_ID="${EC2_INSTANCE_ID:-}"
TARGET_SHA="${TARGET_SHA:-}"
APP_DIR="${APP_DIR:-/opt/kirie}"
REGION="${AWS_REGION:-${AWS_DEFAULT_REGION:-}}"
TIMEOUT="${DEPLOY_TIMEOUT:-1200}"
DRY_RUN=false

usage() {
    cat << 'EOF'
Usage: ./scripts/deploy-ec2.sh --instance-id <ID> --sha <COMMIT_SHA> [options]

Triggers an atomic production deploy on the EC2 host via AWS SSM (AWS-RunShellScript),
polls get-command-invocation until completion, streams stdout/stderr, and fails if the
remote command returns a non-zero exit code.

Options:
  -i, --instance-id <ID>    Target EC2 instance ID (or EC2_INSTANCE_ID env)
  -s, --sha <SHA>           Git commit SHA (7-40 hex chars, or TARGET_SHA env)
  -d, --app-dir <PATH>      Remote repository directory (default: /opt/kirie)
  -r, --region <REGION>     AWS region override (default: AWS_REGION / CLI config)
  -t, --timeout <SEC>       Remote execution timeout in seconds (default: 1200)
  -n, --dry-run             Print remote script and parameters without calling AWS SSM
  -h, --help                Show this help message
EOF
    exit 0
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        -i|--instance-id)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            INSTANCE_ID="$2"
            shift 2
            ;;
        -s|--sha)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            TARGET_SHA="$2"
            shift 2
            ;;
        -d|--app-dir)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            APP_DIR="$2"
            shift 2
            ;;
        -r|--region)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            REGION="$2"
            shift 2
            ;;
        -t|--timeout)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            TIMEOUT="$2"
            shift 2
            ;;
        -n|--dry-run)
            DRY_RUN=true
            shift
            ;;
        -h|--help)
            usage
            ;;
        *)
            echo "Error: Unknown argument '$1'" >&2
            exit 1
            ;;
    esac
done

if [[ -z "$INSTANCE_ID" ]] || [[ ! "$INSTANCE_ID" =~ ^i-[0-9a-f]{8,17}$ ]]; then
    echo "Error: Valid EC2 instance ID is required (got '${INSTANCE_ID:-unset}')." >&2
    exit 1
fi

if [[ -z "$TARGET_SHA" ]] || [[ ! "$TARGET_SHA" =~ ^[0-9a-fA-F]{7,40}$ ]]; then
    echo "Error: Valid git commit SHA (7-40 hex chars) is required (got '${TARGET_SHA:-unset}')." >&2
    exit 1
fi

if [[ ! "$APP_DIR" =~ ^/[a-zA-Z0-9._/-]+$ ]]; then
    echo "Error: Invalid app directory '$APP_DIR'." >&2
    exit 1
fi

if [[ ! "$TIMEOUT" =~ ^[0-9]+$ ]] || [[ "$TIMEOUT" -le 0 ]]; then
    echo "Error: Timeout must be a positive integer (got '$TIMEOUT')." >&2
    exit 1
fi

read -r -d '' REMOTE_SCRIPT << EOF || true
bash -s <<'__KIRIE_DEPLOY_EOF__'
set -euo pipefail

APP_DIR='${APP_DIR}'
TARGET_SHA='${TARGET_SHA}'

if [[ ! -d "\$APP_DIR" ]]; then
    echo "ERROR: App directory \$APP_DIR does not exist." >&2
    exit 1
fi

cd "\$APP_DIR"

if [[ ! -f .env.production ]]; then
    echo "ERROR: \$APP_DIR/.env.production is missing; refusing to deploy." >&2
    exit 1
fi

git config --global --add safe.directory "\$APP_DIR" >/dev/null 2>&1 || true

echo "=== Fetching origin and checking out \$TARGET_SHA ==="
git fetch --prune origin
git cat-file -e "\${TARGET_SHA}^{commit}"

# Ensure co-hosted LiveKit TLS routing is preserved before touching tracked files.
LIVEKIT_DOMAIN_VAL="\$(grep -E '^LIVEKIT_DOMAIN=' .env.production | tail -n1 | cut -d= -f2- | tr -d '\r[:space:]' || true)"
if [[ -n "\$LIVEKIT_DOMAIN_VAL" ]]; then
    if ! git show "\${TARGET_SHA}:docker/Caddyfile" | grep -qE '^[[:space:]]*\{\$LIVEKIT_DOMAIN\}[[:space:]]*\{'; then
        echo "ERROR: Target commit \$TARGET_SHA does not define an active {\$LIVEKIT_DOMAIN} block in docker/Caddyfile while LIVEKIT_DOMAIN is set." >&2
        exit 1
    fi
fi

# Clear legacy local Caddyfile edit only after verifying target commit keeps the block.
if ! git diff --quiet -- docker/Caddyfile; then
    echo "Clearing local docker/Caddyfile diff (verified target commit preserves {\$LIVEKIT_DOMAIN})..."
    git checkout -- docker/Caddyfile
fi

git checkout --detach "\$TARGET_SHA"

export BUILDKIT_PROGRESS=plain
COMPOSE=(docker compose --env-file .env.production -f docker-compose.yml -f docker-compose.prod.yml --profile full)
SERVICES=(mysql redis api horizon reverb scheduler web proxy livekit voice-agent)

wait_for_healthy() {
    local deadline=\$((SECONDS + 240))
    local pending
    while (( SECONDS < deadline )); do
        pending=()
        for svc in "\$@"; do
            local cid state health
            cid="\$("\${COMPOSE[@]}" ps -q "\$svc" | head -n1 || true)"
            if [[ -z "\$cid" ]]; then
                pending+=("\$svc:missing")
                continue
            fi
            state="\$(docker inspect --format '{{.State.Status}}' "\$cid" 2>/dev/null || echo unknown)"
            health="\$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "\$cid" 2>/dev/null || echo unknown)"
            if [[ "\$state" != "running" ]] || [[ "\$health" != "healthy" && "\$health" != "none" ]]; then
                pending+=("\$svc:\$state/\$health")
            fi
        done
        if [[ \${#pending[@]} -eq 0 ]]; then
            echo "All checked services are running and healthy: \$*"
            return 0
        fi
        echo "Waiting for healthchecks (\${pending[*]})..."
        sleep 5
    done
    echo "ERROR: Timed out waiting for healthy services: \${pending[*]}" >&2
    "\${COMPOSE[@]}" ps >&2 || true
    for item in "\${pending[@]}"; do
        local bad_svc="\${item%%:*}"
        echo "--- Logs for \$bad_svc ---" >&2
        "\${COMPOSE[@]}" logs --tail 40 "\$bad_svc" >&2 || true
    done
    return 1
}

echo "=== Building production images (api, web, voice-agent) ==="
BUILD_LOG="\$(mktemp /tmp/kirie-build.XXXXXX.log)"
trap 'rm -f "\$BUILD_LOG"' EXIT
if ! "\${COMPOSE[@]}" build api web voice-agent >"\$BUILD_LOG" 2>&1; then
    echo "ERROR: Docker image build failed. Last 120 lines:" >&2
    tail -n 120 "\$BUILD_LOG" >&2 || true
    exit 1
fi
tail -n 25 "\$BUILD_LOG" || true
rm -f "\$BUILD_LOG"
trap - EXIT

echo "=== Ensuring mysql and redis are healthy before migrations ==="
"\${COMPOSE[@]}" up -d mysql redis
wait_for_healthy mysql redis

echo "=== Running database migrations and GrammarPointSeeder ==="
"\${COMPOSE[@]}" run --rm --no-deps api php artisan migrate --force
"\${COMPOSE[@]}" run --rm --no-deps api php artisan db:seed --class=GrammarPointSeeder --force

echo "=== Recreating serving stack ==="
"\${COMPOSE[@]}" up -d "\${SERVICES[@]}"
wait_for_healthy "\${SERVICES[@]}"

echo "=== Reloading Caddy proxy config ==="
"\${COMPOSE[@]}" exec -T proxy caddy validate --config /etc/caddy/Caddyfile
"\${COMPOSE[@]}" exec -T proxy caddy reload --config /etc/caddy/Caddyfile

echo "=== Stack status ==="
"\${COMPOSE[@]}" ps

echo "=== Pruning dangling images (volumes untouched) ==="
docker image prune -f

echo "=== Deploy complete: \$(git rev-parse --short HEAD) ==="
__KIRIE_DEPLOY_EOF__
EOF

echo "=== EC2 SSM Deployment ==="
echo "Instance ID: $INSTANCE_ID"
echo "Target SHA:  $TARGET_SHA"
echo "App Dir:     $APP_DIR"
echo "Timeout:     ${TIMEOUT}s"
echo "========================="

if [[ "$DRY_RUN" == "true" ]]; then
    echo "[DRY RUN] Remote script:"
    printf '%s\n' "$REMOTE_SCRIPT"
    exit 0
fi

AWS_ARGS=()
if [[ -n "$REGION" ]]; then
    AWS_ARGS+=(--region "$REGION")
fi

PARAMS_JSON="$(python3 -c 'import json, sys; print(json.dumps({"commands": [sys.argv[1]], "executionTimeout": [sys.argv[2]]}))' "$REMOTE_SCRIPT" "$TIMEOUT")"

COMMAND_ID="$(aws ssm send-command \
    "${AWS_ARGS[@]}" \
    --instance-ids "$INSTANCE_ID" \
    --document-name "AWS-RunShellScript" \
    --comment "Deploy ${TARGET_SHA:0:12} to ${APP_DIR}" \
    --timeout-seconds "$TIMEOUT" \
    --parameters "$PARAMS_JSON" \
    --query 'Command.CommandId' \
    --output text)"

if [[ -z "$COMMAND_ID" || "$COMMAND_ID" == "None" ]]; then
    echo "Error: Failed to obtain SSM CommandId." >&2
    exit 1
fi

echo "Dispatched SSM CommandId: $COMMAND_ID"

DEADLINE=$((SECONDS + TIMEOUT + 60))
LAST_STATUS=""
INVOCATION_JSON=""
MISSING_COUNT=0

while (( SECONDS < DEADLINE )); do
    if INVOCATION_JSON="$(aws ssm get-command-invocation \
        "${AWS_ARGS[@]}" \
        --command-id "$COMMAND_ID" \
        --instance-id "$INSTANCE_ID" \
        --output json 2>&1)"; then
        STATUS="$(printf '%s' "$INVOCATION_JSON" | python3 -c 'import json, sys; print(json.load(sys.stdin).get("Status", ""))')"
        if [[ "$STATUS" != "$LAST_STATUS" ]]; then
            echo "SSM status: $STATUS"
            LAST_STATUS="$STATUS"
        fi
        case "$STATUS" in
            Success|Failed|Cancelled|TimedOut|DeliveryTimedOut|ExecutionTimedOut)
                break
                ;;
        esac
    else
        # SSM may take a few seconds to register the command invocation after send-command.
        if grep -q "InvocationDoesNotExist" <<< "$INVOCATION_JSON" && (( MISSING_COUNT < 12 )); then
            MISSING_COUNT=$((MISSING_COUNT + 1))
        else
            echo "Error querying SSM command invocation: $INVOCATION_JSON" >&2
            exit 1
        fi
    fi
    sleep 5
done

if [[ -z "$INVOCATION_JSON" ]] || ! printf '%s' "$INVOCATION_JSON" | python3 -c 'import json, sys; json.load(sys.stdin)' >/dev/null 2>&1; then
    echo "Error: Timed out waiting for SSM invocation output for CommandId $COMMAND_ID." >&2
    exit 1
fi

FINAL_STATUS="$(printf '%s' "$INVOCATION_JSON" | python3 -c 'import json, sys; print(json.load(sys.stdin).get("Status", "Unknown"))')"
RESPONSE_CODE="$(printf '%s' "$INVOCATION_JSON" | python3 -c 'import json, sys; print(json.load(sys.stdin).get("ResponseCode", 1))')"

echo "--- Remote stdout ---"
printf '%s' "$INVOCATION_JSON" | python3 -c 'import json, sys; print(json.load(sys.stdin).get("StandardOutputContent", ""))'
echo "--- Remote stderr ---"
printf '%s' "$INVOCATION_JSON" | python3 -c 'import json, sys; print(json.load(sys.stdin).get("StandardErrorContent", ""))'
echo "---------------------"
echo "Final SSM status: $FINAL_STATUS (ResponseCode: $RESPONSE_CODE)"

if [[ "$FINAL_STATUS" != "Success" ]] || [[ "$RESPONSE_CODE" != "0" ]]; then
    exit 1
fi
