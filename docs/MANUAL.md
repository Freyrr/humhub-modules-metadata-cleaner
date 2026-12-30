# Manual

## Why remove metadata

Photos and videos taken with a phone or a camera carry hidden information that most users do not know about:

- the **exact GPS position** where the picture was taken, often the user's home, school or workplace;
- date and time, down to the second;
- make, model and **serial number** of the device, owner and author names;
- software used, editing history, embedded thumbnails (which may still show a part of the picture that was cropped out).

When such a file is shared in a social network, every member who can download it can read this information. Metadata Cleaner removes it at upload time, before the file is stored, so that it never reaches the platform.

## Settings

*Administration → Modules → Metadata Cleaner → Configure* (system administrators only).

| Setting | Default | Description |
|---|---|---|
| File types to clean | all | Files of unticked types are stored as uploaded, with their metadata. |
| Log of removed metadata | Field names only | *Off*, *Field names only* or *Field names and values*. Values can contain personal data such as the GPS position. Values are stored in the database only: the module never shows them in the interface (see *Activity log* below). |
| Keep log entries for (days) | 30 | Older entries are deleted by the daily cron job. |
| Keep statistics for (months) | 3 | Monthly statistics buckets older than this are deleted by the daily cron job. The two retention settings are grouped under *Data retention rules* in the form. |
| Keep the photo orientation tag | yes | Keeps only the EXIF Orientation tag, so phone photos are not shown rotated. |
| Keep the copyright information (author, copyright notice, credit, usage terms) | yes | Keeps the author, copyright notice, credit and usage terms of photos, videos and EPUB e-books, and removes everything else (see *Copyright information*). The author name can be personal data: untick it to remove these fields too, as in version 1.0.7 and earlier. |
| When a file cannot be cleaned | Accept the file unchanged | Or *Reject the file*: the upload fails with a message to the user. Only files the module recognises but cannot clean (damaged, unsupported structure, too large) are rejected; an error of the module or the server never rejects a file, which is then stored as uploaded: the user gets a warning that the metadata could not be removed, and the error is written to the HumHub log (*Administration > Information > Logging*). Applies to new uploads only: when the content of an existing file is replaced (a new version, a save from an online editor, the REST API...) or cleaned by the *Existing files* job, the file is never rejected or deleted; its content is kept unchanged and the error is logged. |

## What is removed

