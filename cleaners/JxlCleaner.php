<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

/**
 * Removes metadata from JPEG XL files (.jxl) in the container format.
 *
 * Removed: "Exif", "xml " (XMP), "jumb" (JUMBF metadata, where C2PA lives)
 * and "brob" boxes whose payload is a brotli-compressed metadata box.
 * The boxes are cut out of the file (the container holds no offsets), and
 * so are "free" boxes that still hold data.
 * A bare codestream (no container) has no metadata and is left as it is.
 */
final class JxlCleaner implements CleanerInterface
{
    private const SIGNATURE = "\x00\x00\x00\x0CJXL \r\n\x87\n";

    /** Boxes that are metadata. */
    private const METADATA_BOXES = ['Exif', 'xml ', 'jumb'];

    /** brob payload types that are metadata once decompressed. */
    private const BROB_METADATA = ['Exif', 'xml ', 'jumb'];

    private const FREE_TYPES = ['free', 'skip'];

    public function clean(string $path, CleanOptions $options): CleanResult
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new InternalErrorException('Cannot read file.');
        }
        try {
            $fileSize = (int)fstat($fh)['size'];
            if ($fileSize < 12 || IsoBmff::readAt($fh, 0, 12) !== self::SIGNATURE) {
                // A bare codestream carries no metadata.
                if ($fileSize >= 2 && IsoBmff::readAt($fh, 0, 2) === "\xFF\x0A") {
                    return new CleanResult(FormatDetector::FORMAT_JPEG, false);
                }
                throw new CleanerException('Not a JPEG XL file.');
            }
            [$patches, $removed] = $this->plan($fh, $fileSize, $options);
        } finally {
            fclose($fh);
        }

        if ($patches === []) {
            return new CleanResult(FormatDetector::FORMAT_JPEG, false, $removed);
        }
        $this->dropBoxes($path, $patches);

        return new CleanResult(FormatDetector::FORMAT_JPEG, true, $removed);
    }

    /**
     * @param resource $fh
     * @return array{0: array<int, array{size: int, large: bool}>, 1: MetadataBlock[]}
     */
    private function plan($fh, int $fileSize, CleanOptions $options): array
    {
        $patches = [];
        $removed = [];
        foreach (IsoBmff::topLevelBoxes($fh, $fileSize) as $box) {
            $type = $box['type'];
            $bodySize = $box['size'] - $box['header'];
            $isMetadata = in_array($type, self::METADATA_BOXES, true);
            if (!$isMetadata && $type === 'brob' && $bodySize >= 4) {
                $isMetadata = in_array(IsoBmff::readAt($fh, $box['start'] + $box['header'], 4), self::BROB_METADATA, true);
            }
            if ($isMetadata) {
                $payload = null;
                if ($options->collectPayloads && $bodySize <= $options->maxPayloadBytes) {
                    $payload = IsoBmff::readAt($fh, $box['start'] + $box['header'], $bodySize);
                }
                $removed[] = new MetadataBlock(
                    $type === 'Exif' ? MetadataBlock::TYPE_EXIF : ($type === 'xml ' ? MetadataBlock::TYPE_XMP : MetadataBlock::TYPE_OTHER),
                    IsoBmff::printable($type),
                    $box['size'],
                    $payload,
                );
                $patches[$box['start']] = ['size' => $box['size'], 'large' => $box['header'] >= 16];
                continue;
            }
            if (in_array($type, self::FREE_TYPES, true) && $bodySize > 0) {
                if (trim(IsoBmff::readAt($fh, $box['start'] + $box['header'], min(1048576, $bodySize)), "\x00") !== '') {
                    $patches[$box['start']] = ['size' => $box['size'], 'large' => $box['header'] >= 16];
                }
            }
        }

        return [$patches, $removed];
    }

    /**
     * Cuts the boxes out of the file. The JPEG XL container holds no file
     * offsets, so the remaining boxes need no change. Turning them into
     * "free" boxes instead would keep the size, but some decoders (ffmpeg)
     * then no longer recognise the file as JPEG XL.
     *
     * @param array<int, array{size: int, large: bool}> $patches
     */
    private function dropBoxes(string $path, array $patches): void
    {
        ksort($patches);
        $ranges = [];
        $pos = 0;
        foreach ($patches as $offset => $patch) {
            if ($offset > $pos) {
                $ranges[] = [$pos, $offset - $pos];
            }
            $pos = $offset + $patch['size'];
        }
        $size = (int)filesize($path);
        if ($size > $pos) {
            $ranges[] = [$pos, $size - $pos];
        }
        FileIo::keepRanges($path, $ranges);
    }
}
