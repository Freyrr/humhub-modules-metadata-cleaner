<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\services;

use humhub\modules\metadataCleaner\cleaners\AiffCleaner;
use humhub\modules\metadataCleaner\cleaners\AsfCleaner;
use humhub\modules\metadataCleaner\cleaners\CfbCleaner;
use humhub\modules\metadataCleaner\cleaners\CleanerException;
use humhub\modules\metadataCleaner\cleaners\CleanerInterface;
use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\CleanResult;
use humhub\modules\metadataCleaner\cleaners\FlacCleaner;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\cleaners\GifCleaner;
use humhub\modules\metadataCleaner\cleaners\HeifCleaner;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\cleaners\Jp2Cleaner;
use humhub\modules\metadataCleaner\cleaners\JpegCleaner;
use humhub\modules\metadataCleaner\cleaners\JxlCleaner;
use humhub\modules\metadataCleaner\cleaners\MatroskaCleaner;
use humhub\modules\metadataCleaner\cleaners\Mp3Cleaner;
use humhub\modules\metadataCleaner\cleaners\OfficeCleaner;
use humhub\modules\metadataCleaner\cleaners\OggCleaner;
use humhub\modules\metadataCleaner\cleaners\PdfCleaner;
use humhub\modules\metadataCleaner\cleaners\PngCleaner;
use humhub\modules\metadataCleaner\cleaners\RiffCleaner;
use humhub\modules\metadataCleaner\cleaners\SvgCleaner;
use humhub\modules\metadataCleaner\cleaners\TiffCleaner;
use humhub\modules\metadataCleaner\cleaners\VideoCleaner;
use humhub\modules\metadataCleaner\cleaners\WebpCleaner;
use Throwable;

/**
 * Picks the cleaner for a file and runs it. Has no HumHub dependency, so it
 * can be used and tested on plain files.
 */
class MetadataCleanerService
{
    /**
     * Detected types whose cleaners load the whole file into memory
     * (FileIo::read). Streaming cleaners are not listed.
     */
    private const MEMORY_BOUND_TYPES = [
        FormatDetector::FORMAT_JPEG,
        FormatDetector::FORMAT_PNG,
        FormatDetector::FORMAT_WEBP,
        FormatDetector::FORMAT_GIF,
        FormatDetector::FORMAT_TIFF,
        FormatDetector::TYPE_DNG,
        FormatDetector::TYPE_RAW,
        FormatDetector::TYPE_WAV,
        FormatDetector::TYPE_AVI,
        FormatDetector::TYPE_AIFF,
        FormatDetector::FORMAT_PDF,
        FormatDetector::FORMAT_SVG,
    ];

    /**
     * @param string[] $formats formats to clean; files of other formats are left as they are
     */
    public function __construct(
        private readonly CleanOptions $options = new CleanOptions(),
        private readonly array $formats = FormatDetector::ALL_FORMATS,
    ) {
    }

    /**
     * Share of the free PHP memory a memory-bound cleaner may use for the
     * file itself: the cleaners hold the file and the cleaned copy, plus
     * some working data.
     */
    private const MEMORY_FACTOR = 4;

    /**
     * Cleans the file in place.
     *
     * Returns CleanResult::notHandled() for formats that carry no image or
     * video metadata this module knows about (documents, archives, audio...).
     *
     * When anything goes wrong the file is left exactly as it was: the
     * cleaners only ever replace it atomically, a cleaned file must still
     * be detected as the same type, and the original content is put back
     * when it is not.
     *
     * @throws CleanerException when the file cannot be cleaned
     * @throws InternalErrorException on an error of the module or the server
     */
    public function cleanPath(string $path): CleanResult
    {
        $type = FormatDetector::detectType($path);
        $format = FormatDetector::group($type);
        if ($format === null || !in_array($format, $this->formats, true)) {
            return CleanResult::notHandled();
        }
        if ($type === FormatDetector::TYPE_RAW) {
            // Camera RAW files other than DNG (CR2, NEF, ARW...) need their
            // maker notes and camera tags to be developed: cleaning them
            // would make the raw image unreadable. They are stored unchanged.
            return CleanResult::notHandled();
        }
        if (in_array($type, self::MEMORY_BOUND_TYPES, true)) {
            $size = @filesize($path);
            $limit = min($this->options->maxMemoryFileBytes, self::memoryBudget());
            if ($size !== false && $size > $limit) {
                throw new CleanerException(sprintf(
                    'File too large to clean safely (%d bytes, limit %d).',
                    $size,
                    $limit,
                ));
            }
        }
        $cleaner = $this->getCleaner($type);

        $backup = self::backup($path);
        if ($backup === null) {
            // Without a copy of the original, a cleaned file that fails the
            // final check could not be put back: leave the file as it is.
            throw new InternalErrorException('Cannot keep a copy of the original file; the file was left unchanged.');
        }
        try {
            try {
                $result = $cleaner->clean($path, $this->options);
                if ($result->changed) {
                    clearstatcache(true, $path);
                    $size = @filesize($path);
                    $after = $size !== false && $size > 0 ? FormatDetector::detectType($path) : null;
                    if (!self::sameType($type, $after)) {
                        self::restore($backup, $path);
                        throw new InternalErrorException(sprintf(
                            'The cleaned file failed the final check (type "%s" became "%s"); the original was kept.',
                            $type,
                            (string)$after,
                        ));
                    }
                }
            } catch (Throwable $e) {
                self::restore($backup, $path);
                throw $e;
            }

            return $result;
        } finally {
            if (is_file($backup)) {
                @unlink($backup);
            }
        }
    }

