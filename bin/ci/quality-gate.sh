#!/usr/bin/env bash
# DigiSoft PHP quality gate for ONE exact commit (shared by .githooks/pre-push and `composer quality`).
#   usage: bin/ci/quality-gate.sh <commit-ish>
# Runs, in a disposable worktree of exactly that commit (never in the developer's dirty checkout):
#   composer validate · php -l · PHP-CS-Fixer (check only) · PHPStan · repo extra checks (secret scan, ...) · tests evidence
# Fails closed: a missing tool, missing/invalid configuration, stale vendor or missing test evidence is a FAILURE, never a skip.
# Never modifies source files, never regenerates baselines. Evidence is reused only when every input hash is identical.
# Config: .githooks/quality.conf (bash). Exit: 0 pass · 1 check failed · 2 gate cannot run (fail closed).
set -uo pipefail
ROOT="$(git rev-parse --show-toplevel)" || exit 2
cd "$ROOT"
CONF="$ROOT/.githooks/quality.conf"
[ -f "$CONF" ] || { echo "quality-gate: .githooks/quality.conf missing (fail closed)" >&2; exit 2; }
# shellcheck disable=SC1090
. "$CONF"
: "${QUALITY_PHP_IMAGE:?}" "${QUALITY_COMPOSER_IMAGE:?}" "${TOOLS_DIR:?}" "${LOCK_FILES:?}" "${GATE_PROFILE:?}"
VENDOR_DIR="${QUALITY_VENDOR_DIR:-$ROOT/vendor}"
TOOLS_VENDOR_DIR="${QUALITY_TOOLS_VENDOR_DIR:-$ROOT/$TOOLS_DIR/vendor}"
EVID_DIR="$(git rev-parse --git-common-dir)/quality-evidence"
die() { echo "quality-gate: $*" >&2; exit 2; }
fail() { echo "quality-gate FAILED: $*" >&2; FAILED=1; }
[ $# -eq 1 ] || die "usage: quality-gate.sh <commit-ish>"
SHA="$(git rev-parse --verify "$1^{commit}" 2>/dev/null)" || die "unknown commit: $1"
command -v docker >/dev/null || die "docker not available (the pinned PHP image is required)"
docker image inspect "$QUALITY_PHP_IMAGE" >/dev/null 2>&1 || die "PHP image $QUALITY_PHP_IMAGE not present locally"
docker image inspect "$QUALITY_COMPOSER_IMAGE" >/dev/null 2>&1 || die "Composer image $QUALITY_COMPOSER_IMAGE not present locally"
# PHPStan comes from the application's locked dev dependencies, or (repositories that must not change their app lock) from the isolated tools project
if [ -e "$VENDOR_DIR/bin/phpstan" ]; then STAN_IN=vendor/bin/phpstan; STAN_HOST="$VENDOR_DIR/bin/phpstan"
elif [ -e "$TOOLS_VENDOR_DIR/bin/phpstan" ]; then STAN_IN="$TOOLS_DIR/vendor/bin/phpstan"; STAN_HOST="$TOOLS_VENDOR_DIR/bin/phpstan"
else die "PHPStan missing: run composer install (vendor/bin/phpstan) or composer install --working-dir=$TOOLS_DIR"; fi
[ -e "$TOOLS_VENDOR_DIR/bin/php-cs-fixer" ] || die "PHP-CS-Fixer missing: run composer install --working-dir=$TOOLS_DIR"
for f in .php-cs-fixer.dist.php phpstan.neon.dist; do git cat-file -e "$SHA:$f" 2>/dev/null || die "$f is not part of commit ${SHA:0:12} (fail closed)"; done

h() { git show "$SHA:$1" 2>/dev/null | sha256sum | cut -d' ' -f1; }
# installed dependencies must be the ones the commit locks (the checkout's lock files are what vendor/ was installed from)
for f in $LOCK_FILES; do
  [ "$(h "$f")" = "$(sha256sum "$ROOT/$f" 2>/dev/null | cut -d' ' -f1)" ] || die "$f of commit ${SHA:0:12} differs from the installed one: run composer install for that commit first"
done

php_run() { docker run --rm --pull never --user "$(id -u):$(id -g)" -v "$WT:/app" -v "$VENDOR_DIR:/app/vendor:ro" -v "$TOOLS_VENDOR_DIR:/app/$TOOLS_DIR/vendor:ro" -w /app "$QUALITY_PHP_IMAGE" php "$@"; }
CSV="$(docker run --rm --pull never --user "$(id -u):$(id -g)" -v "$TOOLS_VENDOR_DIR:/t:ro" "$QUALITY_PHP_IMAGE" php /t/bin/php-cs-fixer --version 2>/dev/null | head -1)"
STV="$(docker run --rm --pull never --user "$(id -u):$(id -g)" -v "$VENDOR_DIR:/app/vendor:ro" -v "$TOOLS_VENDOR_DIR:/app/$TOOLS_DIR/vendor:ro" -w /app "$QUALITY_PHP_IMAGE" php "$STAN_IN" --version 2>/dev/null | head -1)"
[ -n "$CSV" ] || die "PHP-CS-Fixer does not run (fail closed)"
[ -n "$STV" ] || die "PHPStan does not run (fail closed)"
PHPV="$(docker run --rm --pull never "$QUALITY_PHP_IMAGE" php -r 'echo PHP_VERSION;')"
IMG="$(docker image inspect -f '{{.Id}}' "$QUALITY_PHP_IMAGE")"
KEYSRC="$SHA|$(for f in $LOCK_FILES .php-cs-fixer.dist.php phpstan.neon.dist phpstan-baseline.neon .githooks/quality.conf bin/ci/quality-gate.sh; do echo "$f=$(h "$f")"; done)|$CSV|$STV|$PHPV|$IMG|$GATE_PROFILE"
KEY="$(printf '%s' "$KEYSRC" | sha256sum | cut -d' ' -f1)"
mkdir -p "$EVID_DIR"
if [ -f "$EVID_DIR/$KEY.pass" ]; then echo "quality-gate: PASS (reused evidence $KEY for ${SHA:0:12}: same commit, locks, configs, tool versions, image)"; exit 0; fi

WT="$(mktemp -d "${TMPDIR:-/tmp}/qg-XXXXXX")"
cleanup() { git -C "$ROOT" worktree remove --force "$WT" >/dev/null 2>&1 || rm -rf "$WT"; git -C "$ROOT" worktree prune >/dev/null 2>&1 || true; }
trap cleanup EXIT
rmdir "$WT"; git worktree add -q --detach "$WT" "$SHA" || die "cannot create the exact-commit worktree"
[ "$(git -C "$WT" rev-parse HEAD)" = "$SHA" ] || die "tested tree is not the outgoing commit"
mkdir -p "$WT/vendor" "$WT/$TOOLS_DIR/vendor" "$WT/var"
FAILED=0
LOG="$EVID_DIR/$KEY.log"; : > "$LOG"
step() { local name="$1"; shift; local t0; t0=$(date +%s); if "$@" >>"$LOG" 2>&1; then echo "  ok   $name ($(( $(date +%s) - t0 ))s)"; else echo "  FAIL $name ($(( $(date +%s) - t0 ))s) - see $LOG" >&2; tail -n 15 "$LOG" >&2; FAILED=1; fi; }

echo "quality-gate: ${SHA:0:12} | $CSV | $STV | php $PHPV"
step composer_validate docker run --rm --pull never --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp -v "$WT:/app" -w /app "$QUALITY_COMPOSER_IMAGE" composer validate --no-check-publish ${COMPOSER_VALIDATE_STRICT---strict}
step php_lint docker run --rm --pull never --user "$(id -u):$(id -g)" -v "$WT:/app" -w /app "$QUALITY_PHP_IMAGE" sh -c "find . -name '*.php' -not -path './vendor/*' -not -path './$TOOLS_DIR/vendor/*' -not -path './var/*' -print0 | xargs -0 -n1 -P4 php -l >/dev/null"
step php_cs_fixer php_run "$TOOLS_DIR/vendor/bin/php-cs-fixer" fix --dry-run --diff --allow-risky=${CS_ALLOW_RISKY:-no} --using-cache=no --config=.php-cs-fixer.dist.php
step phpstan php_run "$STAN_IN" analyse --no-progress --memory-limit="${PHPSTAN_MEMORY:-2G}" --configuration=phpstan.neon.dist
while IFS= read -r c; do [ -n "$c" ] && step "$c" bash -c "cd '$WT' && $c"; done <<< "${EXTRA_CHECKS:-}"
# tests: with TEST_COMMAND (quality.conf) the suite runs here, in the exact-commit worktree, on the pinned image;
# otherwise the evidence is a local_pass Local Quality Gate record for this exact commit + profile.
if [ -n "${TEST_COMMAND:-}" ]; then
  # shellcheck disable=SC2086
  step tests php_run $TEST_COMMAND
else
step tests_evidence bash -c '
  idx="${DIGISOFT_GATE_INDEX:-$HOME/local-ai-agent/logs/quality-gates/index.jsonl}"
  [ -f "$idx" ] || { echo "no gate index at $idx"; exit 1; }
  python3 - "$idx" "$1" "$2" <<PY
import json,sys
idx,sha,prof=sys.argv[1:4]
ok=[json.loads(l) for l in open(idx) if l.strip()]
ok=[r for r in ok if r.get("commit")==sha and r.get("profile")==prof and r.get("verification_status")=="local_pass"]
print("gate records:",[r["gate_id"] for r in ok]); sys.exit(0 if ok else 1)
PY' _ "$SHA" "$GATE_PROFILE"
fi
# the check run must not have modified any tracked file
[ -z "$(git -C "$WT" status --porcelain --untracked-files=no)" ] || fail "a quality step modified tracked files (checks must be read-only)"

if [ "$FAILED" = 0 ]; then date -u +%FT%TZ > "$EVID_DIR/$KEY.pass"; echo "quality-gate: PASS ${SHA:0:12} (evidence $KEY)"; exit 0; fi
echo "quality-gate: REFUSED ${SHA:0:12}. Fix the findings, commit, push again (no auto-fix, no bypass)." >&2
exit 1
