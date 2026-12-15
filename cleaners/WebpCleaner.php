<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

/**
 * Removes EXIF, XMP and unknown chunks from WebP files and clears the
 * matching flags in the VP8X header. Image chunks are copied byte for byte.
 */
final class WebpCleaner implements CleanerInterface
{
    private const KEEP = ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ICCP', 'ANIM', 'ANMF'];

    private const FLAG_EXIF = 0x08;
    private const FLAG_XMP = 0x04;

    public function clean(string $path, CleanOptions $options): CleanResult
    {
        $data = FileIo::read($path);
        [$clean, $removed] = $this->cleanBytes($data, $options);
        if ($clean === $data) {
            return new CleanResult(FormatDetector::FORMAT_WEBP, false, $removed);
        }
        FileIo::replace($path, $clean);

        return new CleanResult(FormatDetector::FORMAT_WEBP, true, $removed);
    }

    /**
     * @return array{0: string, 1: MetadataBlock[]}
     */
    public function cleanBytes(string $data, CleanOptions $options): array
    {
        $len = strlen($data);
        if ($len < 20 || !str_starts_with($data, 'RIFF') || substr($data, 8, 4) !== 'WEBP') {
            throw new CleanerException('Not a WebP file.');
        }
        $riffEnd = 8 + unpack('V', $data, 4)[1];
        if ($riffEnd > $len) {
            throw new CleanerException('Truncated WebP file.');
        }

        $pos = 12;
        $chunks = [];
        $removed = [];
        $copyright = ['ownExif' => false, 'ownXmp' => false, 'exif' => [], 'exifBlock' => null, 'xmp' => null, 'xmpBlock' => null];
        $hasImage = false;
        while ($pos + 8 <= $riffEnd) {
            $fourcc = substr($data, $pos, 4);
            $size = unpack('V', $data, $pos + 4)[1];
            $padded = $size + ($size & 1);
            if ($pos + 8 + $size > $riffEnd) {
                throw new CleanerException(sprintf('Invalid WebP chunk at offset %d.', $pos));
            }
            $chunk = substr($data, $pos, 8 + $padded);
            $body = substr($data, $pos + 8, $size);
            $pos += 8 + $padded;

            if ($options->keepCopyright && $this->collectCopyright($fourcc, $body, count($removed), $copyright, $options->keepOrientation)) {
                // Holds nothing but the copyright information (written by this module): kept as it is.
                $chunks[] = [$fourcc, $chunk];
                continue;
            }
            if (in_array($fourcc, self::KEEP, true)) {
                $chunks[] = [$fourcc, $chunk];
                $hasImage = $hasImage || in_array($fourcc, ['VP8 ', 'VP8L', 'ANMF'], true);
                continue;
            }
            $type = match ($fourcc) {
                'EXIF' => MetadataBlock::TYPE_EXIF,
                'XMP ' => MetadataBlock::TYPE_XMP,
                default => MetadataBlock::TYPE_OTHER,
            };
            $removed[] = new MetadataBlock(
                $type,
                trim($fourcc),
                strlen($chunk),
                $options->collectPayloads && $type !== MetadataBlock::TYPE_OTHER && $size <= $options->maxPayloadBytes ? $body : null,
            );
        }
        if (!$hasImage) {
            throw new CleanerException('WebP file has no image data.');
        }
        if ($riffEnd < $len && trim(substr($data, $riffEnd), "\x00") !== '') {
            $removed[] = new MetadataBlock(MetadataBlock::TYPE_OTHER, 'trailer', $len - $riffEnd);
        }

        if ($removed === []) {
            return [$data, []];
        }

        $flags = 0;
        if ($options->keepCopyright) {
            $chunks = $this->addCopyrightChunks($chunks, $copyright, $removed);
            $fourccs = array_column($chunks, 0);
            $flags = (in_array('EXIF', $fourccs, true) ? self::FLAG_EXIF : 0) | (in_array('XMP ', $fourccs, true) ? self::FLAG_XMP : 0);
        }
        $body = '';
        foreach ($chunks as [$fourcc, $chunk]) {
            if ($fourcc === 'VP8X' && strlen($chunk) >= 9) {
                $chunk[8] = chr((ord($chunk[8]) & ~(self::FLAG_EXIF | self::FLAG_XMP) | $flags) & 0xFF);
            }
            $body .= $chunk;
        }

        return ['RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body, $removed];
    }

    /**
     * Notes the copyright fields of an EXIF or XMP chunk that is going to be
     * removed. Returns true when the chunk holds nothing else (a chunk this
     * module wrote): it is then kept as it is.
     */
    private function collectCopyright(string $fourcc, string $body, int $index, array &$copyright, bool $keepOrientation): bool
    {
        if ($fourcc === 'EXIF') {
            // Some writers start the chunk with the JPEG "Exif" identifier.
            $tiff = str_starts_with($body, "Exif\x00\x00") ? substr($body, 6) : $body;
            if (!$copyright['ownExif'] && $copyright['exif'] === [] && $tiff === $body
                && CopyrightKeeper::isOwnExif($tiff, false)) {
                return $copyright['ownExif'] = true;
            }
            $tags = CopyrightKeeper::exifTags($tiff);
            if (!$copyright['ownExif'] && $copyright['exif'] === [] && $tags !== []) {
                $copyright['exif'] = $tags;
                $copyright['exifBlock'] = $index;
            }
        } elseif ($fourcc === 'XMP ') {
            if (!$copyright['ownXmp'] && $copyright['xmp'] === null && ($built = CopyrightKeeper::buildXmp($body)) !== null) {
                if ($built[0] === $body) {
                    return $copyright['ownXmp'] = true;
                }
                $copyright['xmp'] = $built;
                $copyright['xmpBlock'] = $index;
            }
        }

        return false;
    }

    /**
     * Appends the new EXIF and XMP chunks, as the WebP specification wants
     * them at the end. Only extended files (with a VP8X header) can hold them.
     * The Orientation tag is not written: WebP viewers ignore it.
     *
     * @param list<array{0: string, 1: string}> $chunks
     * @param MetadataBlock[] $removed
     * @return list<array{0: string, 1: string}>
     */
    private function addCopyrightChunks(array $chunks, array $copyright, array &$removed): array
    {
        if (($chunks[0][0] ?? null) !== 'VP8X') {
            return $chunks;
        }
        $tiff = CopyrightKeeper::buildExif(null, $copyright['exif']);
        if ($tiff !== null) {
            $chunks[] = ['EXIF', self::chunk('EXIF', $tiff)];
            CopyrightKeeper::markKept($removed, $copyright['exifBlock'], CopyrightKeeper::exifFieldNames(false, $copyright['exif']));
        }
        if ($copyright['xmp'] !== null) {
            $chunks[] = ['XMP ', self::chunk('XMP ', $copyright['xmp'][0])];
            CopyrightKeeper::markKept($removed, $copyright['xmpBlock'], $copyright['xmp'][1]);
        }

        return $chunks;
    }

    private static function chunk(string $fourcc, string $body): string
    {
        return $fourcc . pack('V', strlen($body)) . $body . (strlen($body) % 2 === 1 ? "\x00" : '');
    }
}
