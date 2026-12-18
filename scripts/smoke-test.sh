#!/usr/bin/env bash
# ==============================================================================
# scripts/smoke-test.sh
# End-to-end post-deploy smoke verification for AI Language Coach infrastructure.
# Maps directly to Plan §7 pre-AWS deployment checklist.
# ==============================================================================

set -euo pipefail

APP_URL="${APP_URL:-https://coach.example.com}"
LIVEKIT_HOST="${LIVEKIT_HOST:-livekit.example.com}"
TIMEOUT=10
SKIP_TURN="${SKIP_TURN:-false}"

usage() {
    cat << 'EOF'
Usage: ./scripts/smoke-test.sh [options]

Verifies deployed infrastructure:
  - Laravel API health route (/up)
  - GraphQL endpoint (POST /graphql { __typename })
  - Nuxt web frontend (/)
  - LiveKit WebRTC signaling (HTTPS/WSS on port 443) and optional TURN/TLS (port 5349)
  - LiveKit webhook signature verification endpoint

Options:
  -a, --app-url <URL>        Main application URL (default: https://coach.example.com)
  -l, --livekit <HOST>       LiveKit server domain or IP (default: livekit.example.com)
  -t, --timeout <SEC>        Curl connection timeout (default: 10)
      --skip-turn            Skip LiveKit TURN/TLS port 5349 check (for co-hosted LiveKit)
      --help                 Show this help message
EOF
    exit 0
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        -a|--app-url)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            APP_URL="$2"
            shift 2
            ;;
        -l|--livekit)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            LIVEKIT_HOST="$2"
            shift 2
            ;;
        -t|--timeout)
            [[ $# -ge 2 ]] || { echo "Error: $1 requires a value" >&2; exit 1; }
            TIMEOUT="$2"
            shift 2
            ;;
        --skip-turn)
            SKIP_TURN=true
            shift
            ;;
        --help)
            usage
            ;;
        *)
            echo "Error: Unknown argument '$1'" >&2
            exit 1
            ;;
    esac
done

# Normalize URLs/hosts in case a caller passed a scheme or trailing slash
APP_URL="${APP_URL%/}"
LIVEKIT_HOST="${LIVEKIT_HOST#https://}"
LIVEKIT_HOST="${LIVEKIT_HOST#http://}"
LIVEKIT_HOST="${LIVEKIT_HOST#wss://}"
LIVEKIT_HOST="${LIVEKIT_HOST#ws://}"
LIVEKIT_HOST="${LIVEKIT_HOST%/}"

echo "=== Running Production Smoke Tests ==="
echo "App URL:      $APP_URL"
echo "LiveKit Host: $LIVEKIT_HOST"
echo "Skip TURN:    $SKIP_TURN"
echo "========================================"

FAILED=0

check() {
    local name="$1"
    shift
    echo -n "Checking $name... "
    if "$@" > /dev/null 2>&1; then
        echo "OK"
    else
        echo "FAILED"
        FAILED=$((FAILED + 1))
    fi
}

# 1. Check Laravel API health route (/up)
check "Laravel API (/up)" curl -fsS --max-time "$TIMEOUT" "$APP_URL/up"

# 2. Check GraphQL endpoint routes to Laravel API and responds with Query typename
check_graphql() {
    local body
    body=$(curl -fsS --max-time "$TIMEOUT" -X POST "$APP_URL/graphql" \
        -H "Content-Type: application/json" \
        -d '{"query":"{ __typename }"}')
    grep -q '"__typename"[[:space:]]*:[[:space:]]*"Query"' <<< "$body"
}
check "GraphQL API (POST /graphql)" check_graphql

# 3. Check Nuxt 4 web root
check "Nuxt Web Frontend (/)" curl -fsS --max-time "$TIMEOUT" "$APP_URL/"

# 4. Check LiveKit public HTTPS/WSS signaling endpoint (:443 TLS proxy -> 7880)
check "LiveKit Server Signaling (https://$LIVEKIT_HOST/)" curl -fsS --max-time "$TIMEOUT" "https://$LIVEKIT_HOST/"

# 5. Check LiveKit TURN/TLS port 5349 (unless --skip-turn for co-hosted LiveKit)
if [[ "$SKIP_TURN" == "true" ]]; then
    echo "Checking LiveKit TURN/TLS Port (:5349)... SKIPPED (--skip-turn)"
else
    check "LiveKit TURN/TLS Port (:5349)" nc -z -w "$TIMEOUT" "$LIVEKIT_HOST" 5349
fi

# 6. Check LiveKit Webhook route rejects unsigned request with 401 (Plan §5, §7)
echo -n "Checking LiveKit Webhook Signature Enforcement... "
HTTP_CODE=$(curl -s -o /dev/null -w "%{http_code}" --max-time "$TIMEOUT" -X POST "$APP_URL/api/webhooks/livekit" -H "Content-Type: application/webhook+json" -d "{}" || echo "000")
if [[ "$HTTP_CODE" == "401" ]]; then
    echo "OK (Correctly rejected unsigned webhook with HTTP 401)"
else
    echo "FAILED (Expected HTTP 401, got $HTTP_CODE)"
    FAILED=$((FAILED + 1))
fi

echo "========================================"
if [[ "$FAILED" -eq 0 ]]; then
    echo "=== ALL SMOKE CHECKS PASSED ==="
    exit 0
else
    echo "=== $FAILED CHECKS FAILED ==="
    exit 1
fi
