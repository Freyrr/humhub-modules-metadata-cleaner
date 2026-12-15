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
        $copyright = new CopyrightCollector($options->keepOrientation);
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

            if ($options->keepCopyright && ($text = $this->copyrightText($type, $body)) !== null) {
                // Standard Copyright and Author text chunks are kept, rewritten as plain,
                // uncompressed text (a chunk that is already so stays as it is).
                $out[] = $text;
                if ($text !== $chunk) {
                    [$blockType, $location] = $this->describe($type, $body);
                    $removed[] = (new MetadataBlock($blockType, $location, strlen($chunk)))
                        ->withKeptFields([strtoupper($blockType) . ':' . $location]);
                }
                continue;
            }
            if ($options->keepCopyright && ($type === 'eXIf' || $this->xmpPacket($type, $body) !== null)) {
                // Collected, merged and written back after the loop; the slot keeps
                // the place of a chunk that turns out to be already clean.
                if ($type === 'eXIf') {
                    $copyright->addExif($body, $chunk, count($removed), count($out));
                } else {
                    $copyright->addXmp($this->xmpPacket($type, $body), $chunk, count($removed), count($out));
                }
                $out[] = '';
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
        if ($options->keepCopyright) {
            $tiff = $copyright->exif();
            $xmp = $copyright->xmp();
            $chunks = array_filter([
                $copyright->settle(CopyrightCollector::EXIF, $tiff === null ? null : self::chunk('eXIf', $tiff), $out, $removed, $copyright->fieldNames(CopyrightCollector::EXIF)),
                $copyright->settle(CopyrightCollector::XMP, $xmp === null ? null : self::xmpChunk($xmp[0]), $out, $removed, $xmp[1] ?? []),
            ], static fn($chunk) => $chunk !== null);
            $removed = array_values($removed);
            if ($removed === []) {
                return [$data, []];
            }
            array_splice($out, $afterHeader, 0, $chunks);

            return [implode('', $out), $removed];
        }
        if ($removed === []) {
            return [$data, []];
        }
        if ($options->keepOrientation && !$keptOwnExif && $orientation !== null && $orientation !== 1) {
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
     * For a text chunk with the standard Copyright or Author keyword whose
     * text is plain text of at most CopyrightKeeper::MAX_VALUE_BYTES: the
     * chunk rewritten uncompressed (tEXt, or iTXt for international text).
     * Null for any other chunk, which is then removed as usual.
     */
    private function copyrightText(string $type, string $body): ?string
    {
        if (!in_array($type, ['tEXt', 'zTXt', 'iTXt'], true)) {
            return null;
        }
        [$keyword, $rest] = array_pad(explode("\x00", $body, 2), 2, null);
        if ($rest === null || !in_array($keyword, self::COPYRIGHT_KEYWORDS, true)) {
            return null;
        }
        $max = CopyrightKeeper::MAX_VALUE_BYTES;
        if ($type === 'tEXt' || $type === 'zTXt') {
            $text = $type === 'tEXt' ? $rest : (($rest[0] ?? '') === "\x00" ? @zlib_decode(substr($rest, 1), $max + 1) : false);
            if (!is_string($text) || $text === '' || !CopyrightKeeper::isText($text, false)) {
                return null;
            }

            return self::chunk('tEXt', $keyword . "\x00" . $text);
        }
        // iTXt: compression flag and method, language tag, translated keyword, text.
        $parts = explode("\x00", substr($rest, 2), 3);
        if (strlen($rest) < 2 || count($parts) !== 3 || !in_array($rest[0], ["\x00", "\x01"], true) || $rest[1] !== "\x00") {
            return null;
        }
        [$lang, $translated, $text] = $parts;
        if ($rest[0] === "\x01") {
            $text = @zlib_decode($text, $max + 1);
        }
        if (!is_string($text) || $text === '' || !CopyrightKeeper::isText($text)
            || !preg_match('/^[A-Za-z0-9-]{0,35}$/', $lang) || strlen($translated) > 200 || !CopyrightKeeper::isText($translated)) {
            return null;
        }

        return self::chunk('iTXt', $keyword . "\x00\x00\x00" . $lang . "\x00" . $translated . "\x00" . $text);
    }

    /**
     * The XMP packet of an iTXt chunk, or null for any other chunk.
     */
    private function xmpPacket(string $type, string $body): ?string
    {
        return $type === 'iTXt' && str_starts_with($body, self::XMP_KEYWORD . "\x00") ? $this->describe($type, $body)[2] : null;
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
