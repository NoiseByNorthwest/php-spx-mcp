#!/usr/bin/env bash
# Regenerates the SPX test profiles, see README.md.
set -euo pipefail

if [ $# -lt 1 ] || [ $# -gt 2 ]; then
    echo "Usage: $0 <php-spx repository> [<commit>]" >&2
    exit 1
fi

PROFILES_DIR=$(cd "$(dirname "$0")" && pwd)
SPX_REPO=$1
SPX_COMMIT=$(git -C "$SPX_REPO" rev-parse --verify "${2:-HEAD}^{commit}")
# The tests expect this path in the report (command line and phar:// file names).
COMPOSER=/usr/local/bin/composer

if [ ! -f "$COMPOSER" ]; then
    echo "$COMPOSER not found" >&2
    exit 1
fi

if php -m | grep -qx SPX; then
    echo "SPX is already loaded by the PHP configuration, the builds below would not be used" >&2
    exit 1
fi

WORK_DIR=$(mktemp -d)
trap 'rm -rf "$WORK_DIR"' EXIT

build_spx() {
    local build_dir=$1
    shift
    mkdir "$build_dir"
    git -C "$SPX_REPO" archive "$SPX_COMMIT" | tar -x -C "$build_dir"
    (
        cd "$build_dir"
        phpize > /dev/null
        ./configure "$@" > /dev/null
        make -j"$(getconf _NPROCESSORS_ONLN)" > /dev/null
    )
}

echo "Building SPX $SPX_COMMIT"
build_spx "$WORK_DIR/spx-zstd" --with-spx-zstd
build_spx "$WORK_DIR/spx-gzip" --without-spx-zstd

cp -R "$PROFILES_DIR/project" "$WORK_DIR/project"
cd "$WORK_DIR/project"

export COMPOSER_HOME="$WORK_DIR/composer-home"
export COMPOSER_CACHE_DIR="$WORK_DIR/composer-cache"
export COMPOSER_DISABLE_NETWORK=1

"$COMPOSER" update --no-install --no-interaction --quiet

mkdir "$WORK_DIR/reports"

profile() {
    rm -rf vendor
    SPX_ENABLED=1 SPX_REPORT=full SPX_AUTO_START=1 SPX_BUILTINS=1 \
        php -d extension="$WORK_DIR/$1/modules/spx.so" -d spx.data_dir="$WORK_DIR/reports" \
        "$COMPOSER" install --no-interaction --no-progress
}

profile spx-zstd
# the find_reports tests filter on the time between the two reports
sleep 10
profile spx-gzip

for suffix in .txt.zst .txt.gz; do
    if [ "$(find "$WORK_DIR/reports" -name "*$suffix" | wc -l)" -ne 1 ]; then
        echo "Expected one $suffix report in $WORK_DIR/reports" >&2
        ls -l "$WORK_DIR/reports" >&2
        exit 1
    fi
done

rm -f "$PROFILES_DIR"/spx-full-*
cp "$WORK_DIR"/reports/spx-full-* "$PROFILES_DIR/"

echo
echo "SPX commit: $SPX_COMMIT"
php -r 'echo "PHP ", PHP_VERSION, "\n";'
"$COMPOSER" --version --no-interaction
ls -l "$PROFILES_DIR"/spx-full-*
