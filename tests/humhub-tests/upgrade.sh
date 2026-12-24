#!/bin/sh
# Update test of the module: installs an earlier version, uses it, puts the
# current code in its place, runs the migrations as a module update does,
# then checks data, settings and that everything still works. Finally the
# unit and functional suites run on the updated installation.
#
#   upgrade.sh                 from the previous release (the highest v* tag
#                              below the version in module.json)
#   upgrade.sh v1.0.4          from that tag
#   upgrade.sh all             from every release tag, one after the other
#   upgrade.sh path/to/x.zip   from a Marketplace package (e.g. 1.0.0, which
#                              has no tag)
#
# HUMHUB_FROM_PATH (optional): a second HumHub checkout, older than
# HUMHUB_PATH. The earlier module version is then installed and used on that
# HumHub, and HumHub is updated together with the module, as when an
# installation updates both.
#
# Run in the test container (run-humhub-tests upgrade ...) or directly with
# HUMHUB_PATH and MODULE_PATH set, see "Regression tests" in README.md.
set -e

HUMHUB=${HUMHUB_PATH:-/humhub}
MODULE=${MODULE_PATH:-/module}
TARGET_HUMHUB=$HUMHUB
FROM_HUMHUB=${HUMHUB_FROM_PATH:-}
# In a runner image built with HUMHUB_FROM.
if [ -z "$FROM_HUMHUB" ] && [ -z "${HUMHUB_PATH:-}" ] && [ -d /humhub-from ]; then
    FROM_HUMHUB=/humhub-from
fi
WORK=${UPGRADE_WORK_DIR:-/tmp/metadata-cleaner-upgrade}
REPO=Freyrr/humhub-modules-metadata-cleaner

current_version() {
    sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' "$MODULE/module.json" | head -n 1
}

# Release tags of the module, oldest first: from the local clone, or from
# GitHub when the clone has none (e.g. a copy without .git).
release_tags() {
    tags=$(git -C "$MODULE" tag -l 'v*' 2>/dev/null || true)
    if [ -z "$tags" ]; then
        tags=$(git ls-remote --tags "https://github.com/$REPO.git" 'v*' 2>/dev/null | sed -n 's|.*refs/tags/\(v[^^]*\)$|\1|p')
    fi
    echo "$tags" | sort -V | uniq
}

# Release tags below the current version, oldest first.
older_tags() {
    current=$(current_version)
    release_tags | while read -r tag; do
        if [ "${tag#v}" != "$current" ] \
            && [ "$(printf '%s\n%s\n' "${tag#v}" "$current" | sort -V | head -n 1)" = "${tag#v}" ]; then
            echo "$tag"
        fi
    done
}

# Writes the code of an earlier version to $WORK/old/<name> and prints the path.
fetch_old() {
    from=$1
    dir="$WORK/old/$(basename "$from" .zip)"
    rm -rf "$dir"
    mkdir -p "$dir"
    case "$from" in
        *.zip)
            unzip -q "$from" -d "$dir.unzip"
            # The Marketplace package holds one folder: metadata-cleaner/.
            inner=$(find "$dir.unzip" -name module.json -maxdepth 2 | head -n 1)
            cp -a "$(dirname "$inner")/." "$dir/"
            rm -rf "$dir.unzip"
            ;;
        *)
            if git -C "$MODULE" rev-parse -q --verify "refs/tags/$from" > /dev/null 2>&1; then
                git -C "$MODULE" archive "$from" | tar -x -C "$dir"
            else
                curl -fsSL "https://codeload.github.com/$REPO/tar.gz/refs/tags/$from" | tar -xz -C "$dir" --strip-components=1
            fi
            ;;
    esac
    # The tests of the earlier version are not used: the current ones run.
    rm -rf "$dir/tests"
    [ -f "$dir/module.json" ] || { echo "No module found in $from" >&2; exit 1; }
    echo "$dir"
}

run_one() {
    from=$1
    shift
    old=$(fetch_old "$from")
    old_version=$(sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' "$old/module.json" | head -n 1)

    echo
    echo "=== Update of the module from $old_version to $(current_version)"

    # 1. Fresh installation with the earlier version, used as in production.
    HUMHUB=${FROM_HUMHUB:-$TARGET_HUMHUB}
    . "$MODULE/tests/humhub-tests/lib.sh"
    echo "--- HumHub $(humhub_version) with the module $old_version"
    reset_db || exit 1
    link_module "$old"
    prepare_humhub || exit 1
    if [ -n "$FROM_HUMHUB" ]; then
        # Both checkouts must see the same stored files.
        rm -rf "$FROM_HUMHUB/uploads"
        mkdir -p "$TARGET_HUMHUB/uploads"
        ln -sfn "$TARGET_HUMHUB/uploads" "$FROM_HUMHUB/uploads"
    fi
    codecept="$HUMHUB/protected/vendor/bin/codecept"
    (cd "$MODULE/tests" && HUMHUB_PATH="$HUMHUB" "$codecept" build > /dev/null \
        && METADATA_CLEANER_UPGRADE_STEP=seed HUMHUB_PATH="$HUMHUB" "$codecept" run upgrade SeedBeforeUpgradeTest "$@")

    # 2. The update: current code (and HumHub), then the migrations.
    rm -rf "$HUMHUB/protected/modules/metadata-cleaner"
    HUMHUB=$TARGET_HUMHUB
    . "$MODULE/tests/humhub-tests/lib.sh"
    echo "--- Update to HumHub $(humhub_version) with the module $(current_version)"
    link_module "$MODULE"
    migrate_up || exit 1
    codecept="$HUMHUB/protected/vendor/bin/codecept"
    (cd "$MODULE/tests" && HUMHUB_PATH="$HUMHUB" "$codecept" build > /dev/null)

    # 3. Checks after the update.
    (cd "$MODULE/tests" && METADATA_CLEANER_UPGRADE_STEP=check HUMHUB_PATH="$HUMHUB" "$codecept" run upgrade AfterUpgradeTest "$@")

    # 4. The whole unit and functional suites on the updated installation.
    if [ "${UPGRADE_SKIP_SUITES:-0}" != "1" ]; then
        (cd "$MODULE/tests" && HUMHUB_PATH="$HUMHUB" "$codecept" run unit,functional "$@")
    fi
}

HUMHUB=$TARGET_HUMHUB
. "$MODULE/tests/humhub-tests/lib.sh"
wait_for_db || exit 1

from=${1:-previous}
[ "$#" -gt 0 ] && shift
case "$from" in
    previous)
        tag=$(older_tags | tail -n 1)
        [ -n "$tag" ] || { echo "No earlier release tag found." >&2; exit 1; }
        run_one "$tag" "$@"
        ;;
    all)
        for tag in $(older_tags); do
            run_one "$tag" "$@"
        done
        ;;
    *)
        run_one "$from" "$@"
        ;;
esac
echo
echo "Update test passed."
