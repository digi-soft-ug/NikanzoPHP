# PHP code quality (DigiSoft standard) - NikanzoPHP core

Every push is checked per outgoing commit by `bin/ci/quality-gate.sh` (installed as the repository-local pre-push hook: `bash bin/ci/install-hooks.sh`):

| Check | Tool | Notes |
|---|---|---|
| composer validate --strict | Composer 2 | |
| PHP lint | php -l | all tracked PHP files |
| Code style | PHP-CS-Fixer (check only) | `.php-cs-fixer.dist.php`; locked in `tools/php-cs-fixer/composer.lock` |
| Static analysis | PHPStan **level max**, **no baseline, no excludes** | `phpstan.neon.dist`; src/ and tests/ both measured |
| Tests | PHPUnit | whole suite (no external service needed) incl. real-process FileCache concurrency smoke test |
| Secrets | `bin/ci/secret-scan.sh` | tracked files |

The gate runs in a disposable worktree of exactly that commit, fails closed, never fixes or baselines anything and has no bypass switch.
Locally: `composer quality`. Workforce profile: `nikanzophp-core`.

## Dependency model
`composer.lock` (application lock with dev tools) is committed and part of the evidence. `tools/php-cs-fixer/composer.lock` pins PHP-CS-Fixer 3.95.x and PHPStan 2.4.x for the gate; PHPStan from the project's own dev dependencies is preferred when present.

## Limits (stated, not hidden)
- `FileCacheConcurrencyTest` is a smoke test; a mutation check showed it does not detect a non-atomic write path. Atomicity rests on `rename(2)` semantics; no crash durability (fsync) is claimed.
- PHPStan analyses the demo application (`src/Application`, `src/Domain`, billing) together with the library; both are measured, none excluded.
