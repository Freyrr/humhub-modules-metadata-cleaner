# Metadata Cleaner

Removes hidden metadata (GPS position, device and editing data) from images, videos, audio files and documents uploaded to HumHub, before they are stored. Only the metadata is removed: pictures, sound and video are not re-encoded, so there is no loss of quality.

## Key Features

- **Clean on upload:** every new file is cleaned automatically, on every upload path (web, REST API, imports, other modules).
- **Many formats:** JPEG, PNG, WebP, GIF, HEIC/AVIF, TIFF and DNG raw images, common video and audio formats, PDF, Office (also the older DOC, XLS and PPT files), OpenDocument and EPUB files, each type of which can be switched on or off.
- **Content-based detection:** the file type is read from the file content, so a renamed file is still cleaned.
- **Keep the copyright information (author, copyright notice, credit, usage terms):** on by default, the author, copyright notice, credit and usage terms of photos, videos and EPUB e-books are kept and everything else is removed; one setting removes them too.
- **No loss of quality:** colour profiles and, optionally, the photo orientation tag are kept, so files are shown as before.
- **Signed documents untouched:** digitally signed PDF and Office files are stored unchanged, so their signature stays valid.
- **Safe failure:** a file that cannot be cleaned is stored unchanged or rejected, as configured, and stored files are never deleted.
- **Existing files:** a job cleans the files uploaded before the module was enabled, in small batches and with a dry-run mode.
- **Log and statistics:** an optional log and monthly statistics, visible to system administrators only, deleted automatically after a configurable time.
- **Pure PHP:** no external program or library is needed on the server.

See `INSTALLATION.md` for the requirements and `MANUAL.md` for the settings, what is removed for each format and the limits of the module.
