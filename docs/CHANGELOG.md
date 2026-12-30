Changelog
=========

1.0.13 (December 30, 2026)
--------------------------
- Fix (MG-QUAL-11): A small crafted EPUB file could keep a PHP worker busy for minutes: the metadata of the package document was walked in quadratic time. The walk is now linear, and a package document larger than 4 MB or with more than 10,000 metadata elements is a file that cannot be cleaned (stored unchanged, or rejected in *Reject the file* mode). The same pattern in the legacy Office cleaner (lookup of the directory and mini stream sectors) is now a binary search.
- Fix: DOC, XLS and PPT files with signed macros are stored unchanged and shown as *Signed, not modified*. Excel and PowerPoint keep the signature of the macros among the document properties, so cleaning them left the macros unsigned.
- Fix: EPUB e-books keep their accessibility conformance statement (`dcterms:conformsTo`, as a `meta` or a `link`) and the certifier, as MANUAL.md says.
- Chg: The settings page says that the copyright information of EPUB e-books is kept by default too, not only that of photos and videos.

1.0.12 (December 26, 2026)
--------------------------
- Fix: Camera RAW files other than DNG (CR2, NEF, ARW, PEF...) are stored unchanged. Cleaning removed the maker notes and camera tags that raw developers need, so the raw image could no longer be opened (the embedded preview stayed). DNG files are cleaned as before and still develop to the same pixels.
- Fix: When the content of a stored file or of an older version could not be copied completely for cleaning (temporary disk full, storage interrupted), the incomplete copy could be cleaned and written back. The file is now left unchanged and the error is logged.
- Fix: HEIC/HEIF/AVIF files with a top-level XMP, C2PA or JUMBF box were "cleaned" again by every later run (*Existing files* job, new versions), which rewrote the file and counted it again in the log and the statistics. The box now becomes a `free` box.
- Fix: Robustness: a file is never cleaned when no copy of the original can be kept, a full disk while writing the cleaned copy counts as an error of the server (the upload is stored unchanged, never rejected), and damaged PDF streams are no longer read as plain data.
- Enh: Legacy Office files (DOC, XLS, PPT and their templates): the document properties (author, last saved by, company, title, dates, editing time, custom properties...), the Word save dates and list of the last saves with their file paths, the Excel write-access user name and the PowerPoint current user name are removed, in place, without changing the rest of the file. Part of the *Office* file type.
- Enh: EPUB e-books: the personal metadata of the package document (contributors, dates, editing software, calibre data...) and the Apple Books purchase data and calibre bookmarks are removed; the title, language, identifier and the layout properties (fixed layout, media overlays, accessibility) stay, and the author and rights with *Keep the copyright information* on. Part of the *Office* file type.
- Chg (MG-QUAL-06): The two steps of the update test (`upgrade` suite) are skipped in a normal test run and only run when `tests/humhub-tests/upgrade.sh` starts them, so `codecept run` stays green. Before, `AfterUpgradeTest` failed with "No snapshot" and `SeedBeforeUpgradeTest` emptied the module tables of the test database.
- Enh: Regression tests for new HumHub versions: the schema of the module tables and the HumHub columns the module uses (`SchemaTest`), every database query of the module (`DatabaseQueriesTest`), and the update from earlier releases (`tests/bin/run-regression-tests.sh`, in the GitHub repository).

