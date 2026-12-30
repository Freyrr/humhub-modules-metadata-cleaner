# Metadata Cleaner for HumHub

HumHub module that removes privacy-sensitive metadata (EXIF, XMP, IPTC, GPS,
device and editing data) from files uploaded by users — images, videos, audio,
DNG raw photos, PDF, Office/OpenDocument and EPUB files — **without re-encoding
them**.
By default, the copyright information of photos, videos and EPUB e-books
(author, copyright notice, credit, usage terms) is kept; one setting removes it too.

- Requires HumHub 1.19+
- PHP 8.2+
- License: AGPL-3.0-or-later

## What it cleans

| Family | Formats |
|---|---|
| Images | JPEG, PNG/APNG, WebP, GIF, HEIC/HEIF/AVIF, TIFF, DNG raw photos, SVG (metadata and scripts), JPEG 2000, JPEG XL |
| Video | MP4/MOV/3GP, WebM/MKV, AVI, WMV |
| Audio | M4A, MP3, AAC, FLAC, Ogg/Opus, WAV, AIFF |
| Documents | PDF, Office (DOCX/XLSX/PPTX and the older DOC/XLS/PPT), OpenDocument (ODT/ODS/ODP), EPUB e-books |

Every format can be enabled or disabled individually. New uploads that cannot
be cleaned are either passed through unchanged or rejected, depending on the
configuration. Files that already exist are never rejected or deleted, and
digitally signed documents are left unchanged so that their signature stays
valid.

## Features

- Cleaning runs on upload and on already-stored files (bulk cleanup from the
  *Existing files* tab of the settings or the console command)
- Optional audit log of removed fields with configurable retention
- Optional preservation of the EXIF orientation tag
- Keep the copyright information (author, copyright notice, credit, usage
  terms) of photos, videos and EPUB e-books, on by default
- Works with any HumHub storage driver (local, S3, ...)

## Data stored

The module stores one row per cleaning run in its own `metadata_cleaner_log`
table: file name, MIME type, file size before/after, detected format, outcome
and the names of the removed metadata fields (values only if the admin enables
it; values are stored in the database only and never shown in the interface).
The log pages show the file name, the uploader and the field names only for
files the viewing administrator can see in HumHub. Entries are kept for a configurable number of days (default 30) and then
deleted automatically. If the user who uploaded the file is deleted, the log
row is anonymised (`created_by` is set to NULL).

## Support

