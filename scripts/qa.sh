#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

echo "=== [L1] PHP Syntax Lint (runtime files) ==="
find Plugin.php PublicAction.php AdminAction.php panel.php Service -type f -name '*.php' -print0 \
    | xargs -0 -n1 -P4 php -l -n | (! grep -v "No syntax errors detected")

echo "=== [L2] PHP-CS-Fixer (PSR-12 dry-run) ==="
vendor/bin/php-cs-fixer fix --dry-run --diff

echo "=== [L2] PHP_CodeSniffer (PSR-12 + PHPCompatibility 7.4-8.6) ==="
vendor/bin/phpcs

echo "=== [L3] PHPStan Level 8 (strict rules vs v1.3.0 & master) ==="
bash scripts/prepare-typecho-cores.sh v1.2.1 v1.3.0 master
TYPECHO_CORE_REF=v1.3.0 vendor/bin/phpstan analyse --no-progress
TYPECHO_CORE_REF=master vendor/bin/phpstan analyse --no-progress

echo "=== [L4] PHPUnit 9.6 (unit, db, security, seo vs v1.2.1, v1.3.0, master) ==="
for core in v1.2.1 v1.3.0 master; do
    echo "--- Running PHPUnit against Typecho ${core} ---"
    TYPECHO_CORE_REF="$core" vendor/bin/phpunit
done

echo "=== [L5] Clean Release Artifact Gate ==="
bash scripts/build-release.sh

if [[ -f /home/ivmm/.agents/skills/typecho-plugin-dev/scripts/audit_typecho_plugin.py ]]; then
    echo "=== [Audit] Static Pre-Flight Plugin Audit ==="
    python3 /home/ivmm/.agents/skills/typecho-plugin-dev/scripts/audit_typecho_plugin.py "$ROOT"
fi

echo "=== ALL LOCAL QA LAYERS PASSED ==="