1.0.11 (December 22, 2026)
--------------------------
- Fix: Canon CR3 raw photos are no longer taken for videos: they are stored unchanged, as MANUAL.md says. Before, only their XMP packet was removed, while the EXIF data and the GPS position in the Canon boxes stayed, and the log showed them as cleaned.
- Enh: The *Existing files* job and the `clean` console command also clean the older versions of a file kept by the HumHub version history (for example in the Files module).
- Fix: The *Existing files* job saves its progress after every file. A file that ends the background process is skipped and logged as an error when the job goes on, instead of stopping the job on the same batch. Two batches never run at the same time.
- Fix: A job of the *Existing files* tab left running by an update from 1.0.1 or earlier goes on in the background queue.
- Fix: Damaged TIFF and camera RAW files are treated as files that cannot be cleaned (rejected in *Reject the file* mode) instead of as errors of the module. The TIFF cleaner never zeroes the file header, the image data or the values of the kept tags.
- Fix: PDF files with incremental updates: the document information of every revision is removed, also when copies are in several compressed object streams.
- Chg: The comment of an Office or OpenDocument archive, which was already removed, is listed in the log and the statistics.
- Chg: A new version of an existing file uploaded by another user is linked to its log entry and counted once.
- Chg: File types added by future versions are cleaned on updated installations too, until the administrator unticks them.
- Chg: MANUAL.md says that the GPS tracks of action cameras, drones and dashcams stay in the videos.

1.0.10 (December 15, 2026)
--------------------------
- Chg (MG-LIST-03): The copyright setting is renamed *Keep the copyright information (author, copyright notice, credit, usage terms)* and no longer promises DMCA compliance; 17 U.S.C. §1202 is only mentioned as background in MANUAL.md. The module description and the intro of the settings page say that the copyright information of photos and videos is kept by default.
- Chg: Installations updated from 1.0.7 or earlier keep the copyright fields (author, copyright notice, credit, usage terms) of photos and videos from now on, because the setting is on by default; untick it to clean files as before.

1.0.9 (December 15, 2026)
-------------------------
- Fix: With *Keep the copyright information* on, MOV files keep the copyright fields of their XMP packet (`udta/XMP_` atom), and MP4/MOV files keep the author item (`auth`) of their `ilst` list. Found by testing the 1.0.8 release with files uploaded through HumHub.
- Fix: HEIC photos from Samsung phones kept the Samsung trailer, a top-level `sefd` box with the capture time in UTC and the mobile country code (MCC) of the network; it is now emptied like the motion-photo video.
- Fix: An MP3 file with more than 8 tags at its end (ID3v1, APE, Lyrics3...) is treated as a file that cannot be cleaned; before, the ninth tag stayed in the cleaned file.
- Chg: New tests with real photos, videos and audio files from phones, cameras, drones and editors (metadata-extractor image database, not in the Marketplace package): `RealFilesTest` (14 files, copyright setting on and off, downloaded at test time) and `RealWorldSamplesTest` (44 files, downloaded by `tests/bin/fetch-real-samples.php`, in the GitHub repository, and checked by SHA-256).

1.0.8 (December 15, 2026)
-------------------------
- Enh: New setting *Keep the copyright information (DMCA compliance)*, on by default, following a suggestion in the HumHub community forum: the author, copyright notice, credit and usage terms of JPEG, PNG, WebP, GIF, TIFF/RAW, HEIC/AVIF and MP4/MOV/M4A files are kept; GPS, device, dates, editing history and every other field are still removed. Kept: EXIF `Artist`/`Copyright`, IPTC `By-line`/`Credit`/`CopyrightNotice`, XMP `dc:creator`/`dc:rights`/`xmpRights`/`photoshop:Credit`/`tiff:Artist`/`tiff:Copyright`/PLUS owner and creator, and the QuickTime copyright, author and artist atoms, items and keys. The fields are written in one new minimal block of each type; several blocks of a type are merged into one. Only plain text values up to 4 KB are kept; binary data and nested foreign XML are removed. The setting's note says that the author name can be personal data. Unticked, files are cleaned exactly as in 1.0.7. See *Copyright information* in MANUAL.md.

1.0.7 (December 13, 2026)
-------------------------
- Fix: The check for a stored file replaced during cleaning no longer calls `fileSize()` on storage managers that do not provide it (it is not part of `StorageManagerInterface`); the hash check alone decides there.
- Chg: README and CHANGELOG say that the Docker test scripts and `tests/docker-compose.test.yml` are in the GitHub repository, not in the Marketplace package.

