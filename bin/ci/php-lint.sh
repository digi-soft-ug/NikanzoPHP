#!/usr/bin/env bash
# PHP syntax check of every tracked PHP file (fails on the first syntax error; never modifies files).
set -euo pipefail
cd "$(dirname "$0")/../.."
git ls-files -z '*.php' | xargs -0 -n1 -P4 php -l >/dev/null
echo "php lint: $(git ls-files '*.php' | wc -l) files OK"
