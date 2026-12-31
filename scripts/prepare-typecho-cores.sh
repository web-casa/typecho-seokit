#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CACHE_DIR="${TYPECHO_CORES_DIR:-${ROOT}/.cache/typecho-cores}"
SIBLING_CACHE="/home/ivmm/typecho/sitemap/.cache/typecho-cores"

REFS=("$@")
if [[ ${#REFS[@]} -eq 0 ]]; then
    REFS=(v1.2.1 v1.3.0 master)
fi

mkdir -p "$CACHE_DIR"

link_plugin() {
    local target="$1"
    mkdir -p "${target}/usr/plugins"
    ln -sfn "$ROOT" "${target}/usr/plugins/SEOKit"
}

download_ref() {
    local ref="$1"
    local target="${CACHE_DIR}/${ref}"

    if [[ -f "${target}/var/Typecho/Common.php" ]]; then
        link_plugin "$target"
        echo "[cores] cached: ${ref}"
        return 0
    fi

    if [[ -d "${SIBLING_CACHE}/${ref}" && -f "${SIBLING_CACHE}/${ref}/var/Typecho/Common.php" ]]; then
        echo "[cores] reusing local sibling core copy: ${ref}"
        cp -a "${SIBLING_CACHE}/${ref}" "$target"
        rm -f "${target}/usr/plugins/SitemapExpert"
        link_plugin "$target"
        return 0
    fi

    echo "[cores] downloading typecho/typecho@${ref} ..."
    local tmp_dir
    tmp_dir="$(mktemp -d "${CACHE_DIR}/.tmp-${ref}-XXXXXX")"
    trap 'rm -rf "$tmp_dir"' RETURN

    local pinned_sha=""
    case "$ref" in
        v1.2.1) pinned_sha="${TYPECHO_SHA_V121:-}" ;;
        v1.3.0) pinned_sha="${TYPECHO_SHA_V130:-}" ;;
        master) pinned_sha="${TYPECHO_SHA_MASTER:-}" ;;
    esac

    local sha="$pinned_sha"
    if [[ -z "$sha" ]] && command -v curl >/dev/null 2>&1; then
        sha="$(curl -fsSL "https://api.github.com/repos/typecho/typecho/commits/${ref}" | python3 -c 'import sys,json; print(json.load(sys.stdin)["sha"])' 2>/dev/null || true)"
    fi
    local archive_ref="${sha:-$ref}"
    curl -fsSL "https://codeload.github.com/typecho/typecho/tar.gz/${archive_ref}" | tar -xz -C "$tmp_dir" --strip-components=1

    if [[ ! -f "${tmp_dir}/var/Typecho/Common.php" ]]; then
        echo "[cores] ERROR: invalid archive for ${ref}" >&2
        exit 1
    fi

    echo "${sha:-$ref}" > "${tmp_dir}/.typecho-ref-sha"
    rm -rf "$target"
    mv "$tmp_dir" "$target"
    link_plugin "$target"
    echo "[cores] ready: ${ref} (${sha:-$ref})"
}

for ref in "${REFS[@]}"; do
    download_ref "$ref"
done
