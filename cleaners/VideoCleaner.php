<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * Removes metadata from MP4, MOV, 3GP and M4A files.
 *
 * Removed: the "udta" and "meta" boxes of the movie and of every track
 * (GPS ©xyz and loci, make, model, software, Apple keys/ilst...), XMP "uuid"
 * boxes, top-level metadata boxes and unknown top-level boxes that hold no
 * media data.
 *
 * Each removed box is replaced by a "free" box of the same size filled with
 * zeros, so no offset in the file changes and the sample tables (stco/co64)
 * stay valid without being rewritten. The audio and video data are never
 * touched. The work is done on a copy that replaces the original only when
 * complete.
 */
final class VideoCleaner implements CleanerInterface
{
    /** Largest "moov" box loaded in memory. */
    public const MAX_MOOV_BYTES = 268435456;

    /** Top-level boxes that are kept as they are. */
    private const KEEP_TOP = ['ftyp', 'moov', 'mdat', 'wide', 'moof', 'mfra', 'sidx', 'ssix', 'styp', 'emsg', 'prft', 'pdin', 'mdia'];

    /** Free-space boxes: kept, but their content is zeroed (old metadata often hides there). */
    private const FREE_TYPES = ['free', 'skip'];

    /** Containers walked to find nested metadata and the chunk offset tables. */
    private const CONTAINERS = ['trak', 'mdia', 'minf', 'stbl', 'edts', 'dinf', 'mvex'];

    /**
     * Deepest nesting of container boxes accepted below "moov". Real files
     * use 5 or 6 levels; a crafted file nesting thousands of boxes would
     * otherwise exhaust the memory with the recursion.
     */
    public const MAX_DEPTH = 32;

    private const METADATA_BOXES = ['udta', 'meta'];

    private const MAX_FIELD_BYTES = 4096;

    /**
     * udta atoms kept when the copyright information is kept: QuickTime
     * ©cpy (copyright) and ©aut (author), 3GPP/ISO cprt and auth.
     */
    private const COPYRIGHT_ATOMS = ["\xA9cpy", "\xA9aut", 'cprt', 'auth'];

    /** iTunes-style meta items kept: copyright and artist. */
    private const COPYRIGHT_ITEMS = ['cprt', "\xA9ART", 'auth'];

    /** QuickTime metadata keys kept: Apple names, and the plain names ffmpeg writes. */
    private const COPYRIGHT_KEYS = [
        'com.apple.quicktime.copyright', 'com.apple.quicktime.author', 'com.apple.quicktime.artist',
        'copyright', 'author', 'artist',
    ];

    /** Largest top-level XMP box read to keep its copyright information. */
    private const MAX_COPYRIGHT_BOX_BYTES = 4194304;

    /**
     * @param string $format format group reported in the result (video, or audio for M4A)
     */
    public function __construct(private readonly string $format = FormatDetector::FORMAT_VIDEO)
    {
    }

