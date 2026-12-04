#!/bin/sh

set -eu

if [ "$#" -ne 1 ]; then
    echo 'Usage: sh tools/package.sh OUTPUT.tar.gz' >&2
    exit 1
fi

plugin_dir=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
staging_dir=$(mktemp -d)
trap 'rm -rf "$staging_dir"' EXIT
package_dir="$staging_dir/thoth"
mkdir "$package_dir"

tar -C "$plugin_dir" -cf "$staging_dir/source.tar" \
    --exclude='./.*' --exclude='./*.tar.gz' \
    --exclude='./AGENTS.md' --exclude='./CLAUDE.md' --exclude='./auditoria' \
    --exclude='./tests' --exclude='./cypress' --exclude='./playwright.config.js' \
    --exclude='./package.json' --exclude='./package-lock.json' \
    --exclude='./vite.config.js' --exclude='./i18nExtractKeys.vite.js' \
    --exclude='./node_modules' --exclude='./vendor' --exclude='./vendor-scoped' \
    --exclude='./tools/php-scoper/vendor' .
tar -C "$package_dir" -xf "$staging_dir/source.tar"

composer install --no-dev --no-plugins --no-interaction --prefer-dist --no-progress --working-dir="$package_dir"
test -s "$package_dir/vendor-scoped/vendor/scoper-autoload.php"
rm -rf "$package_dir/vendor" "$package_dir/tools/php-scoper/vendor"

tar -C "$staging_dir" -czf "$1" thoth