| Type | Removed | Kept |
|---|---|---|
| JPEG | EXIF, XMP (also extended), IPTC/Photoshop, comments, other APPn segments, data after the end of the image (maker trailers, motion photos, Ultra HDR gain maps) | JFIF, ICC profile, Adobe colour transform, image data; optionally a minimal EXIF block with the Orientation tag |
| PNG | eXIf, tEXt, zTXt, iTXt (XMP), tIME and unknown chunks | image, transparency, colour and APNG animation chunks |
| WebP | EXIF and XMP chunks, unknown chunks | image, alpha, ICC profile, animation |
| GIF | comments, application extensions (XMP) | images, palettes, animation loop, ICC profile |
| HEIC/HEIF/AVIF | EXIF and XMP items (bytes zeroed, items hidden), EXIF stored in `mime` items, top-level XMP `uuid` boxes, C2PA/JUMBF content-credential manifests, the short video of motion photos (`mpvd` box), the Samsung trailer (`sefd` box: capture time, mobile country code) | all image items and properties, including rotation |
| MP4/MOV/3GP, M4A | udta and meta boxes of the movie and of each track (GPS, device, Apple keys), XMP | all tracks and media data |
| WebM/MKV | Tags, Attachments (cover pictures, files), segment title and date, track names; the muxing and writing application names are emptied | all tracks, clusters, cues and chapters |
| MP3, AAC (ADTS) | ID3v2, ID3v1, APEv2 and Lyrics3 tags (title, artist, comments, pictures, encoder, dates) | audio frames |
| FLAC | Vorbis comments, pictures and application blocks (turned into padding) | stream info, seek table, cue sheet, audio frames |
| Ogg (Vorbis, Opus, Theora, Speex, FLAC) | all comments of the comment header (the encoder vendor string is kept) | all packets; page checksums are recomputed |
| TIFF | all tags not needed to decode the image (EXIF, GPS, XMP, IPTC, device and author tags) | image data and the tags that describe it |
| RAW DNG | as TIFF, plus maker notes (DNGPrivateData), original raw file name and data, preview application, settings and date | raw image data and the DNG tags needed to develop it (CFA layout, colour matrices, calibration, UniqueCameraModel, opcodes) |
| JPEG 2000 (JP2, JPX) | uuid (EXIF, XMP, vendor), xml, asoc and lbl boxes, replaced by free boxes of the same size | header and codestream |
| JPEG XL (container) | Exif, xml (XMP) and jumb (JUMBF, C2PA) boxes, also brotli-compressed, replaced by free boxes of the same size | codestream |
| WAV, RF64, AVI | LIST INFO (title, artist, comment, software), bext, iXML, axml, XMP, exif and ID3 chunks | format, sound and video data, AVI index |
| AIFF, AIFC | NAME, AUTH, (c), ANNO, COMT, ID3, iXML, XMP and APPL chunks | COMM, SSND and the other chunks needed to play the file |
| WMV, WMA (ASF) | content description, extended content description, script commands, markers, branding, metadata and metadata library objects (payload zeroed in place) | file layout and media data |
| PDF | document information dictionaries (author, title, subject, keywords, creator, producer, dates, custom entries) of every revision, also inside compressed object streams; every XMP metadata stream | pages, fonts, images and the file structure: everything is overwritten in place with data of the same size |
| Office (DOCX, XLSX, PPTX...) | docProps/core.xml, app.xml and custom.xml (author, last modified by, company, manager, template, editing time, custom properties) | every other part of the document, copied byte for byte |
| OpenDocument (ODT, ODS, ODP...) | meta.xml (creator, dates, editing time, generator, user-defined fields) | every other part of the document, copied byte for byte |
| Legacy Office (DOC, XLS, PPT and their templates) | the SummaryInformation and DocumentSummaryInformation property streams of the document and of the objects embedded in it (title, subject, author, keywords, comments, template, last saved by, company, manager, dates, editing time, thumbnail, custom properties); Word: the dates and editing time of the document properties, the save date, the template path, title, author and last author strings and the list of the last saves with their authors and file paths (replaced by spaces); Excel: the user name of the write-access record; PowerPoint: the current user name (replaced by spaces); the times of the storages | every other byte of the file: everything is overwritten in place, nothing moves |
| EPUB | in the package document (OPF): contributors, publisher, dates, subjects, description, other identifiers (library and shop ids), sources, every other `meta` (editing software, calibre data, series, ratings, user tags...) and `link` element (records of the book in shop and library catalogues), comments; the files `iTunesMetadata.plist` (Apple Books purchase data) and `META-INF/calibre_bookmarks.txt` | the identifier named by the package (every identifier when the book has obfuscated fonts, whose key can be another identifier), the titles and languages, `dcterms:modified`, the cover reference, the properties that tell readers how to show the book (fixed layout, orientation, spreads, media overlays, accessibility, with the accessibility conformance statement `dcterms:conformsTo` and the certifier); with *Keep the copyright information* on, the creators and the rights statement; every other file of the book, copied byte for byte |
| SVG | metadata, comments, editor data (Inkscape, Sodipodi, Illustrator, Sketch...), scripts, event attributes, javascript: links, foreignObject, embedded frames | the drawing |

With *Keep the copyright information* on (the default), the author, copyright notice, credit and usage terms are kept in JPEG, PNG, WebP, GIF, TIFF/DNG, HEIC/AVIF and MP4/MOV/M4A files, and the creators and rights statement of EPUB e-books: see *Copyright information*.

Files of any other type are not changed. See *What the module does not cover*.

> **Note — very large files:** the cleaners of JPEG, PNG, WebP, GIF, TIFF/DNG, WAV, AVI, AIFF, PDF and SVG work on a copy of the file in memory, so these types cannot be cleaned above a size limit of **64 MB or the "Maximum upload file size" configured in HumHub file settings, whichever is smaller**. Larger files are then passed on unchanged (or rejected, depending on the *When a file cannot be cleaned* setting) and the error is logged. Streaming formats (MP4/MOV, WebM/MKV, ASF/WMV, MP3, M4A, FLAC, Ogg, HEIC/HEIF) have no size limit; Office, OpenDocument and EPUB files are also rebuilt without loading them in memory, up to 512 MB, and legacy Office files (DOC, XLS, PPT) are changed in place, up to 2 GB.

