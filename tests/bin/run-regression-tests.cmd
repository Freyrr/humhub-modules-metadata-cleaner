@echo off
rem Regression tests of the module on several HumHub versions, in Docker.
rem Same as tests/bin/run-regression-tests.sh, see "Regression tests" in README.md.
rem   tests\bin\run-regression-tests.cmd                  v1.19.0, latest, develop
rem   tests\bin\run-regression-tests.cmd v1.19.6 develop  only these
rem   set MODULE_FROM=all ^& tests\bin\run-regression-tests.cmd   every module release
setlocal EnableDelayedExpansion
pushd "%~dp0..\.."
set COMPOSE=docker compose -f tests/docker-compose.test.yml
if "%MODULE_FROM%"=="" set MODULE_FROM=previous
rem "latest" and branches are fetched again once a day.
if "%CACHE_KEY%"=="" for /f %%d in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd"') do set CACHE_KEY=%%d
set VERSIONS=%*
if "%VERSIONS%"=="" set VERSIONS=v1.19.0 latest develop
set OLDEST=
set NEWEST=
set FAILED=
for %%v in (%VERSIONS%) do (
    if "!OLDEST!"=="" set OLDEST=%%v
    set NEWEST=%%v
    set HUMHUB_VERSION=%%v
    set HUMHUB_FROM=
    call :run "HumHub %%v: unit and functional suites" "unit,functional"
    call :run "HumHub %%v: update of the module from !MODULE_FROM!" upgrade !MODULE_FROM!
)
if not "!OLDEST!"=="!NEWEST!" (
    set HUMHUB_VERSION=!NEWEST!
    set HUMHUB_FROM=!OLDEST!
    call :run "Update of HumHub !OLDEST! to !NEWEST! with the module from !MODULE_FROM!" upgrade !MODULE_FROM!
)
echo.
popd
if not "!FAILED!"=="" (
    echo Failed:!FAILED!
    exit /b 1
)
echo All regression tests passed.
exit /b 0

:run
echo.
echo ##### %~1
%COMPOSE% run --rm --build tests %~2 %~3
if errorlevel 1 (
    echo ##### FAILED: %~1
    set FAILED=!FAILED! [%~1]
) else (
    echo ##### PASSED: %~1
)
%COMPOSE% down -v >nul 2>&1
exit /b 0
