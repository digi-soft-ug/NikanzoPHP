#!/usr/bin/env bash
# Installs the committed hooks for THIS clone only (core.hooksPath is a local setting; global Git configuration is not touched).
set -euo pipefail
cd "$(dirname "$0")/../.."
cur="$(git config --local --get core.hooksPath || true)"
[ -z "$cur" ] || [ "$cur" = .githooks ] || { echo "core.hooksPath is already '$cur': review it before replacing" >&2; exit 1; }
[ -z "$(ls .git/hooks 2>/dev/null | grep -v '\.sample$' || true)" ] || echo "note: existing hooks in .git/hooks stay but are not used while core.hooksPath=.githooks; review them" >&2
git config --local core.hooksPath .githooks
echo "hooks installed: core.hooksPath=.githooks"