## Copyright information

With *Keep the copyright information (author, copyright notice, credit, usage terms)* on (the default), the module keeps the name of the author and of the copyright owner, the copyright notice, the credit line and the terms of use attached to a photo or video, and still removes everything else: GPS position, device, serial numbers, dates, editing history, contact details, thumbnails...

**Background.** Some laws protect this information. For example, in the United States 17 U.S.C. §1202 (part of the DMCA) forbids knowingly removing or altering *copyright management information* when this helps to hide or enable an infringement. Keeping these fields helps authors keep their name and terms on their work; it does not by itself make a platform compliant with this or any other law (see *Not legal advice* below).

**Updating from version 1.0.7 or earlier.** The setting is on by default, also on installations updated from those versions: from 1.0.8 on, these installations keep the copyright fields of newly cleaned photos and videos. Untick the setting to clean files as before.

**Kept fields**

- **EXIF:** `Artist`, `Copyright` (and `Orientation` when *Keep the photo orientation tag* is on).
- **IPTC:** `By-line`, `Credit`, `CopyrightNotice` (and the character set of the record, so that accented names stay readable).
- **XMP:** `dc:creator`, `dc:rights` (in every language), every `xmpRights` property (`Marked`, `WebStatement`, `UsageTerms`, `Owner`, `Certificate`), `photoshop:Credit`, `tiff:Artist`, `tiff:Copyright` and the PLUS `CopyrightOwner` and `ImageCreator` properties. The creator's and licensor's contact details (`Iptc4xmpCore:CreatorContactInfo`, PLUS `Licensor`: e-mail, address, phone) are removed.
- **QuickTime/MP4:** the `©cpy`, `©aut`, `cprt` and `auth` atoms of the `udta` boxes, the copyright, artist and author items of the iTunes-style `ilst` lists (`cprt`, `©ART`, `auth`), the copyright properties of the XMP packet (the `uuid` XMP box of MP4 files and the `udta/XMP_` atom of MOV files), and the `copyright`, `author` and `artist` metadata keys written by Apple devices and ffmpeg (`com.apple.quicktime.copyright`...).

| Type | Where the kept fields are written |
|---|---|
| JPEG | one new EXIF, one new XMP and one new IPTC segment |
| PNG | one new `eXIf` and one new XMP `iTXt` chunk; the standard `Copyright` and `Author` text chunks are kept, rewritten as uncompressed text |
| WebP | one new EXIF and one new XMP chunk (extended WebP files only: simple files without a VP8X header cannot hold metadata) |
| GIF | one new XMP application extension |
| TIFF, RAW DNG | the `Artist` and `Copyright` tags stay; the XMP and IPTC tags are replaced by new values holding only the kept fields |
| HEIC/HEIF/AVIF | the EXIF and XMP items are rewritten in place, padded to the same size (an item stored in several pieces, or one whose new content would not fit, is removed as before) |
| MP4/MOV/3GP, M4A | the `udta`, `meta` and XMP boxes are rewritten in place with only the kept items; the rest of their space becomes a zero-filled `free` box, so no offset changes |

How it works:

- The original metadata blocks, with all their other fields, are removed, and the kept fields are written in new, minimal blocks. When a file holds several blocks of the same type (for example a block written by this module and one added later by an editor), their copyright fields are merged into **one** block of each type: the first value found for a field wins. IPTC fields are merged only from blocks that use the same character set, so that accented names are never shown wrongly; the log lists, for each removed block, only the kept fields that block held.
- In JPEG files, only the main XMP packet is read: the copyright fields of the *extended* XMP segments (used for very large packets) are not kept; those segments are removed as before.
- A file that already holds only the kept fields (for example a file cleaned before) is not changed again.
- The log does not list the kept fields among the removed ones.
- Only plain text is kept: each value must be readable text (UTF-8, or Latin-1 in EXIF, IPTC and PNG `tEXt`) of at most 4 KB, without control characters. XMP values are rebuilt as text or as simple lists of text (`rdf:Seq`, `rdf:Bag`, `rdf:Alt`, PLUS structures with text fields); any other element, attribute or comment inside them is dropped. A QuickTime item is kept only if it holds exactly one text value.
- Copyright fields that cannot be read safely (binary data, a value larger than 4 KB, an XMP packet that is not well-formed XML or declares entities, a value that points outside its block) are not copied: their block is removed as before. A technical error of the module never damages or rejects a file: the original is restored and stored as uploaded, and the error is logged (see *When a file cannot be cleaned*).
- The other formats (WebM/MKV, MP3, FLAC, Ogg, WAV, AIFF, JPEG 2000, JPEG XL, WMV/WMA, PDF, Office (also DOC, XLS, PPT), OpenDocument, SVG) are cleaned in full, as before.

