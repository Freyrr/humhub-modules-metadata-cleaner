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
        $copyright = new CopyrightCollector(false);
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

            if ($options->keepCopyright && ($fourcc === 'EXIF' || $fourcc === 'XMP ')) {
                // Collected, merged and written back after the loop; the slot keeps
                // the place of a chunk that turns out to be already clean.
                if ($fourcc === 'EXIF') {
                    // Some writers start the chunk with the JPEG "Exif" identifier.
                    $tiff = str_starts_with($body, "Exif\x00\x00") ? substr($body, 6) : $body;
                    $copyright->addExif($tiff, $chunk, count($removed), count($chunks));
                } else {
                    $copyright->addXmp($body, $chunk, count($removed), count($chunks));
                }
                $chunks[] = ['', ''];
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

        $flags = 0;
        if ($options->keepCopyright) {
            $chunks = $this->addCopyrightChunks($chunks, $copyright, $removed);
            $removed = array_values($removed);
            $fourccs = array_column($chunks, 0);
            $flags = (in_array('EXIF', $fourccs, true) ? self::FLAG_EXIF : 0) | (in_array('XMP ', $fourccs, true) ? self::FLAG_XMP : 0);
        }
        if ($removed === []) {
            return [$data, []];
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
     * Puts back the EXIF and XMP chunks that already hold only the merged
     * copyright information, or appends new ones, as the WebP specification
     * wants them at the end. Only extended files (with a VP8X header) can
     * hold them. The Orientation tag is not written: WebP viewers ignore it.
     *
     * @param list<array{0: string, 1: string}> $chunks with empty slots for the collected chunks
     * @param MetadataBlock[] $removed
     * @return list<array{0: string, 1: string}>
     */
    private function addCopyrightChunks(array $chunks, CopyrightCollector $copyright, array &$removed): array
    {
        $extended = ($chunks[0][0] ?? null) === 'VP8X';
        $tiff = $copyright->exif(false);
        $xmp = $copyright->xmp();
        $built = [
            CopyrightCollector::EXIF => $extended && $tiff !== null ? self::chunk('EXIF', $tiff) : null,
            CopyrightCollector::XMP => $extended && $xmp !== null ? self::chunk('XMP ', $xmp[0]) : null,
        ];
        $fields = [
            CopyrightCollector::EXIF => $copyright->fieldNames(CopyrightCollector::EXIF, false),
            CopyrightCollector::XMP => $xmp[1] ?? [],
        ];
        $append = [];
        foreach ($built as $type => $chunk) {
            $same = $copyright->unchangedSource($type, $chunk);
            if ($same !== null) {
                $chunks[$same['slot']] = [$type === CopyrightCollector::EXIF ? 'EXIF' : 'XMP ', $same['raw']];
                unset($removed[$same['index']]);
                continue;
            }
            if ($chunk !== null) {
                foreach ($copyright->sources($type) as $source) {
                    CopyrightKeeper::markKept($removed, $source['index'], array_values(array_intersect($fields[$type], $source['fields'])));
                }
                $append[] = [substr($chunk, 0, 4), $chunk];
            }
        }
        $chunks = array_values(array_filter($chunks, static fn($chunk) => $chunk[0] !== ''));

        return [...$chunks, ...$append];
    }

    private static function chunk(string $fourcc, string $body): string
    {
        return $fourcc . pack('V', strlen($body)) . $body . (strlen($body) % 2 === 1 ? "\x00" : '');
    }
}
