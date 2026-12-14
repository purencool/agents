#!/usr/bin/env bash
set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

# First positional arg selects the target track (or "all")
TARGET="${1:-all}"

# Shift removes $1 from "$@", so "$@" now only contains extra args
# (e.g. --debug) that should be forwarded to the track scripts.
shift 2>/dev/null || true

declare -A TRACKS=(
    ["blog_posts"]="blog_posts/blog_posts.sh"
    ["developer"]="developer/developer_documentation.sh"
    ["product_guide"]="product_guide/product_guide.sh"
    ["sales_copy"]="sales_copy/sales_copy.sh"
    ["social_media"]="social_media/social_media.sh"
    ["default"]="default_content/default_content.sh"
    ["custom"]="custom_request/custom_request.sh"
)

# Resolve the target into one or more track scripts
if [ "$TARGET" = "all" ]; then
    test_scripts=("${TRACKS[@]}")
elif [ -n "${TRACKS[$TARGET]+x}" ]; then
    test_scripts=("${TRACKS[$TARGET]}")
else
    echo "Usage: $0 {blog_posts|developer|product_guide|sales_copy|default_content|all} [extra args...]"
    exit 1
fi

GLOBAL_START_TIME=$(date +%s)
clear

echo "================================================================================"
echo "PNC ENTERPRISE AGENT ENGINE: PIPELINE TESTING SUITE"
echo "================================================================================"
echo " Execution Directory: $PWD"
echo " Target: $TARGET"
echo " Extra Args: ${*:--- (none)}"
echo " Started At: $(date)"
echo "================================================================================"
echo ""

for script in "${test_scripts[@]}"; do
    echo "================================================================================"
    echo " QUEUING COMPONENT: [ $script ]"
    echo "================================================================================"

    if [ -f "$script" ]; then
        chmod +x "$script"
        TRACK_START_TIME=$(date +%s)

        # Forward any extra arguments (e.g. --debug) to the track script
        ./"$script" "$@"

        TRACK_END_TIME=$(date +%s)
        TRACK_DURATION=$((TRACK_END_TIME - TRACK_START_TIME))
        echo " Component [ $script ] finished cleanly in ${TRACK_DURATION}s."
    else
        echo "Critical Error: Target script asset [ $script ] not found on disk!"
        exit 1
    fi
    echo ""
done

GLOBAL_END_TIME=$(date +%s)
GLOBAL_DURATION=$((GLOBAL_END_TIME - GLOBAL_START_TIME))

echo "================================================================================"
echo " GLOBAL SUITE METRICS: WORKFLOWS PASSED CLEANLY"
echo "================================================================================"
echo " Total duration ($TARGET): ${GLOBAL_DURATION}s"
echo " Version history snapshot stacks are fully populated on disk."
echo "================================================================================"