The author name can be personal data. Untick the setting if your platform prefers to remove it as well: the module then cleans files exactly as version 1.0.7 did. The setting applies to files cleaned after it is changed (new uploads and the *Existing files* job); files cleaned before are not changed.

## What the module does not cover

The module removes the metadata stored in the file formats listed above. It does not, and cannot, make every upload anonymous. In particular:

- **What the file shows or says.** Faces, number plates, street signs, screen contents, text in a document, voices in a recording: anything that is part of the picture, sound or text itself is not changed.
- **The file name.** HumHub keeps the name of the uploaded file (for example `IMG_20261104_Milano.jpg` or `CV Mario Rossi.pdf`), which can itself contain personal data.
- **Content of documents.** In Office and OpenDocument files only the document properties are removed: comments and their authors, tracked changes, hidden text, speaker notes, and the metadata of pictures embedded in the document stay as they are. In legacy Office files (DOC, XLS, PPT) the same applies; the routing slip, mail merge data source paths and the other strings of the document stream are not changed, and in encrypted Word and Excel files only the property streams, which are not encrypted, are cleaned. In EPUB e-books only the package document is changed: the text, pictures and styles of the book stay as they are. In PDF files the metadata of embedded images and attached files is not changed.
- **Camera RAW files other than DNG.** CR2, NEF, ARW, PEF and the other raw formats based on TIFF are recognised and stored unchanged: the camera needs its maker notes and camera tags to develop them, and removing these makes the raw image unreadable. CR3, RAF, ORF, RW2, X3F and the other raw formats are stored unchanged too. Convert raw photos to DNG or JPEG before uploading them to remove their metadata.
- **Other file types.** RTF, flat OpenDocument XML files, compressed SVG (SVGZ), Photoshop files (PSD, PSB: recognised, but not cleaned yet), JPEG XL files without a container (bare codestream: they hold no metadata), archives (ZIP, RAR, 7z) and their contents are stored unchanged.
- **Files that cannot be cleaned safely.** Encrypted PDF files, PDF streams with unusual compression, ZIP64 or encrypted Office files, SVG and EPUB files with entity declarations, EPUB files whose package document is larger than 4 MB or holds more than 10,000 metadata elements, files with abnormally deep nesting (more than 32 levels of boxes or chunks in MP4/MOV, AVI/WAV, JPEG 2000 and WMV files) and damaged files are passed on unchanged (or rejected, depending on the settings), and the error is logged. A damaged compound file that names no Word, Excel or PowerPoint stream (for example an installer or an Outlook message) is not taken for a damaged Office file: it is stored as it is.
- **Digitally signed documents.** Signed PDF files (including document timestamps), signed Office (also DOC, XLS and PPT), OpenDocument and EPUB files, and DOC, XLS and PPT files with signed macros, are stored unchanged, because any change would invalidate the signature (Excel and PowerPoint keep the signature of the macros among the document properties). Their metadata is kept, they are never rejected, and the log and statistics show them as *Signed, not modified*. The settings page says so under the file types.
- **Technical data that is kept on purpose,** because the file needs it: the EXIF orientation tag (optional), the copyright information (optional, see *Copyright information*), colour profiles, the camera model name that DNG files require (`UniqueCameraModel`), the encoder name inside Ogg and AAC audio streams, and the empty application fields that Matroska requires.
- **External resources in SVG files.** References to images, fonts and stylesheets on other servers (`<image href="https://...">`, external `<use>`, CSS `url(...)`) are part of the drawing and are kept. Opened on its own, such an SVG makes the viewer's browser contact those servers, which then learn the viewer's IP address and the time, like a tracking pixel. HumHub serves uploaded SVG files as downloads and browsers do not load external resources of SVG images shown in a page, so this concerns SVG files opened directly after downloading them. Scripts, event handlers and stylesheet processing instructions (`<?xml-stylesheet?>`) are always removed.
- **Location tracks of videos.** Action cameras, drones and dashcams (GoPro, DJI, some Sony cameras...) can store the GPS position and other sensor data in a separate data or subtitle track of the video, not in its metadata boxes. The module keeps every track of a video, so this position stays in the file. Positions printed into the picture itself cannot be removed either.
- **Images stored outside the file library**, such as profile and space images, are not processed.
- **Files uploaded before the module was enabled** are not cleaned automatically: run the *Existing files* job (see *Cleaning existing files*) to clean them.

