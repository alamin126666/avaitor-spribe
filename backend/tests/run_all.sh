#!/data/data/com.termux/files/usr/bin/bash
# =====================================================================
# AVAAITOR — Full backend test suite runner
#
# Usage:
#   bash tests/run_all.sh              # run every suite
#   bash tests/run_all.sh --no-engine  # skip suites needing live engine
#
# The runner is self-contained: it starts the crash engine daemon when a
# suite needs it, waits for the first round to appear, and always tears
# the daemon down again (even on failure) so no stray process is left.
# =====================================================================
set -uo pipefail

cd "$(dirname "$0")/.." || exit 1
BACKEND_DIR="$(pwd)"

PHP_BIN="${PHP_BIN:-php}"
ENGINE_PID=""
GATEWAY_PID=""
WS_PORT="${WS_PORT:-9933}"
SKIP_ENGINE=0
FAILED=0
PASSED=0
declare -a RESULTS=()

for arg in "$@"; do
    case "$arg" in
        --no-engine) SKIP_ENGINE=1 ;;
        --help|-h)
            sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
    esac
done

# ---------------------------------------------------------------- helpers
c_green() { printf '\033[32m%s\033[0m' "$1"; }
c_red()   { printf '\033[31m%s\033[0m' "$1"; }
c_dim()   { printf '\033[2m%s\033[0m' "$1"; }

banner() {
    echo
    echo "======================================================"
    echo "  $1"
    echo "======================================================"
}

# Run one PHP test file and record the outcome.
run_suite() {
    local label="$1"
    local file="$2"
    local timeout_s="${3:-120}"

    banner "$label"
    if [ ! -f "$file" ]; then
        echo "  $(c_red 'MISSING')  $file"
        RESULTS+=("MISSING|$label")
        FAILED=$((FAILED + 1))
        return 1
    fi

    timeout "$timeout_s" "$PHP_BIN" "$file" 2>&1 | tail -n 60
    local rc=${PIPESTATUS[0]}

    if [ "$rc" -eq 0 ]; then
        RESULTS+=("PASS|$label")
        PASSED=$((PASSED + 1))
        return 0
    fi

    RESULTS+=("FAIL(rc=$rc)|$label")
    FAILED=$((FAILED + 1))
    return 1
}

# ------------------------------------------------------- engine lifecycle
engine_start() {
    [ "$SKIP_ENGINE" -eq 1 ] && return 0

    if pgrep -f "cron/engine.php --daemon" >/dev/null 2>&1; then
        echo "  $(c_dim 'engine already running — reusing')"
        return 0
    fi

    echo "  starting engine daemon ..."
    "$PHP_BIN" cron/engine.php --daemon >/tmp/avaaitor_engine_test.log 2>&1 &
    ENGINE_PID=$!

    # Wait until the engine reports a live round (max ~12s).
    local i=0
    while [ "$i" -lt 24 ]; do
        sleep 0.5
        local snap
        snap="$("$PHP_BIN" cron/engine.php --status 2>/dev/null)"
        if printf '%s' "$snap" | grep -q '"round_id": *[0-9]'; then
            echo "  $(c_green 'engine ready')"
            return 0
        fi
        i=$((i + 1))
    done

    echo "  $(c_red 'engine did not become ready')"
    return 1
}

engine_stop() {
    if [ -n "$ENGINE_PID" ]; then
        kill -9 "$ENGINE_PID" 2>/dev/null
        ENGINE_PID=""
    fi
    pkill -9 -f "cron/engine.php --daemon" 2>/dev/null
    sleep 0.5
    echo "  engine stopped"
}

