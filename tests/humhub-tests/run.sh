#!/bin/sh
# Runs the HumHub-bound tests of the module inside the test runner
# container. Arguments are passed to codecept, for example:
#   run-humhub-tests functional LogPrivacyCest
# Without arguments both suites run: unit,functional.
set -e

HUMHUB=/humhub

# The cleaner suite needs no HumHub and no database.
if [ "$1" = "cleaners" ]; then
    shift
    cd /module/tests
    exec "$HUMHUB/protected/vendor/bin/codecept" run cleaners -c codeception.cleaners.yml "$@"
fi
TESTS=$HUMHUB/protected/humhub/tests

echo "Waiting for the database..."
i=0
until mysqladmin ping -h 127.0.0.1 -uroot -proot --silent 2>/dev/null; do
    i=$((i + 1))
    if [ "$i" -gt 60 ]; then
        echo "The database did not start." >&2
        exit 1
    fi
    sleep 2
done
mysql -h 127.0.0.1 -uroot -proot -e "CREATE DATABASE IF NOT EXISTS humhub_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

# The module as a HumHub module, so that its migrations run with HumHub's.
ln -sfn /module "$HUMHUB/protected/modules/metadata-cleaner"

echo "Preparing the HumHub test database..."
cd "$TESTS"
php codeception/bin/yii migrate/up --includeModuleMigrations=1 --interactive=0 > /tmp/migrate.log 2>&1 || { cat /tmp/migrate.log; exit 1; }
php codeception/bin/yii installer/auto > /tmp/install.log 2>&1 || { cat /tmp/install.log; exit 1; }
"$HUMHUB/protected/vendor/bin/codecept" build > /dev/null

cd /module/tests
export HUMHUB_PATH="$HUMHUB"
"$HUMHUB/protected/vendor/bin/codecept" build > /dev/null
if [ "$#" -eq 0 ]; then
    set -- unit,functional
fi
exec "$HUMHUB/protected/vendor/bin/codecept" run "$@"