Bug reports and feature requests: [GitHub Issues](https://github.com/Freyrr/humhub-modules-metadata-cleaner/issues).
Security issues: please report privately via GitHub's private vulnerability
reporting or contact the maintainer through the repository.

## Documentation

- [Overview](docs/README.md)
- [Installation](docs/INSTALLATION.md)
- [Technical manual](docs/MANUAL.md)
- [Changelog](docs/CHANGELOG.md)

## Installation

Install from the HumHub Marketplace (*Administration → Modules*), or copy
this directory to `protected/modules/metadata-cleaner` (or a custom module
path) and enable it.

Database migrations run automatically on module enable. To clean existing
files: `php yii metadata-cleaner/clean` (make a backup of the file storage
first).

## Tests

- Cleaner tests, no HumHub needed:
  `cd tests && codecept run cleaners -c codeception.cleaners.yml`
- Real-world samples: 44 photos, videos and audio files from real phones,
  cameras and drones (iPhone, Pixel, Galaxy, OnePlus, DJI, Sony, Canon...),
  with their metadata untouched, taken from the
  [metadata-extractor-images](https://github.com/drewnoakes/metadata-extractor-images)
  collection (free to use). They are not in the repository: download them
  once with `php tests/bin/fetch-real-samples.php` (in the GitHub repository,
  not in the Marketplace package; about 115 MB, checked
  against the SHA-256 in `tests/codeception/_data/real-world/manifest.json`),
  then `RealWorldSamplesTest` checks that nothing private is left, that only
  the copyright information is kept when asked, that the pictures and sound
  are unchanged, and that a second cleaning changes nothing. Without the
  files these tests are skipped.
- HumHub integration tests (unit and functional, including the permission
  tests of the log), with Docker only, from the module root of a clone of the
  [GitHub repository](https://github.com/Freyrr/humhub-modules-metadata-cleaner)
  (the scripts below and `tests/docker-compose.test.yml` are not part of the
  Marketplace package):
  `tests/bin/run-humhub-tests.sh` (Windows: `tests\bin\run-humhub-tests.cmd`).
  It builds a runner with HumHub 1.19.6 and Codeception (a few minutes the
  first time), starts a MariaDB container, prepares the test database, runs
  both suites and removes the database again. Arguments are passed to
  codecept, e.g. `tests/bin/run-humhub-tests.sh functional LogPrivacyCest`;
  `tests/bin/run-humhub-tests.sh cleaners` runs the cleaner suite in the same
  image (with exiftool; ffmpeg, ImageMagick and the other integrity tools
  are only in the GitHub CI, the tests that need them are skipped).
  Without the scripts: `docker compose -f tests/docker-compose.test.yml run --rm --build tests`.
- The same tests in an existing HumHub test installation, from the module's
  `tests` folder: `HUMHUB_PATH=/path/to/humhub codecept run unit,functional`

### Regression tests

To check the module on a new HumHub version, and that an update of the
module keeps everything working (in the GitHub repository, with Docker):

```bash
tests/bin/run-regression-tests.sh            # Windows: tests\bin\run-regression-tests.cmd
tests/bin/run-regression-tests.sh v1.19.6 develop
MODULE_FROM=all tests/bin/run-regression-tests.sh
```

Without arguments it runs on HumHub 1.19.0 (the oldest supported version),
the newest stable release (`latest`) and the next version under development
(`develop`, an early warning before it is released). For each version:

- `SchemaTest`: the tables of the module are exactly as its migrations
  create them (columns, indexes, foreign keys, same engine and collation as
  the HumHub tables), and the HumHub columns the module reads or writes
  (`file`, `file_history`, `user`, `setting`) still exist with a suitable
  type and size. The expected schema is in
  `tests/codeception/_support/SchemaContract.php`: a new migration must
  update it.
- `DatabaseQueriesTest`: every query of the module runs on the real
  database (log, statistics, activity list with each filter and sort order,
  permission check, existing files job with older versions, daily clean-up).
  The module catches database errors so that uploads keep working, so these
  tests also fail when an error was only written to the log.
- The update test (`tests/humhub-tests/upgrade.sh`): installs the previous
  release of the module, uses it (settings changed in its form, files posted
  in a space, log, statistics, existing files job), puts the current code in
  its place and runs the migrations as a module update does. Then
  `AfterUpgradeTest` checks that the schema is the one of a fresh install,
  that every log entry, statistic, setting and stored file is unchanged, that
  the settings read the same (formats switched off stay off), and that new
  uploads, the activity list, the daily clean-up and the existing files job
  work on the old data; finally the unit and functional suites run on the
  updated installation. `MODULE_FROM=all` starts from every release tag.
- Last, the same update test with HumHub updated too: the previous module
  release on the oldest HumHub version, then HumHub and module updated to the
  newest one.

The `upgrade` suite is only run by the update test: in a normal
`codecept run` its two tests are skipped.

Single runs: `tests/bin/run-humhub-tests.sh upgrade` (previous release),
`... upgrade v1.0.4`, `... upgrade all`, `... upgrade path/to/metadata-cleaner-1.0.0.zip`
(a Marketplace package); `HUMHUB_VERSION=develop tests/bin/run-humhub-tests.sh`
for another HumHub version, `HUMHUB_FROM=v1.19.0` to update HumHub as well.
Without Docker, in a HumHub checkout with its development dependencies and
the test database: `HUMHUB_PATH=/path/to/humhub MODULE_PATH=$PWD sh tests/humhub-tests/run.sh`
(add `upgrade` for the update test; `HUMHUB_FROM_PATH` for an older HumHub
checkout). The GitHub workflow `humhub-regression.yml` runs the same checks
every Monday and on demand.

## Development

```bash
cd tests
codecept run cleaners -c codeception.cleaners.yml
```

Requires PHP 8.2+ with `gd`, `fileinfo`, `zip` extensions. Optional external
tools for full test coverage: exiftool, ffmpeg, ImageMagick, Poppler.
CI runs the suite on PHP 8.2–8.4 (`.github/workflows/`).

A Docker-based HumHub instance for integration testing is provided in
`tests/docker-compose.yml`.