1.0.6 (December 12, 2026)
-------------------------
- Fix: MP4/MOV, AVI/WAV, JPEG 2000 and WMV files with abnormally deep nesting are refused as files that cannot be cleaned, instead of ending the request with a fatal memory error; the MP4 header is only read when it fits in the free memory.
- Fix: SVG files lose their `<?xml-stylesheet?>` instructions (an XSLT stylesheet can add scripts).
- Fix: A stored file replaced by a new version while it is being cleaned keeps the new content.

1.0.5 (December 12, 2026)
-------------------------
- Fix: In the log, a file whose post or other owner no longer exists, or belongs to an uninstalled module, is shown as a neutral entry instead of being treated as visible to everyone.
- Fix: Filtering or sorting the log keeps the *Activity* tab open.
- Enh: The HumHub-bound tests (unit and functional, with the MG-SEC-10 permission tests) run in Docker with one command: `tests/bin/run-humhub-tests.sh` or `tests\bin\run-humhub-tests.cmd` (in the GitHub repository, not in the Marketplace package).

1.0.4 (December 12, 2026)
-------------------------
- Fix (MG-SEC-10): The *Activity* log and the log details show the file name, the uploader and the names of the removed fields only to administrators who may see the file in HumHub; other entries show *File in a private space or profile* (or *File no longer available* for rejected or deleted uploads) with only result, format and size. The values of the removed metadata are never shown: *Field names and values* stores them in the database only.
- Fix: Messages of the module in the HumHub log no longer contain the file name.
- Enh (MG-UX-04): The live region of the *Existing files* tab announces only status changes, without the file name.
- Chg (MG-LIST-04): Screenshots updated (*Size* column).

1.0.3 (December 7, 2026)
------------------------
- Enh: Accessibility of the *Existing files* tab: the progress bar has a name and reports its value (`aria-valuenow`), status and counters are announced as they change, and the "no progress" warning is an alert.
- Enh: The filter fields of the log grid have an accessible name.
- Fix: The *Activity* tab no longer scrolls horizontally by a few pixels on 320 px wide screens.
- Fix: With *Keep the photo orientation tag* enabled, the log no longer lists `EXIF:IFD0:Orientation` among the removed fields of JPEG and PNG files.
- Fix: The file name in the message of a rejected upload is HTML-encoded.
- Chg: A file the *Existing files* job cannot clean (for example a damaged JPEG) is logged as a warning without a stack trace, as on upload; only errors of the module or the server are logged as errors.
- Chg: The log column *Dim.* is now called *Size*.
- Chg: `messages/en` removed: English is the source language.
- Chg: README rewritten after the HumHub template (short intro and key features); the language list moved to `INSTALLATION.md`, the reasons for removing metadata to `MANUAL.md`.

1.0.2 (November 30, 2026)
--------------------------
- Enh: The *Existing files* job runs in the HumHub background queue: it goes on after the settings page is closed, and large files no longer hit web request time limits. The tab warns when a running job makes no progress (cron jobs not running). With a synchronous queue driver the page still drives the job.
- Chg: A rejected upload tells the user to remove the metadata manually and upload the file again.
- Fix: Cleaned AIFF files lost their form type (`AIFF`/`AIFC`) and could not be played.
- Fix: Metadata boxes of JPEG XL files are cut out instead of being turned into `free` boxes, which some decoders (ffmpeg) do not accept.
- Enh: An error of the module or the server (a bug, a temporary file that cannot be written, a missing PHP extension) never rejects an upload any more, also in "Reject the file" mode: the file is stored as uploaded. Only files the cleaners recognise but cannot clean follow that setting.
- Enh: When a technical error leaves an upload uncleaned, the user gets a warning that the file was uploaded unchanged, and the error is in the HumHub log (Administration > Information > Logging).
- Enh: Every cleaned file must still be detected as the same type and not be empty; otherwise the original content is put back. Any error while cleaning restores the original.
- Enh: The event handlers can no longer let an error escape to HumHub, even one raised while handling another error.
- Enh: The memory limit for formats cleaned in memory also takes the free PHP memory into account, so large files are passed or rejected instead of ending the request with a fatal error; uploads get at least 300 seconds for cleaning.
- Enh: When writing a cleaned stored file to the storage fails, the original content is written back.
- Fix: The log grid of the *Activity* tab scrolls horizontally on small screens instead of widening the page.
- Chg: Digitally signed files left unchanged are logged at info level instead of as warnings, as skipping them is intended.
- Chg: New integrity tests: every cleaned file, from the fixtures and from variants made on the fly (about 80 files of all formats), must still open in ffmpeg, ImageMagick, qpdf/poppler, LibreOffice or rsvg with exactly the same pixels, decoded audio/video or text.
- Chg: New `docs/LICENCE.md` with the licence (AGPL-3.0-or-later), as in the official modules.
- Chg: The asset bundle publishes only `resources/js`; unused Italian screenshots removed.

