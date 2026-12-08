#!/usr/bin/env bash
# Secret scan over TRACKED files (no network, no third-party action). Fails on private keys and well-known live credential formats.
# A deliberate, harmless occurrence (a documented example) may carry the marker `ci-allow-secret` on the same line.
set -u
cd "$(dirname "$0")/../.."
fail=0
scan() { # name, extended regex
  local hits
  hits=$(git grep -nIE -e "$2" -- . ':!composer.lock' ':!*.xsd' ':!resources/schemas' ':!docs/integrations/fixtures' | grep -v 'ci-allow-secret' || true)
  if [ -n "$hits" ]; then
    echo "::error::secret-scan: $1"; echo "$hits" | cut -c1-160 | head -20; fail=1
  fi
}
scan "private key block"            '-----BEGIN ((RSA|EC|DSA|OPENSSH|PGP) )?PRIVATE KEY'
scan "AWS access key id"            'AKIA[0-9A-Z]{16}'
scan "Stripe live secret/restricted key" '(sk|rk)_live_[0-9A-Za-z]{16,}'
scan "GitHub token"                 '(ghp|gho|ghs|ghu|github_pat)_[0-9A-Za-z_]{30,}'
scan "Slack token"                  'xox[baprs]-[0-9A-Za-z-]{10,}'
scan "Google API key"               'AIza[0-9A-Za-z_-]{35}'
scan "OpenRouter/OpenAI-style key"  '(sk-or-v1|sk-proj)-[0-9A-Za-z_-]{20,}'
scan "Hub API key with body"        'dsh_[A-Za-z0-9_-]{43}'
scan "partner API key with body"    'dse_[A-Za-z0-9_-]{32,}'
scan "webhook signing secret"       'whsec_[0-9a-f]{40,}'
# tracked environment files must hold no values
tracked=$(git ls-files | grep -E '(^|/)\.env($|\.)' | grep -v '\.example$' || true)
if [ -n "$tracked" ]; then echo "::error::secret-scan: tracked env file(s): $tracked"; fail=1; fi
[ "$fail" = 0 ] && echo "secret-scan: clean"
exit "$fail"
