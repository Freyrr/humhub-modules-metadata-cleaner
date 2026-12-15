<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

/**
 * Removes metadata chunks from PNG (and APNG) files.
 *
 * Only chunks needed to display the image are kept; text chunks (where XMP
 * also lives), eXIf, tIME and every unknown chunk are dropped. Image data
 * chunks are copied byte for byte.
 */
final class PngCleaner implements CleanerInterface
{
    private const SIGNATURE = "\x89PNG\r\n\x1A\n";

    private const KEEP = [
        'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'pHYs', 'bKGD', 'hIST',
        'sPLT', 'cICP', 'mDCV', 'mDCv', 'cLLI', 'cLLi', 'acTL', 'fcTL', 'fdAT',
    ];

    private const MAX_TEXT_BYTES = 65536;

    private const XMP_KEYWORD = 'XML:com.adobe.xmp';

    /** Standard PNG text keywords kept when the copyright information is kept. */
    private const COPYRIGHT_KEYWORDS = ['Copyright', 'Author'];

    public function clean(string $path, CleanOptions $options): CleanResult
    {
        $data = FileIo::read($path);
        [$clean, $removed] = $this->cleanBytes($data, $options);
        if ($clean === $data) {
            return new CleanResult(FormatDetector::FORMAT_PNG, false, $removed);
        }
        FileIo::replace($path, $clean);

        return new CleanResult(FormatDetector::FORMAT_PNG, true, $removed);
    }

    /**
     * @return array{0: string, 1: MetadataBlock[]}
     */
    public function cleanBytes(string $data, CleanOptions $options): array
    {
        if (!str_starts_with($data, self::SIGNATURE)) {
            throw new CleanerException('Not a PNG file.');
        }
        $len = strlen($data);
        $pos = 8;
        $out = [self::SIGNATURE];
        $removed = [];
        $copyright = ['ownExif' => false, 'ownXmp' => false, 'exif' => [], 'exifBlock' => null, 'xmp' => null, 'xmpBlock' => null];
        $orientation = null;
        $orientationBlock = null; // index in $removed of the chunk the orientation comes from
        $keptOwnExif = false;
        $afterHeader = null;
        $ended = false;

        while ($pos + 12 <= $len) {
            $size = unpack('N', $data, $pos)[1];
            $type = substr($data, $pos + 4, 4);
            if ($size > 0x7FFFFFFF || $pos + 12 + $size > $len || !preg_match('/^[A-Za-z]{4}$/', $type)) {
                throw new CleanerException(sprintf('Invalid PNG chunk at offset %d.', $pos));
            }
            $chunk = substr($data, $pos, 12 + $size);
            $body = substr($data, $pos + 8, $size);
            $pos += 12 + $size;

            if ($options->keepCopyright && $this->collectCopyright($type, $body, $chunk, count($removed), $copyright, $options->keepOrientation)) {
                // A copyright text chunk, or a chunk this module wrote: kept as it is.
                $out[] = $chunk;
                continue;
            }
            if ($type === 'eXIf' && $options->keepCopyright) {
                if ($orientation === null && !$copyright['ownExif']) {
                    $orientation = TiffHeader::orientation($body);
                    $orientationBlock = $orientation !== null ? count($removed) : null;
                }
            } elseif ($type === 'eXIf' && $options->keepOrientation && !$keptOwnExif && TiffHeader::isOrientationOnly($body)) {
                $out[] = $chunk;
                $keptOwnExif = true;
                continue;
            }
            if (in_array($type, self::KEEP, true)) {
                $out[] = $chunk;
                if ($type === 'IHDR' && $afterHeader === null) {
                    $afterHeader = count($out);
                }
                if ($type === 'IEND') {
                    $ended = true;
                    break;
                }
                continue;
            }

            if ($type === 'eXIf' && $orientation === null && !$options->keepCopyright) {
                $orientation = TiffHeader::orientation($body);
                $orientationBlock = $orientation !== null ? count($removed) : null;
            }
            [$blockType, $location, $payload] = $this->describe($type, $body);
            $removed[] = new MetadataBlock(
                $blockType,
                $location,
                strlen($chunk),
                $options->collectPayloads && strlen($payload) <= $options->maxPayloadBytes ? $payload : null,
            );
        }

        if (!$ended || $afterHeader === null) {
            throw new CleanerException('Truncated PNG file.');
        }
        if ($pos < $len && trim(substr($data, $pos), "\x00") !== '') {
            $removed[] = new MetadataBlock(MetadataBlock::TYPE_OTHER, 'trailer', $len - $pos);
        }
        if ($removed === []) {
            return [$data, []];
        }
        if ($options->keepCopyright) {
            $keepOrientation = $options->keepOrientation && !$copyright['ownExif'] && $orientation !== null && $orientation !== 1;
            $chunks = [];
            $tiff = CopyrightKeeper::buildExif($keepOrientation ? $orientation : null, $copyright['exif']);
            if ($tiff !== null) {
                $chunks[] = self::chunk('eXIf', $tiff);
                if ($keepOrientation) {
                    CopyrightKeeper::markKept($removed, $orientationBlock, [TiffHeader::ORIENTATION_FIELD]);
                }
                CopyrightKeeper::markKept($removed, $copyright['exifBlock'], CopyrightKeeper::exifFieldNames(false, $copyright['exif']));
            }
            if ($copyright['xmp'] !== null) {
                $chunks[] = self::xmpChunk($copyright['xmp'][0]);
                CopyrightKeeper::markKept($removed, $copyright['xmpBlock'], $copyright['xmp'][1]);
            }
            array_splice($out, $afterHeader, 0, $chunks);
        } elseif ($options->keepOrientation && !$keptOwnExif && $orientation !== null && $orientation !== 1) {
            array_splice($out, $afterHeader, 0, [self::chunk('eXIf', TiffHeader::buildOrientationOnly($orientation))]);
            $removed[$orientationBlock] = $removed[$orientationBlock]->withKeptFields([TiffHeader::ORIENTATION_FIELD]);
        }

        return [implode('', $out), $removed];
    }

