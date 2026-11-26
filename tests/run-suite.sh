#!/usr/bin/env bash
# Runs every test in tests/*.php once and writes one log per test plus summary.tsv.
#
# Usage: tests/run-suite.sh OUT_DIR [tests/name.php ...]
#
# Exit-code contract of every test file:
#   0  = PASS
#   77 = NOT RUN (a database, setting or extension the test needs is missing; the test prints "SKIP: <reason>")
#   any other code = FAIL
# summary.tsv columns: test, STATUS (PASS / FAIL / NOT RUN), exit code, seconds, last output line.
#
# Settings come from the environment or from SUITE_ENV_FILE, a shell file kept OUTSIDE the repository
# (DSNs, users, passwords, local paths). Never commit DSNs or credentials. Recognised keys:
#   SUITE_PHP                PHP binary for the tests (default: php on PATH)
#   SUITE_PHP_ZIP            PHP binary with the ZipArchive extension, used for the tests in ZIP_TESTS below
#   SUITE_TIMEOUT            seconds per test (default 900)
#   SUITE_ARGS_<name>        extra arguments for one test; <name> = file name without .php, '-' replaced by '_'
#                            (for example SUITE_ARGS_payment_fee_setup_ui_r1_rendered_markup="--dir=D:/snapshots")
#   SUITE_ENV_<name>         extra KEY=VALUE settings (space-separated) for one test only, same <name> rule
#                            (for example settings that would change other tests if set for the whole run)
#   plus the test settings themselves (ACADEMIC_TERM_TEST_*, FEE_SETUP_TEST_*, MANAGED_BILLING_TEST_*, ...).
# SUITE_ENV_FILE, when set, must be a readable file outside the repository; otherwise the runner refuses (exit 2).
# Set-up scripts (setup-*.php, seed-*.php) are not tests and are never run here.
# Deployment preflights (*-preflight.php) are GATES, not tests (review RR-1): they are never run by the suite, only on
# purpose on the deployment host, where their failing exit codes block a deployment. The runner lists them as skipped.
# Requires bash 4.4 or newer (empty arrays are expanded under `set -u`; Git Bash 5.x is fine).
set -u
if [ -n "${SUITE_ENV_FILE:-}" ] && { [ ! -f "$SUITE_ENV_FILE" ] || [ ! -r "$SUITE_ENV_FILE" ]; }; then
  echo "REFUSED: SUITE_ENV_FILE is set but is not a readable file: $SUITE_ENV_FILE" >&2
  exit 2
fi
OUT=${1:?usage: tests/run-suite.sh OUT_DIR [tests/name.php ...]}
shift
REPO=$(cd "$(dirname "$0")/.." && pwd)
if [ -n "${SUITE_ENV_FILE:-}" ]; then
  case "$(cd "$(dirname "$SUITE_ENV_FILE")" && pwd)/" in
    "$REPO"/*) echo "REFUSED: SUITE_ENV_FILE must live outside the repository." >&2; exit 2 ;;
  esac
  set -a; . "$SUITE_ENV_FILE"; set +a
fi
PHP=${SUITE_PHP:-php}
PHP_ZIP=${SUITE_PHP_ZIP:-$PHP}
TIMEOUT=${SUITE_TIMEOUT:-900}
ZIP_TESTS=" payment-xlsx-failure-regression "   # need ZipArchive (the lab PHP build has none)

mkdir -p "$OUT"
cd "$REPO" || exit 2
if [ $# -gt 0 ]; then FILES=("$@"); else FILES=(tests/*.php); fi
SUMMARY="$OUT/summary.tsv"
: > "$SUMMARY"
pass=0; fail=0; notrun=0
gates=()
for f in "${FILES[@]}"; do
  n=$(basename "$f" .php)
  case "$n" in setup-*|seed-*) continue ;; esac
  case "$n" in *-preflight) gates+=("$n"); continue ;; esac
  bin=$PHP
  case "$ZIP_TESTS" in *" $n "*) bin=$PHP_ZIP ;; esac
  argsVar="SUITE_ARGS_${n//-/_}"
  args=()
  [ -n "${!argsVar:-}" ] && read -r -a args <<< "${!argsVar}"
  envVar="SUITE_ENV_${n//-/_}"
  extraEnv=()
  [ -n "${!envVar:-}" ] && read -r -a extraEnv <<< "${!envVar}"
  start=$(date +%s)
  env "${extraEnv[@]}" timeout "$TIMEOUT" "$bin" "$f" "${args[@]}" > "$OUT/$n.log" 2>&1
  rc=$?
  secs=$(( $(date +%s) - start ))
  case $rc in
    0) status=PASS; pass=$((pass + 1)) ;;
    77) status="NOT RUN"; notrun=$((notrun + 1)) ;;
    *) status=FAIL; fail=$((fail + 1)) ;;
  esac
  last=$(grep -v '^[[:space:]]*$' "$OUT/$n.log" | tail -1 | tr -d '\r' | cut -c1-200)
  printf '%s\t%s\t%s\t%ss\t%s\n' "$n" "$status" "$rc" "$secs" "$last" >> "$SUMMARY"
  printf '%-70s %-8s (exit %s, %ss)\n' "$n" "$status" "$rc" "$secs"
done
if [ ${#gates[@]} -gt 0 ]; then
  echo "SKIPPED GATES (deployment preflights, never run by the suite; run them on the deployment host): ${gates[*]}"
else
  echo "SKIPPED GATES: none"
fi
echo "TOTAL: $((pass + fail + notrun)) tests: $pass PASS, $fail FAIL, $notrun NOT RUN. Logs: $OUT"
[ "$fail" -eq 0 ]