# ------------------------------------------------------ gateway lifecycle
gateway_start() {
    [ "$SKIP_ENGINE" -eq 1 ] && return 0

    if "$PHP_BIN" -r 'exit(@fsockopen("127.0.0.1", (int)$argv[1], $e, $s, 1) ? 0 : 1);' "$WS_PORT" 2>/dev/null; then
        echo "  $(c_dim "gateway already listening on :$WS_PORT — reusing")"
        return 0
    fi

    echo "  starting SFS gateway on :$WS_PORT ..."
    "$PHP_BIN" ws/sfs_server.php --host=127.0.0.1 --port="$WS_PORT" \
        >/tmp/avaaitor_gateway_test.log 2>&1 &
    GATEWAY_PID=$!

    local i=0
    while [ "$i" -lt 20 ]; do
        sleep 0.5
        if "$PHP_BIN" -r 'exit(@fsockopen("127.0.0.1", (int)$argv[1], $e, $s, 1) ? 0 : 1);' "$WS_PORT" 2>/dev/null; then
            echo "  $(c_green "gateway ready")"
            return 0
        fi
        i=$((i + 1))
    done

    echo "  $(c_red 'gateway did not start')"
    sed 's/^/           /' /tmp/avaaitor_gateway_test.log 2>/dev/null | tail -n 10
    return 1
}

gateway_stop() {
    if [ -n "$GATEWAY_PID" ]; then
        kill -9 "$GATEWAY_PID" 2>/dev/null
        GATEWAY_PID=""
    fi
    pkill -9 -f "ws/sfs_server.php" 2>/dev/null
    sleep 0.3
}

cleanup() {
    gateway_stop
    engine_stop
}
trap cleanup EXIT INT TERM

# =========================================================== test sequence
echo
echo "AVAAITOR backend test suite"
echo "  php      : $("$PHP_BIN" -r 'echo PHP_VERSION;')"
echo "  backend  : $BACKEND_DIR"
echo "  engine   : $([ "$SKIP_ENGINE" -eq 1 ] && echo 'skipped' || echo 'auto')"

# --- 1. Syntax lint (fast, always first) --------------------------------
banner "0. PHP syntax lint"
LINT_BAD=0
while IFS= read -r f; do
    out="$("$PHP_BIN" -l "$f" 2>&1)"
    if ! printf '%s' "$out" | grep -q "No syntax errors"; then
        echo "  $(c_red 'SYNTAX')  $f"
        printf '%s\n' "$out" | sed 's/^/           /'
        LINT_BAD=$((LINT_BAD + 1))
    fi
done < <(find . -name '*.php' -not -path './vendor/*' -not -path './.ayan_backup/*' -not -path './storage/*')
if [ "$LINT_BAD" -eq 0 ]; then
    echo "  $(c_green 'all PHP files lint clean')"
    RESULTS+=("PASS|0. PHP syntax lint")
    PASSED=$((PASSED + 1))
else
    echo "  $(c_red "$LINT_BAD file(s) with syntax errors")"
    RESULTS+=("FAIL|0. PHP syntax lint")
    FAILED=$((FAILED + 1))
fi

# --- 2. Pure unit tests (no server, no engine) -------------------------
run_suite "1. SFS codec / packet framing"  tests/codec_test.php        60
run_suite "2. SFS protocol / handler map"  tests/sfs_protocol_test.php 60
run_suite "2b. Wallet ledger invariants"   tests/wallet_test.php       60

# --- 3. Engine state machine (needs exclusive DB lock) -----------------
engine_stop
run_suite "3. Engine state machine (live)" tests/engine_live.php      120

# --- 4. End-to-end SFS client (needs engine + ws server) ---------------
if [ "$SKIP_ENGINE" -eq 0 ]; then
    engine_start || true
    gateway_start || true
    run_suite "4. SFS end-to-end integration" tests/sfs_integration_test.php 180
else
    echo
    echo "  $(c_dim 'skipping integration suite (--no-engine)')"
fi

# ============================================================== summary
banner "SUMMARY"
for row in "${RESULTS[@]}"; do
    status="${row%%|*}"
    label="${row#*|}"
    if [ "$status" = "PASS" ]; then
        printf '  %s  %s\n' "$(c_green 'PASS')" "$label"
    else
        printf '  %s  %s  %s\n' "$(c_red 'FAIL')" "$label" "$(c_dim "($status)")"
    fi
done

echo
echo "  passed: $PASSED    failed: $FAILED"
echo

if [ "$FAILED" -eq 0 ]; then
    echo "  $(c_green 'ALL SUITES PASSED')"
    exit 0
fi

echo "  $(c_red 'SOME SUITES FAILED')"
exit 1