## Privacy laws it helps with

_Last reviewed: November 4, 2026. Laws change: check the current text of the laws that apply to you._

Removing data that is not needed is a basic principle of privacy laws around the world. Location data, in particular, is personal data almost everywhere, and in several jurisdictions it is a sensitive category. This module helps a HumHub operator apply these principles to uploaded files:

**European Union and Europe**

- **GDPR** (EU 2016/679): data minimisation (Art. 5(1)(c)), data protection by design and by default (Art. 25) and security of processing (Art. 32). Location data is explicitly named as personal data (Art. 4(1)).
- **UK GDPR** and the Data Protection Act 2018, and the Swiss **revised Federal Act on Data Protection (nFADP)**, which follow the same principles.

**United States**

- **CCPA as amended by the CPRA** (California): precise geolocation is "sensitive personal information", and collection must be limited to what is reasonably necessary.
- **COPPA**: geolocation information and photos of a child under 13 are personal information; removing the GPS position from uploads reduces what is collected from children.
- State privacy laws such as those of **Virginia (VCDPA)**, **Colorado (CPA)**, **Connecticut (CTDPA)** and others, which treat precise geolocation as sensitive data.

**Rest of the world**

- **Brazil — LGPD**: principle of necessity (Art. 6).
- **Canada — PIPEDA**: limiting collection (Principle 4.4).
- **Japan — APPI**, **Australia — Privacy Act 1988** (Australian Privacy Principles 3 and 11), **China — PIPL** (minimum necessary, Art. 6; location tracking is sensitive personal information, Art. 28), **India — DPDP Act 2023**, **South Africa — POPIA**, and other laws based on the same principles.

> **Not legal advice.** This list is for information only. The module removes metadata from uploaded files; it does not by itself make a platform compliant with any law. Compliance depends on how the whole platform is run. Ask a qualified lawyer or your data protection officer about your obligations.

Note that, with *Keep the copyright information* on (the default), the name of the author stays in photos, videos and EPUB e-books that carry it. It can be personal data: untick the setting if you prefer to remove it.

Note that the optional log of the module can itself store personal data (for example a GPS position, if values are logged). By default it stores field names only and deletes entries after 30 days. Logged values are never shown in the interface.

## Activity log

The *Log* section of the *Activity* tab lists the 20 most recent entries; a click on an entry opens its details. The module cleans every uploaded file, including files in private spaces and private profiles, but the log respects HumHub permissions: by default a system administrator cannot see the content of a private space they are not a member of, and the log does not reveal it either.

