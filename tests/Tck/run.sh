#!/usr/bin/env bash
#
# Runs the A2A TCK (JSON-RPC) against tests/Tck/router.php and fails unless the MUST requirements that do not
# pass are exactly the ones listed, with their status, in expected-must-nonpass.txt.
#
# expected-must-nonpass.txt was recorded against https://github.com/a2aproject/a2a-tck at commit
# 5e6f37c2d38eb3d7684686243c34d365c83df49b; another revision may test other requirements.
#
# TCK_DIR (required): an a2a-tck checkout prepared, from inside it, with:
#   uv python install 3.15
#   uv lock --upgrade-package grpcio    # a grpcio with Python 3.15 wheels, instead of a long source build
#   uv sync --python 3.15
#
# Usage: TCK_DIR=/path/to/a2a-tck tests/Tck/run.sh
#
set -euo pipefail

TCK_DIR="${TCK_DIR:?Set TCK_DIR to an a2a-tck checkout prepared with uv sync}"
FIXTURE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WORK_DIR="$(mktemp -d)"
SERVER_LOG="$WORK_DIR/server.log"
PORT="$(php -r '$socket = stream_socket_server("tcp://127.0.0.1:0"); echo parse_url("tcp://" . stream_socket_get_name($socket, false), PHP_URL_PORT);')"
URL="http://127.0.0.1:$PORT"

# The TCK opens concurrent requests (a send while a subscription is open), and each worker serves one at a time.
A2A_TCK_TASKS="$WORK_DIR/tasks" PHP_CLI_SERVER_WORKERS=8 php -S "127.0.0.1:$PORT" "$FIXTURE_DIR/router.php" >"$SERVER_LOG" 2>&1 &
SERVER_PID=$!
trap 'kill "$SERVER_PID" 2>/dev/null || true' EXIT

for _ in $(seq 50); do
    curl -sf "$URL/.well-known/agent-card.json" >/dev/null && break
    sleep 0.1
done

cd "$TCK_DIR"
rm -rf reports
# The exit code of the TCK is not the verdict (some SHOULD tests hard-assert): the report is.
uv run python run_tck.py --sut-host "$URL" --transport jsonrpc -v || true

REPORT="$TCK_DIR/reports/compatibility.json"
if [[ ! -f "$REPORT" ]]; then
    echo "TCK gate FAILED: $REPORT was not written. Server log: $SERVER_LOG"
    exit 1
fi

jq '.summary' "$REPORT"

EXPECTED="$(grep -v -e '^#' -e '^$' "$FIXTURE_DIR/expected-must-nonpass.txt" | sort)"
ACTUAL="$(jq -r '.per_requirement | to_entries[] | select(.value.level == "MUST" and .value.status != "PASS") | "\(.key) \(.value.status)"' "$REPORT" | sort)"

if ! diff <(echo "$EXPECTED") <(echo "$ACTUAL"); then
    echo "TCK gate FAILED: MUST requirements not passing differ from expected-must-nonpass.txt (< expected, > actual)."
    jq -r '.per_requirement | to_entries[] | select(.value.status == "FAIL") | "\(.value.level) \(.key): \(.value.errors | join(" | "))"' "$REPORT"
    echo "Server log: $SERVER_LOG"
    exit 1
fi

kill "$SERVER_PID"
wait "$SERVER_PID" 2>/dev/null || true
rm -rf "$WORK_DIR"
echo "TCK gate passed."
