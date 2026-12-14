#!/usr/bin/env bash
set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$SCRIPT_DIR"

# Walk up to project root (guard against infinite loop)
while [ ! -f "$ROOT/artisan" ] && [ "$ROOT" != "/" ]; do
    ROOT="$(cd "$ROOT/.." && pwd)"
done
[ -f "$ROOT/artisan" ] || { echo "Error: could not find artisan"; exit 1; }
cd "$ROOT"

AI_ENABLED=$(grep -E '^AI_ENABLE=' "$ROOT/.env" | sed 's/^AI_ENABLE=//' | tr -d '"' | tr -d "'" || echo "true")
AI_ENABLE="${AI_ENABLED:-true}"

TITLE=""
DEBUG=""
CONFIG=""

for arg in "$@"; do
    case "$arg" in
        --debug)  DEBUG="on" ;;
        --config|-c)
            # Next arg is the config path
            shift
            if [ -z "${1+x}" ]; then
                echo "Error: --config requires a file path"
                exit 1
            fi
            CONFIG="$1"
            ;;
        *)  TITLE="$arg" ;;
    esac
done

# Default config: text.json in project root
CONFIG="${CONFIG:-$ROOT/text.json}"

# Validate config file exists
if [ ! -f "$CONFIG" ]; then
    echo "Error: config file not found: $CONFIG"
    exit 1
fi

TITLE="${TITLE:-$(grep -oP '"title"\s*:\s*"\K[^"]+' "$CONFIG" 2>/dev/null || echo "Test Document")}"

echo "========================================"
echo "  Agent Data Creation"
echo "========================================"
echo " Config Path:      $CONFIG"
echo " Content Title:    $TITLE"
echo " XDebug Enabled:   ${DEBUG:-off}"
echo " AI Enabled:       ${AI_ENABLE}"
echo "========================================"
echo ""

# ─── Run ───
if [ -n "$DEBUG" ]; then
    php -dxdebug.mode=debug \
        -dxdebug.start_with_request=yes \
        -dxdebug.client_host=127.0.0.1 \
        -dxdebug.client_port=9003 \
        artisan pnc:agent:data:creation "$(cat "$CONFIG")"
else
    php artisan pnc:agent:data:creation "$(cat "$CONFIG")"
fi
