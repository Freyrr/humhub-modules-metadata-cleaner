# Shared steps of run.sh and upgrade.sh (sourced, not run). Expects HUMHUB
# (HumHub checkout) to be set. The database is the one of the HumHub test
# configuration: 127.0.0.1, root/root, humhub_test.

DB="mysql -h 127.0.0.1 -uroot -proot"
TESTS_DIR="$HUMHUB/protected/humhub/tests"
MODULE_DIR="$HUMHUB/protected/modules/metadata-cleaner"

wait_for_db() {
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
}

# An empty test database, so that every run starts from a fresh install.
reset_db() {
    $DB -e "DROP DATABASE IF EXISTS humhub_test; CREATE DATABASE humhub_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
}

# Puts the module (a directory) where HumHub loads it from. A symbolic link,
# so that edits are seen without copying. Never run "yii module/update" on a
# linked module: it downloads the module and replaces the linked folder.
link_module() {
    rm -rf "$MODULE_DIR"
    ln -sfn "$1" "$MODULE_DIR"
}

# Core and module migrations, then the test installation of HumHub.
prepare_humhub() {
    mkdir -p "$HUMHUB/protected/runtime" "$HUMHUB/uploads" "$HUMHUB/assets"
    # The cache of an earlier run would describe a database that is gone.
    rm -rf "$HUMHUB/protected/runtime/cache" "$HUMHUB/uploads/tests"
    echo "Preparing the HumHub test database..."
    (
        cd "$TESTS_DIR"
        php codeception/bin/yii migrate/up --includeModuleMigrations=1 --interactive=0 > /tmp/migrate.log 2>&1 || { cat /tmp/migrate.log; exit 1; }
        php codeception/bin/yii installer/auto > /tmp/install.log 2>&1 || { cat /tmp/install.log; exit 1; }
        "$HUMHUB/protected/vendor/bin/codecept" build > /dev/null
    )
}

# The migrations a module update runs: every new core and module migration.
migrate_up() {
    (
        cd "$TESTS_DIR"
        php codeception/bin/yii cache/flush-all --interactive=0 > /dev/null 2>&1 || true
        php codeception/bin/yii migrate/up --includeModuleMigrations=1 --interactive=0 > /tmp/migrate-up.log 2>&1 || { cat /tmp/migrate-up.log; exit 1; }
        grep -E "Applied|applied|No new migrations" /tmp/migrate-up.log | sed 's/^/  /' || true
    )
}

humhub_version() {
    sed -n "s/.*'version' => '\([^']*\)'.*/\1/p" "$HUMHUB/protected/humhub/config/common.php" | head -n 1
}

db_version() {
    $DB -N -e "SELECT CONCAT('database ', VERSION())" 2>/dev/null || echo "database ?"
}