    /**
     * A cleaned file must still be detected as the type it was. Camera RAW
     * files are told apart from plain TIFF by tags such as the camera make,
     * which cleaning removes, so the TIFF family counts as one type.
     */
    private static function sameType(string $before, ?string $after): bool
    {
        $tiff = [FormatDetector::FORMAT_TIFF, FormatDetector::TYPE_DNG, FormatDetector::TYPE_RAW];

        return $after === $before || (in_array($before, $tiff, true) && in_array($after, $tiff, true));
    }

    /**
     * Bytes of file a memory-bound cleaner may load without risking a
     * fatal "memory exhausted" error, which no error handling can catch.
     */
    public static function memoryBudget(): int
    {
        $limit = self::toBytes((string)ini_get('memory_limit'));
        if ($limit <= 0) {
            return PHP_INT_MAX;
        }

        return max(0, intdiv($limit - memory_get_usage(), self::MEMORY_FACTOR));
    }

    private static function toBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int)$value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Keeps the original content next to the file. The cleaners never
     * write into the file itself, they rename a new file over it, so a
     * hard link keeps the original for free; a copy is the fallback.
     *
     * @return string|null path of the backup, or null when none could be made
     */
    private static function backup(string $path): ?string
    {
        $backup = dirname($path) . DIRECTORY_SEPARATOR . '.mdcbak' . bin2hex(random_bytes(6));
        if (@link($path, $backup) || @copy($path, $backup)) {
            return $backup;
        }
        @unlink($backup);

        return null;
    }

    /**
     * Puts the original content back, when it was replaced.
     */
    private static function restore(?string $backup, string $path): void
    {
        if ($backup === null || !is_file($backup)) {
            return;
        }
        clearstatcache(true, $path);
        $a = @stat($backup);
        $b = @stat($path);
        if ($a !== false && $b !== false && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev']) {
            // Still the same file: nothing was replaced.
            return;
        }
        if (!@rename($backup, $path)) {
            @copy($backup, $path);
        }
        clearstatcache(true, $path);
    }

    /**
     * Cleaner for a format detected by FormatDetector.
     *
     * @param string $type a FormatDetector FORMAT_* or TYPE_* value
     */
    public function getCleaner(string $type): CleanerInterface
    {
        return match ($type) {
            FormatDetector::FORMAT_JPEG => new JpegCleaner(),
            FormatDetector::FORMAT_PNG => new PngCleaner(),
            FormatDetector::FORMAT_WEBP => new WebpCleaner(),
            FormatDetector::FORMAT_GIF => new GifCleaner(),
            FormatDetector::FORMAT_HEIF => new HeifCleaner(),
            FormatDetector::FORMAT_VIDEO, FormatDetector::TYPE_MP4 => new VideoCleaner(),
            FormatDetector::TYPE_M4A => new VideoCleaner(FormatDetector::FORMAT_AUDIO),
            FormatDetector::TYPE_MATROSKA => new MatroskaCleaner(),
            FormatDetector::TYPE_MP3 => new Mp3Cleaner(),
            FormatDetector::TYPE_FLAC => new FlacCleaner(),
            FormatDetector::TYPE_OGG => new OggCleaner(),
            FormatDetector::FORMAT_TIFF => new TiffCleaner(),
            FormatDetector::TYPE_DNG => new TiffCleaner(dng: true),
            FormatDetector::TYPE_WAV, FormatDetector::TYPE_AVI => new RiffCleaner(),
            FormatDetector::TYPE_ASF => new AsfCleaner(),
            FormatDetector::TYPE_AIFF => new AiffCleaner(),
            // PSD/PSB is detected but intentionally not cleaned for now:
            // FormatDetector::FORMAT_PSD is not in ALL_FORMATS, so cleanPath()
            // returns notHandled before a cleaner is picked.
            FormatDetector::TYPE_JP2 => new Jp2Cleaner(),
            FormatDetector::TYPE_JXL => new JxlCleaner(),
            FormatDetector::FORMAT_PDF => new PdfCleaner(),
            FormatDetector::FORMAT_OFFICE => new OfficeCleaner(),
            FormatDetector::TYPE_CFB => new CfbCleaner(),
            FormatDetector::FORMAT_SVG => new SvgCleaner(),
            default => throw new InternalErrorException(sprintf('No cleaner for format "%s".', $type)),
        };
    }
}
