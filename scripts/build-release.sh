#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST_DIR="$ROOT/dist"
STAGE_DIR="$(mktemp -d)"
VERIFY_DIR=""
cleanup() {
    rm -rf "$STAGE_DIR"
    if [[ -n "$VERIFY_DIR" ]]; then
        rm -rf "$VERIFY_DIR"
    fi
}
trap cleanup EXIT

mkdir -p "$DIST_DIR"
PLUGIN_STAGE="$STAGE_DIR/SEOKit"
mkdir -p "$PLUGIN_STAGE"

cp "$ROOT/Plugin.php" "$ROOT/PublicAction.php" "$ROOT/AdminAction.php" "$ROOT/panel.php" "$ROOT/LICENSE" "$PLUGIN_STAGE/"
cp -r "$ROOT/Service" "$PLUGIN_STAGE/Service"
cp -r "$ROOT/assets" "$PLUGIN_STAGE/assets"

ZIP_PATH="$DIST_DIR/SEOKit.zip"
rm -f "$ZIP_PATH"

python3 - "$STAGE_DIR" "$ZIP_PATH" <<'PY'
import os, sys, zipfile

stage_dir, zip_path = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(zip_path, "w", compression=zipfile.ZIP_DEFLATED) as zf:
    for root, dirs, files in os.walk(stage_dir):
        dirs.sort()
        for name in sorted(files):
            full = os.path.join(root, name)
            rel = os.path.relpath(full, stage_dir)
            zf.write(full, rel)
PY

# Strict artifact hygiene gate (aligned with Typecho official CI).
BAD_LIST="$(python3 - "$ZIP_PATH" <<'PY'
import re, sys, zipfile
forbidden = re.compile(r"(^|/)(vendor|tests|stubs|scripts|docs|\.git|\.github|\.cache|dist|node_modules)/|composer\.(json|lock)|phpunit|phpstan|phpcs|mago\.toml|mago-baseline|\.phpantom\.toml|\.php-cs-fixer")
with zipfile.ZipFile(sys.argv[1]) as zf:
    names = zf.namelist()
    bad = [n for n in names if forbidden.search(n)]
    if bad:
        print("\n".join(bad))
        sys.exit(1)
    required = [
        "SEOKit/Plugin.php",
        "SEOKit/PublicAction.php",
        "SEOKit/AdminAction.php",
        "SEOKit/panel.php",
        "SEOKit/Service/WriteOnlyPassword.php",
        "SEOKit/assets/admin.css",
        "SEOKit/assets/editor.js",
    ]
    missing = [r for r in required if r not in names]
    if missing:
        print("MISSING: " + ", ".join(missing))
        sys.exit(1)
    print(f"OK: {len(names)} files verified in {sys.argv[1]}")
PY
)"
echo "[build] $BAD_LIST"

VERIFY_DIR="$(mktemp -d)"
python3 -c 'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])' "$ZIP_PATH" "$VERIFY_DIR"
find "$VERIFY_DIR" -type f -name '*.php' -print0 | xargs -0 -n1 -P4 php -l -n | (! grep -v "No syntax errors detected")
echo "[build] artifact syntax verification passed: $ZIP_PATH"
