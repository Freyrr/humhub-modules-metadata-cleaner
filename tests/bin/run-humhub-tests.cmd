@echo off
rem Runs the HumHub-bound tests of the module in Docker, then removes the
rem database container. Arguments are passed to codecept (default:
rem unit,functional). Run from anywhere: tests\bin\run-humhub-tests.cmd
pushd "%~dp0..\.."
docker compose -f tests/docker-compose.test.yml run --rm --build tests %*
set STATUS=%ERRORLEVEL%
docker compose -f tests/docker-compose.test.yml down -v >nul 2>&1
popd
exit /b %STATUS%