    public function clean(string $path, CleanOptions $options): CleanResult
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new InternalErrorException('Cannot read file.');
        }
        try {
            $fileSize = (int)fstat($fh)['size'];
            [$patches, $removed] = $this->plan($fh, $fileSize, $options);
        } finally {
            fclose($fh);
        }

        if ($patches === []) {
            return new CleanResult($this->format, false, $removed);
        }
        $this->applyPatches($path, $patches);

        return new CleanResult($this->format, true, $removed);
    }

    /**
     * Works out which byte ranges become free boxes.
     *
     * @param resource $fh
     * @return array{0: array<int, array{size: int, large: bool}>, 1: MetadataBlock[]}
     */
    private function plan($fh, int $fileSize, CleanOptions $options): array
    {
        $top = IsoBmff::topLevelBoxes($fh, $fileSize);
        $moovs = array_values(array_filter($top, static fn($b) => $b['type'] === 'moov'));
        if (count($moovs) !== 1) {
            throw new CleanerException(sprintf('Expected one "moov" box, found %d.', count($moovs)));
        }
        if (!in_array('mdat', array_column($top, 'type'), true) && !in_array('moof', array_column($top, 'type'), true)) {
            throw new CleanerException('No media data found.');
        }
        $moovBox = $moovs[0];
        // The "moov" box is read into memory: keep it within the free memory.
        if ($moovBox['size'] > min(self::MAX_MOOV_BYTES, MetadataCleanerService::memoryBudget())) {
            throw new CleanerException('The "moov" box is too large.');
        }
        $moov = IsoBmff::readAt($fh, $moovBox['start'], $moovBox['size']);
        if (str_contains(substr($moov, 8, 16), 'cmov')) {
            throw new CleanerException('Compressed QuickTime headers are not supported.');
        }

        $patches = [];
        $removed = [];
        $chunkOffsets = [];
        $this->walk($moov, $moovBox['header'], $moovBox['size'], 'moov', $moovBox['start'], $patches, $removed, $chunkOffsets, $options);

        $fragmented = in_array('moof', array_column($top, 'type'), true);
        foreach ($top as $box) {
            $type = $box['type'];
            if (in_array($type, self::KEEP_TOP, true)) {
                continue;
            }
            if ($type === 'uuid' && $box['uuid'] !== IsoBmff::XMP_UUID) {
                continue;
            }
            // Never touch a box that holds media data the sample tables point to.
            if ($fragmented || $this->holdsChunk($box, $chunkOffsets)) {
                continue;
            }
            if (in_array($type, self::FREE_TYPES, true)) {
                if ($box['size'] - $box['header'] > 0 && $this->hasNonZero($fh, $box)) {
                    $patches[$box['start']] = ['size' => $box['size'], 'large' => $box['header'] === 16];
                }
                continue;
            }
            $isXmp = $type === 'uuid';
            if ($isXmp && $options->keepCopyright && $box['size'] <= self::MAX_COPYRIGHT_BOX_BYTES) {
                $raw = IsoBmff::readAt($fh, $box['start'], $box['size']);
                $kept = $this->copyrightBox($raw, $box['header'], true);
                if ($kept !== null && $kept[0] === $raw) {
                    continue;
                }
                if ($kept !== null) {
                    $patches[$box['start']] = ['size' => $box['size'], 'large' => false, 'replace' => $kept[0]];
                    $removed[] = (new MetadataBlock(
                        MetadataBlock::TYPE_XMP,
                        'uuid:XMP',
                        $box['size'],
                        $options->collectPayloads && $box['size'] - $box['header'] <= $options->maxPayloadBytes ? substr($raw, $box['header']) : null,
                    ))->withKeptFields($kept[1]);
                    continue;
                }
            }
            $payload = null;
            if ($options->collectPayloads && $isXmp && $box['size'] - $box['header'] <= $options->maxPayloadBytes) {
                $payload = IsoBmff::readAt($fh, $box['start'] + $box['header'], $box['size'] - $box['header']);
            }
            $patches[$box['start']] = ['size' => $box['size'], 'large' => $box['header'] >= 16 && $type !== 'uuid'];
            $removed[] = new MetadataBlock(
                $isXmp ? MetadataBlock::TYPE_XMP : MetadataBlock::TYPE_QUICKTIME,
                $isXmp ? 'uuid:XMP' : IsoBmff::printable($type),
                $box['size'],
                $payload,
            );
        }

        return [$patches, $removed];
    }

    /**
     * @param array<int, array{size: int, large: bool}> $patches
     * @param MetadataBlock[] $removed
     * @param int[] $chunkOffsets
     */
    private function walk(string $data, int $start, int $end, string $path, int $base, array &$patches, array &$removed, array &$chunkOffsets, CleanOptions $options, int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new CleanerException('Boxes nested too deeply.');
        }
        foreach (IsoBmff::boxes($data, $start, $end) as $box) {
            $type = $box['type'];
            $location = $path . '/' . IsoBmff::printable($type);
            $isXmp = $type === 'uuid' && substr($data, $box['start'] + $box['header'] - 16, 16) === IsoBmff::XMP_UUID;

            if ($options->keepCopyright && (in_array($type, self::METADATA_BOXES, true) || $isXmp)) {
                $raw = substr($data, $box['start'], $box['size']);
                $kept = $this->copyrightBox($raw, $box['header'], $isXmp);
                if ($kept !== null && $kept[0] === $raw) {
                    // Holds nothing but the copyright information (written by this module).
                    continue;
                }
                if ($kept !== null) {
                    // Rewritten in place with only the copyright information, followed by a free box.
                    $body = substr($raw, $box['header']);
                    $patches[$base + $box['start']] = ['size' => $box['size'], 'large' => $box['header'] === 16, 'replace' => $kept[0]];
                    $removed[] = (new MetadataBlock(
                        $isXmp ? MetadataBlock::TYPE_XMP : MetadataBlock::TYPE_QUICKTIME,
                        $isXmp ? $path . '/uuid:XMP' : $location,
                        $box['size'],
                        $options->collectPayloads && $isXmp && strlen($body) <= $options->maxPayloadBytes ? $body : null,
                        $options->collectPayloads && !$isXmp ? $this->describe($type, $body, $location) : [],
                    ))->withKeptFields($kept[1]);
                    continue;
                }
            }
            if (in_array($type, self::METADATA_BOXES, true) || $isXmp) {
                $patches[$base + $box['start']] = ['size' => $box['size'], 'large' => $box['header'] === 16];
                $body = substr($data, $box['start'] + $box['header'], $box['size'] - $box['header']);
                $removed[] = new MetadataBlock(
                    $isXmp ? MetadataBlock::TYPE_XMP : MetadataBlock::TYPE_QUICKTIME,
                    $isXmp ? $path . '/uuid:XMP' : $location,
                    $box['size'],
                    $options->collectPayloads && $isXmp && strlen($body) <= $options->maxPayloadBytes ? $body : null,
                    $options->collectPayloads && !$isXmp ? $this->describe($type, $body, $location) : [],
                );
                continue;
            }
            if (in_array($type, self::FREE_TYPES, true)) {
                $body = substr($data, $box['start'] + $box['header'], $box['size'] - $box['header']);
                if (trim($body, "\x00") !== '') {
                    $patches[$base + $box['start']] = ['size' => $box['size'], 'large' => $box['header'] === 16];
                }
                continue;
            }
            if ($type === 'stco' || $type === 'co64') {
                $this->readChunkOffsets($data, $box, $type === 'co64', $chunkOffsets);
                continue;
            }
            if (in_array($type, self::CONTAINERS, true)) {
                $this->walk($data, $box['start'] + $box['header'], $box['start'] + $box['size'], $location, $base, $patches, $removed, $chunkOffsets, $options, $depth + 1);
            }
        }
    }

    /**
     * @param int[] $offsets
     */
    private function readChunkOffsets(string $data, array $box, bool $is64, array &$offsets): void
    {
        $p = $box['start'] + $box['header'] + 4;
        $end = $box['start'] + $box['size'];
        if ($p + 4 > $end) {
            return;
        }
        $count = unpack('N', $data, $p)[1];
        $p += 4;
        $step = $is64 ? 8 : 4;
        $count = min($count, intdiv($end - $p, $step));
        // Only the smallest and largest offsets per table are needed to know
        // which byte ranges hold media data.
        $min = PHP_INT_MAX;
        $max = -1;
        for ($i = 0; $i < $count; $i++, $p += $step) {
            $offset = $is64 ? unpack('J', $data, $p)[1] : unpack('N', $data, $p)[1];
            $min = min($min, $offset);
            $max = max($max, $offset);
        }
        if ($max >= 0) {
            $offsets[] = $min;
            $offsets[] = $max;
        }
    }

    /**
     * @param int[] $chunkOffsets min/max pairs
     */
    private function holdsChunk(array $box, array $chunkOffsets): bool
    {
        $boxEnd = $box['start'] + $box['size'];
        for ($i = 0; $i + 1 < count($chunkOffsets); $i += 2) {
            // The media of one track spans [min, max]: any overlap counts.
            if ($chunkOffsets[$i] < $boxEnd && $chunkOffsets[$i + 1] >= $box['start']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param resource $fh
     */
    private function hasNonZero($fh, array $box): bool
    {
        $pos = $box['start'] + $box['header'];
        $end = $box['start'] + $box['size'];
        while ($pos < $end) {
            $len = min(1048576, $end - $pos);
            if (trim(IsoBmff::readAt($fh, $pos, $len), "\x00") !== '') {
                return true;
            }
            $pos += $len;
        }

        return false;
    }

    /**
     * Turns each planned range into a zero-filled free box of the same size.
     *
     * @param array<int, array{size: int, large: bool}> $patches
     */
    private function applyPatches(string $path, array $patches): void
    {
        $writes = [];
        foreach ($patches as $offset => $patch) {
            if (isset($patch['replace'])) {
                // A smaller box holding the kept copyright information, then a free box for the rest.
                $rest = $patch['size'] - strlen($patch['replace']);
                $writes[$offset] = $rest > 0 ? $patch['replace'] . pack('N', $rest) . 'free' : $patch['replace'];
                if ($rest > 8) {
                    $writes[$offset + strlen($patch['replace']) + 8] = $rest - 8;
                }
                continue;
            }
            $header = $patch['large']
                ? pack('N', 1) . 'free' . pack('J', $patch['size'])
                : pack('N', $patch['size']) . 'free';
            $writes[$offset] = $header;
            if ($patch['size'] > strlen($header)) {
                $writes[$offset + strlen($header)] = $patch['size'] - strlen($header);
            }
        }
        FilePatcher::apply($path, $writes);
    }

    /**
     * The new content of a udta, meta or XMP uuid box that holds copyright
     * information: a box of at most the same size holding only that
     * information, with the names of the kept fields for the log. Returns
     * null when there is nothing to keep, the box cannot be read, or the rest
     * of the space would be too small for a free box: the box is then
     * removed as usual.
     *
     * - udta: the ©cpy, ©aut, cprt and auth atoms, the copyright properties of an XMP_ atom, and the copyright items of a meta box inside it;
     * - meta: the copyright, artist and author items, iTunes style (cprt, ©ART, auth) or Apple keys (mdta);
     * - XMP: a new packet with the copyright properties, padded to the same size.
     *
     * @return array{0: string, 1: string[]}|null
     */
    private function copyrightBox(string $raw, int $header, bool $isXmp): ?array
    {
        $type = substr($raw, 4, 4);
        $body = substr($raw, $header);
        if ($isXmp) {
            $built = CopyrightKeeper::buildXmp($body, strlen($body));

            return $built === null ? null : [substr($raw, 0, $header) . $built[0], $built[1]];
        }
        try {
            $kept = $type === 'meta' ? $this->copyrightMeta($body) : $this->copyrightUdta($body);
        } catch (CleanerException) {
            return null;
        }
        if ($kept === null) {
            return null;
        }
        $box = pack('N', 8 + strlen($kept[0])) . $type . $kept[0];
        $rest = strlen($raw) - strlen($box);
        if ($rest < 0 || ($rest > 0 && $rest < 8)) {
            return null;
        }

        return [$box, $kept[1]];
    }

    /**
     * @return array{0: string, 1: string[]}|null body of the new udta box, kept field names
     */
    private function copyrightUdta(string $body): ?array
    {
        $kept = '';
        $names = [];
        foreach (IsoBmff::boxes($body, 0, strlen($body)) as $child) {
            if (in_array($child['type'], self::COPYRIGHT_ATOMS, true)
                && $this->isTextAtom($child['type'], substr($body, $child['start'] + $child['header'], $child['size'] - $child['header']))) {
                $kept .= substr($body, $child['start'], $child['size']);
                $names[] = 'QuickTime:' . self::atomName($child['type']);
            } elseif ($child['type'] === 'XMP_') {
                // QuickTime (MOV) files keep their XMP packet in a udta/XMP_ atom.
                $xmp = CopyrightKeeper::buildXmp(substr($body, $child['start'] + $child['header'], $child['size'] - $child['header']));
                if ($xmp !== null) {
                    $kept .= pack('N', 8 + strlen($xmp[0])) . 'XMP_' . $xmp[0];
                    array_push($names, ...$xmp[1]);
                }
            } elseif ($child['type'] === 'meta') {
                $meta = $this->copyrightMeta(substr($body, $child['start'] + $child['header'], $child['size'] - $child['header']));
                if ($meta !== null) {
                    $kept .= pack('N', 8 + strlen($meta[0])) . 'meta' . $meta[0];
                    array_push($names, ...$meta[1]);
                }
            }
        }

        return $names === [] ? null : [$kept, array_values(array_unique($names))];
    }

    /**
     * @return array{0: string, 1: string[]}|null body of the new meta box, kept field names
     */
    private function copyrightMeta(string $body): ?array
    {
        // QuickTime meta starts with its children; ISO meta is a full box
        // with 4 bytes of version and flags first.
        $prefix = substr($body, 4, 4) === 'hdlr' ? '' : substr($body, 0, 4);
        $hdlr = $keys = $ilst = null;
        foreach (IsoBmff::boxes($body, strlen($prefix), strlen($body)) as $child) {
            match ($child['type']) {
                'hdlr' => $hdlr ??= $child,
                'keys' => $keys ??= $child,
                'ilst' => $ilst ??= $child,
                default => null,
            };
        }
        if ($hdlr === null || $ilst === null) {
            return null;
        }

        $keyNames = [];
        if ($keys !== null) {
            $p = $keys['start'] + $keys['header'] + 8;
            $end = $keys['start'] + $keys['size'];
            $index = 1;
            while ($p + 8 <= $end) {
                $size = unpack('N', $body, $p)[1];
                if ($size < 8 || $p + $size > $end) {
                    return null;
                }
                $keyNames[$index++] = [substr($body, $p + 8, $size - 8), substr($body, $p, $size)];
                $p += $size;
            }
        }

        $items = '';
        $newKeys = '';
        $keyCount = 0;
        $names = [];
        foreach (IsoBmff::boxes($body, $ilst['start'] + $ilst['header'], $ilst['start'] + $ilst['size']) as $item) {
            $raw = substr($body, $item['start'], $item['size']);
            if (!$this->isTextItem($body, $item)) {
                continue;
            }
            $key = $keyNames[unpack('N', $item['type'])[1]] ?? null;
            if ($key !== null) {
                if (!in_array($key[0], self::COPYRIGHT_KEYS, true) || isset($names['QuickTime:' . $key[0]])) {
                    continue;
                }
                // Items refer to keys by their position: renumber them.
                $keyCount++;
                $newKeys .= $key[1];
                $raw = substr($raw, 0, 4) . pack('N', $keyCount) . substr($raw, 8);
                $names['QuickTime:' . $key[0]] = true;
            } elseif (in_array($item['type'], self::COPYRIGHT_ITEMS, true)) {
                $names['QuickTime:' . self::atomName($item['type'])] = true;
            } else {
                continue;
            }
            $items .= $raw;
        }
        if ($names === []) {
            return null;
        }

        $new = $prefix . substr($body, $hdlr['start'], $hdlr['size']);
        if ($keys !== null) {
            $keysBody = substr($body, $keys['start'] + $keys['header'], 4) . pack('N', $keyCount) . $newKeys;
            $new .= pack('N', 8 + strlen($keysBody)) . 'keys' . $keysBody;
        }
        $new .= pack('N', 8 + strlen($items)) . 'ilst' . $items;

        return [$new, array_keys($names)];
    }

    /**
     * True when a kept udta atom holds nothing but text of at most
     * CopyrightKeeper::MAX_VALUE_BYTES, so that no other data is kept:
     * QuickTime ©cpy/©aut entries (length, language, text), or 3GPP
     * cprt/auth full boxes (version, flags, language, UTF-8 or UTF-16 text).
     */
    private function isTextAtom(string $type, string $value): bool
    {
        if (str_starts_with($type, "\xA9")) {
            $p = 0;
            $len = strlen($value);
            $total = 0;
            while ($p < $len) {
                if ($p + 4 > $len) {
                    return false;
                }
                $size = unpack('n', $value, $p)[1];
                $text = substr($value, $p + 4, $size);
                $total += $size;
                if ($p + 4 + $size > $len || $text === '' || !CopyrightKeeper::isText($text, false) || $total > CopyrightKeeper::MAX_VALUE_BYTES) {
                    return false;
                }
                $p += 4 + $size;
            }

            return $total > 0;
        }
        $text = substr($value, 6);
        if (strlen($value) < 8 || strlen($text) > CopyrightKeeper::MAX_VALUE_BYTES + 2) {
            return false;
        }
        if (str_starts_with($text, "\xFE\xFF")) {
            // UTF-16 with byte order mark, ending with a 16-bit NUL.
            $utf16 = substr($text, 2, -2);
            if (!str_ends_with($text, "\x00\x00") || strlen($utf16) % 2 !== 0 || !mb_check_encoding($utf16, 'UTF-16BE')) {
                return false;
            }
            $text = mb_convert_encoding($utf16, 'UTF-8', 'UTF-16BE');
        } elseif (str_ends_with($text, "\x00") && substr_count($text, "\x00") === 1) {
            $text = substr($text, 0, -1);
        } else {
            return false;
        }

        return $text !== '' && CopyrightKeeper::isText($text);
    }

    /**
     * True when an ilst item holds exactly one "data" box with UTF-8 text of
     * at most CopyrightKeeper::MAX_VALUE_BYTES.
     */
    private function isTextItem(string $body, array $item): bool
    {
        try {
            $children = IsoBmff::boxes($body, $item['start'] + $item['header'], $item['start'] + $item['size']);
        } catch (CleanerException) {
            return false;
        }
        if (count($children) !== 1 || $children[0]['type'] !== 'data' || $children[0]['size'] < 17) {
            return false;
        }
        $data = $children[0];
        $dataType = unpack('N', $body, $data['start'] + 8)[1] & 0xFFFFFF;
        $text = substr($body, $data['start'] + 16, $data['size'] - 16);

        return $dataType === 1 && CopyrightKeeper::isText($text);
    }

    /**
     * Decodes the fields of a removed udta or meta box for the log.
     *
     * @return array<string, string>
     */
    private function describe(string $type, string $body, string $location): array
    {
        try {
            return $type === 'meta' ? $this->describeMeta($body, $location) : $this->describeUdta($body, $location);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private function describeUdta(string $body, string $location): array
    {
        $fields = [];
        foreach (IsoBmff::boxes($body, 0, strlen($body)) as $child) {
            $name = 'QuickTime:' . self::atomName($child['type']);
            $value = substr($body, $child['start'] + $child['header'], $child['size'] - $child['header']);
            if (($child['type'][0] ?? '') === "\xA9") {
                // QuickTime international text: 16-bit length, 16-bit language, text.
                $value = strlen($value) >= 4 ? substr($value, 4, unpack('n', $value)[1]) : '';
            } elseif ($child['type'] === 'meta') {
                $fields += $this->describeMeta($value, $location . '/meta');
                continue;
            } elseif (strlen($value) > self::MAX_FIELD_BYTES || !preg_match('/^[\x20-\x7E\x{80}-\x{10FFFF}]*$/u', $value)) {
                $value = '';
            }
            $fields[$name] = $value;
        }

        return $fields;
    }

    /**
     * Apple "mdta" metadata: a keys box with the names and an ilst box with
     * the values, or iTunes-style ilst items.
     *
     * @return array<string, string>
     */
    private function describeMeta(string $body, string $location): array
    {
        // QuickTime meta starts with its children; ISO meta is a full box
        // with 4 bytes of version and flags first.
        $children = IsoBmff::boxes($body, substr($body, 4, 4) === 'hdlr' ? 0 : 4, strlen($body));
        $keys = [];
        $ilst = null;
        foreach ($children as $child) {
            if ($child['type'] === 'keys') {
                $p = $child['start'] + $child['header'] + 8;
                $end = $child['start'] + $child['size'];
                $index = 1;
                while ($p + 8 <= $end) {
                    $size = unpack('N', $body, $p)[1];
                    if ($size < 8 || $p + $size > $end) {
                        break;
                    }
                    $keys[$index++] = substr($body, $p + 8, $size - 8);
                    $p += $size;
                }
            } elseif ($child['type'] === 'ilst') {
                $ilst = $child;
            }
        }
        $fields = [];
        if ($ilst !== null) {
            foreach (IsoBmff::boxes($body, $ilst['start'] + $ilst['header'], $ilst['start'] + $ilst['size']) as $item) {
                $index = unpack('N', $item['type'])[1];
                $name = $keys[$index] ?? self::atomName($item['type']);
                $value = '';
                foreach (IsoBmff::boxes($body, $item['start'] + $item['header'], $item['start'] + $item['size']) as $data) {
                    if ($data['type'] === 'data' && $data['size'] >= 16) {
                        $dataType = unpack('N', $body, $data['start'] + 8)[1] & 0xFFFFFF;
                        $raw = substr($body, $data['start'] + 16, min($data['size'] - 16, self::MAX_FIELD_BYTES));
                        $value = $dataType === 1 ? $raw : '';
                    }
                }
                $fields['QuickTime:' . $name] = $value;
            }
        }

        return $fields;
    }

    private static function atomName(string $type): string
    {
        return str_starts_with($type, "\xA9") ? '©' . IsoBmff::printable(substr($type, 1)) : IsoBmff::printable($type);
    }
}