- **Files the administrator can see** (the file's own `canView()` check, which follows the permissions of the post, comment or other content it belongs to): file name, uploader, result, format, size and, on the details page, the names of the removed fields.
- **Files the administrator cannot see** (private spaces they are not a member of, private profiles): a neutral entry *File in a private space or profile* with only date, result, format, MIME type and size.
- **Files that no longer exist** (rejected uploads, deleted files), and files whose post, comment or other owner no longer exists or belongs to an uninstalled module: always a neutral entry *File no longer available*, whoever looks, since there is nothing left to check the permission against. (HumHub itself treats such files as public; the log does not.) Files attached to a record that is not a content are shown as private.
- **Values** of the removed metadata are never shown, whatever the log setting. With *Field names and values* they are stored in the database only, for example for an audit by the data protection officer.
- Searching by file name only finds files the administrator can see, and the list cannot be sorted by file name. To keep the page fast, a name search checks at most 5,000 matching entries, newest first: if it stops there before finding 20 files the administrator can see, the tab says so, and older matching files may be missing. Narrow the search with the other filters or a longer part of the file name.
- The permission checks load the posts, comments or other contents of the listed files, with their spaces or profiles, in a few queries per page (one per content type), and files of the same content are checked once per page view. If a check fails (for example after an incompatible HumHub update), the entry is shown as private and one warning per page view is written to the HumHub log.

> **Note — identical copies:** an upload is cleaned before HumHub stores it, and its log entry is linked to the stored file later, by the content hash and the uploader. When the same user uploads exactly the same file twice and the link cannot be made in the same request (rare: for example two copies uploaded at the same time), an entry may be linked to the other copy. The name and the permission check then come from that copy, which has the same content and the same uploader.

The *Existing files* job does not show the name of the file it is working on, for the same reason. The HumHub log (*Administration > Information > Logging*) is also visible to every system administrator, so the messages of the module there never contain the file name: they give the number of the module log entry (`log entry #123`, the `id` of `metadata_cleaner_log`) and, for stored files, the file id.

## Statistics

The settings page is split into three tabs: *Settings* (the form below), *Existing files* (the retroactive cleaning job) and *Activity* (log and statistics). The *Statistics* section of the *Activity* tab shows monthly counters: every file the module processes is counted once — *Metadata removed*, *Processed, no metadata*, *Signed, not modified* or an error — per format and per month, plus the total space saved. The figures cover only the configured retention period (*Keep statistics for (months)*, default 3) and are independent of the log: monthly totals older than the retention are deleted automatically every day.

> **Note — WMV/ASF:** the cleaner expects the standard ASF header layout. Files with unusual structures (DRM-protected streams, non-standard index objects) may fail cleaning: they are then passed on unchanged, or rejected, depending on the *When a file cannot be cleaned* setting, and the error is logged.
>
> **Note — Photoshop (PSD/PSB):** detected but not cleaned yet: removing image resources is not yet safe enough for production files, so they are stored unchanged.

## Cleaning existing files

Files uploaded **before** the module was enabled are not touched automatically. Two ways to clean them retroactively (both also clean the older versions of a file kept by the HumHub version history, for example in the Files module, and update their size and checksum):

- **Admin UI** — the *Existing files* tab of the module settings page starts a job with **Start**, **Pause**, **Resume** and **Stop** buttons, live counters (screen readers announce only status changes) and an optional *Dry run* that only reports what would change. A real run asks for confirmation first. The job runs in the HumHub background queue in batches of 15 files, so it goes on after the page is closed and large videos do not hit web request time limits; it needs the HumHub cron jobs (queue worker) to be running, and the tab shows a warning when a running job has made no progress for 15 minutes. The progress is saved after every file: if a file ends the background process (for example a fatal error), the job skips that file, logs it as an error and goes on with the next one after *Pause* and *Resume*. When the queue is configured to run jobs inside the web request (the `Sync` or `Instant` driver, mostly on development systems), the page itself drives the batches while it is open, and closing it pauses the work without losing progress.
- **Console** — `php yii metadata-cleaner/clean` processes every stored file in one run (see below).

> **Make a backup first.** A real run rewrites the stored files of the enabled types and cannot be undone. Back up the file storage (`uploads/file`) before you start, and use *Dry run* to see what would change. Files that cannot be cleaned are left as they are and logged; they are never deleted.

Both paths share the same cleaners, statistics and log (source `admin` or `console`).

## Console commands

```
php yii metadata-cleaner/clean [--dryRun] [--batch=100] [--fromId=0]
```

Cleans every stored file. `--dryRun` (`-n`) only reports what would change, `--batch` sets the number of files loaded per query and `--fromId` resumes an interrupted run after the given file id. Without `--dryRun` the command asks for confirmation; add `--interactive=0` to skip it in scripts.

```
php yii metadata-cleaner/purge-log
```

Deletes log entries older than the retention period (this also runs every day with the HumHub cron). `php yii metadata-cleaner/purge-stats` does the same for the statistics buckets.

> **Note — disabling the module:** like every HumHub module, *Disable* wipes the module state: the log and statistics tables are dropped by the uninstall migration and the settings are reset. Re-enabling starts with a clean log and default settings.
