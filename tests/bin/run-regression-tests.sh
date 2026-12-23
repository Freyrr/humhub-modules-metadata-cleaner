#!/bin/sh
# Regression tests of the module on several HumHub versions, in Docker.
# For each HumHub version:
#   1. unit and functional suites on a fresh install (schema, queries,
#      permissions, upload, existing files job)
#   2. update test from the previous release of the module (or from every
#      release with MODULE_FROM=all)
# Then the update test of HumHub and module together: the previous module
# release on the oldest HumHub version, updated to the newest one.
#
#   tests/bin/run-regression-tests.sh                   v1.19.0, latest, develop
#   tests/bin/run-regression-tests.sh v1.19.6 develop   only these
#   MODULE_FROM=all tests/bin/run-regression-tests.sh   every module release
#
# "latest" is the newest stable HumHub release, "develop" the next version
# under development: a failure there is an early warning, before release.
# Run from anywhere. Exit status: 0 when every run passed.
cd "$(dirname "$0")/../.." || exit 1
COMPOSE="docker compose -f tests/docker-compose.test.yml"
MODULE_FROM=${MODULE_FROM:-previous}
# "latest" and branches are fetched again once a day.
export CACHE_KEY=${CACHE_KEY:-$(date +%Y-%m-%d)}

if [ "$#" -eq 0 ]; then
    set -- v1.19.0 latest develop
fi
oldest=$1
for last; do :; done
newest=$last

failed=""
run() {
    label=$1
    shift
    echo
    echo "##### $label"
    if $COMPOSE run --rm --build tests "$@"; then
        echo "##### PASSED: $label"
    else
        echo "##### FAILED: $label"
        failed="$failed
  $label"
    fi
    $COMPOSE down -v > /dev/null 2>&1
}

for version in "$@"; do
    export HUMHUB_VERSION=$version
    unset HUMHUB_FROM
    run "HumHub $version: unit and functional suites" unit,functional
    run "HumHub $version: update of the module from $MODULE_FROM" upgrade "$MODULE_FROM"
done

if [ "$oldest" != "$newest" ]; then
    export HUMHUB_VERSION=$newest
    export HUMHUB_FROM=$oldest
    run "Update of HumHub $oldest to $newest with the module from $MODULE_FROM" upgrade "$MODULE_FROM"
fi

echo
if [ -n "$failed" ]; then
    echo "Failed:$failed"
    exit 1
fi
echo "All regression tests passed."
