#!/bin/sh
# Runs the HumHub-bound tests of the module inside the test runner
# container. Arguments are passed to codecept, for example:
#   run-humhub-tests functional LogPrivacyCest
# Without arguments both suites run: unit,functional.
#
#   run-humhub-tests cleaners      the cleaner suite (no HumHub, no database)
#   run-humhub-tests upgrade [tag] update test from an earlier version of the
#                                  module, see tests/humhub-tests/upgrade.sh
#
# Outside Docker, HUMHUB_PATH and MODULE_PATH give the HumHub checkout and
# the module (defaults /humhub and /module); the database is the one of the
# HumHub test configuration (127.0.0.1, root/root, humhub_test).
set -e

HUMHUB=${HUMHUB_PATH:-/humhub}
MODULE=${MODULE_PATH:-/module}

# The cleaner suite needs no HumHub and no database.
if [ "$1" = "cleaners" ]; then
    shift
    cd "$MODULE/tests"
    exec "$HUMHUB/protected/vendor/bin/codecept" run cleaners -c codeception.cleaners.yml "$@"
fi

if [ "$1" = "upgrade" ]; then
    shift
    exec sh "$MODULE/tests/humhub-tests/upgrade.sh" "$@"
fi

. "$MODULE/tests/humhub-tests/lib.sh"

wait_for_db || exit 1
reset_db || exit 1
link_module "$MODULE"
prepare_humhub || exit 1

cd "$MODULE/tests"
export HUMHUB_PATH="$HUMHUB"
"$HUMHUB/protected/vendor/bin/codecept" build > /dev/null
if [ "$#" -eq 0 ]; then
    set -- unit,functional
fi
echo "HumHub $(humhub_version), PHP $(php -r 'echo PHP_VERSION;'), $(db_version)"
exec "$HUMHUB/protected/vendor/bin/codecept" run "$@"
