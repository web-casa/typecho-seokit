#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

echo "=== [L1] PHP Syntax Lint (runtime files) ==="
find Plugin.php PublicAction.php AdminAction.php panel.php Service -type f -name '*.php' -print0 \
    | xargs -0 -n1 -P4 php -l -n | (! grep -v "No syntax errors detected")

echo "=== [L2] Mago Format Check & Lint ==="
command -v mago >/dev/null 2>&1 || { echo "Missing mago binary in PATH." >&2; exit 1; }
mago format --check
mago lint --reporting-format short

echo "=== [L2] PHP_CodeSniffer (PHPCompatibility 7.4-8.6) ==="
vendor/bin/phpcs

echo "=== [L3] Mago Analyze, PHPStan Level 8 & PHPantom ==="
bash scripts/prepare-typecho-cores.sh v1.2.1 v1.3.0 master
mago analyze --reporting-format short --minimum-fail-level error
TYPECHO_CORE_REF=v1.3.0 vendor/bin/phpstan analyse --no-progress
TYPECHO_CORE_REF=master vendor/bin/phpstan analyse --no-progress
command -v phpantom_lsp >/dev/null 2>&1 || { echo "Missing phpantom_lsp binary in PATH." >&2; exit 1; }
phpantom_lsp analyze --severity warning --no-colour

echo "=== [L4] PHPUnit 9.6 (unit, db, security, seo vs v1.2.1, v1.3.0, master) ==="
for core in v1.2.1 v1.3.0 master; do
    echo "--- Running PHPUnit against Typecho ${core} ---"
    TYPECHO_CORE_REF="$core" vendor/bin/phpunit
done

echo "=== [L5] Clean Release Artifact Gate ==="
bash scripts/build-release.sh

AUDITOR=""
if [[ -f /home/ivmm/typecho/typecho-qa-kit/src/tqa/scripts/audit_typecho_plugin.py ]]; then
    AUDITOR="/home/ivmm/typecho/typecho-qa-kit/src/tqa/scripts/audit_typecho_plugin.py"
elif [[ -f /home/ivmm/.agents/skills/typecho-plugin-dev/scripts/audit_typecho_plugin.py ]]; then
    AUDITOR="/home/ivmm/.agents/skills/typecho-plugin-dev/scripts/audit_typecho_plugin.py"
fi
if [[ -n "$AUDITOR" ]]; then
    echo "=== [Audit] Static Pre-Flight Plugin Audit ==="
    python3 "$AUDITOR" "$ROOT" --plugin-name SEOKit
fi

echo "=== ALL 5 LOCAL QA LAYERS PASSED ==="
