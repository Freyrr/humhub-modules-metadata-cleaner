#!/bin/sh
# Installs a HumHub source checkout with its development dependencies
# (Codeception) for the tests. Used by the Dockerfile of the test runner.
#
#   install-humhub.sh <version> <directory>
#
# <version> is a tag (v1.19.6), a branch (develop, master), or "latest" for
# the highest stable release tag.
set -e

version=$1
dir=$2
repo=https://github.com/humhub/humhub.git

if [ "$version" = "latest" ]; then
    version=$(git ls-remote --tags --refs "$repo" 'v*' | sed 's|.*refs/tags/||' \
        | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1)
    echo "Latest HumHub release: $version"
fi

git clone --depth 1 --branch "$version" "$repo" "$dir"
cd "$dir"
composer install --no-interaction --no-progress
mkdir -p protected/runtime uploads assets
