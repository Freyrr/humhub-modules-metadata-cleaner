#!/bin/sh
# Runs the HumHub-bound tests of the module in Docker, then removes the
# database container. Arguments are passed to codecept (default:
# unit,functional). Run from anywhere: ./tests/bin/run-humhub-tests.sh
cd "$(dirname "$0")/../.." || exit 1
docker compose -f tests/docker-compose.test.yml run --rm --build tests "$@"
status=$?
docker compose -f tests/docker-compose.test.yml down -v > /dev/null 2>&1
exit $status