    public static function chunk(string $type, string $body): string
    {
        return pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));
    }

    /**
     * An uncompressed iTXt chunk holding an XMP packet.
     */
    private static function xmpChunk(string $packet): string
    {
        return self::chunk('iTXt', self::XMP_KEYWORD . "\x00\x00\x00\x00\x00" . $packet);
    }

    /**
     * Notes the copyright fields of a chunk that is going to be removed.
     * Returns true when the chunk is kept as it is: a text chunk with the
     * Copyright or Author keyword, or an eXIf/XMP chunk this module wrote.
     *
     * @param int $index index the chunk will have in the list of removed blocks
     */
    private function collectCopyright(string $type, string $body, string $chunk, int $index, array &$copyright, bool $keepOrientation): bool
    {
        if (in_array($type, ['tEXt', 'zTXt', 'iTXt'], true)
            && in_array(explode("\x00", $body, 2)[0], self::COPYRIGHT_KEYWORDS, true)) {
            return true;
        }
        if ($type === 'eXIf') {
            if (!$copyright['ownExif'] && $copyright['exif'] === [] && CopyrightKeeper::isOwnExif($body, $keepOrientation)) {
                return $copyright['ownExif'] = true;
            }
            $tags = CopyrightKeeper::exifTags($body);
            if (!$copyright['ownExif'] && $copyright['exif'] === [] && $tags !== []) {
                $copyright['exif'] = $tags;
                $copyright['exifBlock'] = $index;
            }
        } elseif ($type === 'iTXt' && str_starts_with($body, self::XMP_KEYWORD . "\x00")) {
            [, , $packet] = $this->describe($type, $body);
            if (!$copyright['ownXmp'] && $copyright['xmp'] === null && ($built = CopyrightKeeper::buildXmp($packet)) !== null) {
                if (self::xmpChunk($built[0]) === $chunk) {
                    return $copyright['ownXmp'] = true;
                }
                $copyright['xmp'] = $built;
                $copyright['xmpBlock'] = $index;
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: string, 2: string} block type, location, payload for the log
     */
    private function describe(string $type, string $body): array
    {
        switch ($type) {
            case 'eXIf':
                return [MetadataBlock::TYPE_EXIF, 'eXIf', $body];
            case 'tEXt':
                [$keyword, $text] = array_pad(explode("\x00", $body, 2), 2, '');
                return [MetadataBlock::TYPE_TEXT, 'tEXt:' . $keyword, $text];
            case 'zTXt':
                [$keyword, $rest] = array_pad(explode("\x00", $body, 2), 2, '');
                $text = strlen($rest) > 1 ? @zlib_decode(substr($rest, 1), self::MAX_TEXT_BYTES) : '';
                return [MetadataBlock::TYPE_TEXT, 'zTXt:' . $keyword, $text === false ? '' : $text];
            case 'iTXt':
                [$keyword, $rest] = array_pad(explode("\x00", $body, 2), 2, '');
                $compressed = ($rest[0] ?? "\x00") === "\x01";
                $parts = explode("\x00", substr($rest, 2), 3);
                $text = $parts[2] ?? '';
                if ($compressed) {
                    $text = @zlib_decode($text, self::MAX_TEXT_BYTES);
                    $text = $text === false ? '' : $text;
                }
                if ($keyword === 'XML:com.adobe.xmp') {
                    return [MetadataBlock::TYPE_XMP, 'iTXt:' . $keyword, $text];
                }
                return [MetadataBlock::TYPE_TEXT, 'iTXt:' . $keyword, $text];
            default:
                return [MetadataBlock::TYPE_OTHER, $type, ''];
        }
    }
}
