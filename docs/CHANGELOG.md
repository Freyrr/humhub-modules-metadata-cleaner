Changelog
=========

1.0.5 (December 12, 2026)
-------------------------
- Fix: In the log, a file whose owner (post, comment...) no longer exists or belongs to an uninstalled module is shown as *File no longer available*, and a file attached to a record that is not a content as private. `File::canView()` treats such files as visible to everyone.
- Enh: The owners of the listed files are loaded with their content and space or profile in one query per content type, instead of several queries per row.
- Fix: Filtering or sorting the log keeps the *Activity* tab open, and *Back to the log* returns to it.
- Fix: The "no progress" warning of the *Existing files* job is shown at once when the job was already stalled before the page was opened.
- Chg: A log search by file name is sorted by the database like the unfiltered list (no second sort in PHP).
- Chg: More checks in the log permission tests (saved records, attached file, administrator not a member), new tests for files without owner and for the active tab.

1.0.4 (December 12, 2026)
-------------------------
- Fix (MG-SEC-10): The *Activity* log and the log details no longer show data of files in private spaces or private profiles to system administrators who cannot see them in HumHub. The file name, the uploader and the names of the removed fields are shown only when the viewing administrator may see the file (`File::canView()`); other entries show *File in a private space or profile* with only result, format and size. Entries of files that no longer exist (rejected or deleted uploads) are always shown as *File no longer available*.
- Chg: The values of the removed metadata are never shown in the interface. *Field names and values* still stores them, in the database only; the settings and the *Activity* tab say so.
- Chg: Searching the log by file name only finds files the administrator can see, and the log can no longer be sorted by file name.
- Chg: The *Existing files* job no longer shows the name of the file it is working on.
- Chg: Messages of the module in the HumHub log (*Administration > Information > Logging*) no longer contain the file name, as every system administrator can read that log: they refer to the module log entry (`log entry #123`) and to the file id.
- Enh: A name search that stops after checking 5,000 entries says so on the *Activity* tab; documented in `MANUAL.md`.
- Enh: Permission checks of the log reuse the result for files of the same content, and a failing check writes one warning per request instead of one per entry.
- Enh (MG-UX-04): Accessibility of the *Existing files* tab: the live region announces only status changes; the counters are no longer a live region and the "no progress" warning is rendered once and only shown or hidden.
- Chg: Screenshots updated: *Activity* tab (*Size* column, neutral entry), log details (field names only) and settings (new hint of the log setting).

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