1.0.1 (November 22, 2026)
--------------------------
- Fix: When the content of an existing file is replaced (new version, online editor, REST API) and cannot be cleaned, the file is no longer deleted in "Reject the file" mode: the content is kept and the error is logged. Rejecting applies to new uploads only.
- Enh: Digitally signed PDF, Office and OpenDocument files are left unchanged, so their signatures stay valid. The settings page says so, and the log and statistics count them as "Signed, not modified".
- Enh: Office and OpenDocument files are rebuilt in a temporary file instead of in memory.
- Enh: Cleaning existing files asks for confirmation and reminds to make a backup first, in the settings and on the console.
- Enh: The console command `metadata-cleaner/clean` is a regular, documented action.
- Chg: Requirements moved to `docs/INSTALLATION.md`; privacy laws and limits moved to `docs/MANUAL.md`.
- Chg: Settings page script moved to an asset bundle; icon and screenshots moved to `resources/`; unused PSD cleaner removed.
- Chg: Test bootstrap follows the current HumHub module template (`HUMHUB_PATH`); new integration tests for the upload and stored-file events and the admin access.

1.0.0 (November 4, 2026)
------------------------
- Enh: Initial release: cleans metadata (EXIF, XMP, IPTC, GPS, author and device data) from uploaded files without re-encoding.
- Enh: Cleaners for JPEG, PNG, WebP, GIF, MP4/MOV/3GP, WebM/MKV, AVI, WMV, M4A, MP3, AAC, FLAC, Ogg, Opus, WAV, AIFF, TIFF/DNG and TIFF-based RAW images, PDF, Office and OpenDocument files, SVG, JPEG 2000 (.jp2) and JPEG XL (.jxl).
- Enh: Videos embedded in JPEG and HEIC motion photos are removed.
- Enh: PSD/PSB files are detected but stored unchanged for now.
- Enh: Configurable formats, error policy (pass unchanged or reject) and metadata logging with retention; admin log view in the module configuration page.
- Enh: Retroactive cleaning of files stored before the module was enabled: a new "Existing files" section in the admin settings runs the job in batches with start/pause/resume/stop controls, live progress and an optional dry run (console command `metadata-cleaner/clean` unchanged).
- Enh: HEIC/HEIF cleaning also covers Samsung and Xiaomi brand variants, EXIF stored in mime items and C2PA content-credential manifests.
- Enh: Statistics panel in the module configuration page: monthly counters per status, per format and per month, plus space saved — counts every processed file, including ones without metadata. Retention is configurable (*Keep statistics for (months)*, default 3) and older monthly totals are purged daily.
- Enh: Translations: English, Italian, Spanish, French, German, Portuguese and Simplified Chinese.
- Enh: Requires HumHub 1.19.
- Enh: The module settings page is split into three tabs (*Settings*, *Existing files*, *Activity*) instead of one long scrolling page.
- Fix: Files larger than 64 MB of memory-bound formats (TIFF/RAW, WAV, AVI, AIFF, PDF, SVG and still images) are no longer cleaned in memory: they are passed unchanged or rejected instead of risking a PHP memory exhaustion. The limit is additionally capped by the "Maximum upload file size" set in the HumHub file module settings.
