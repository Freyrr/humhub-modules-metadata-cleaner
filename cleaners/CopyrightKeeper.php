<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

use DOMDocument;
use DOMElement;

/**
 * Picks the copyright management information (author, copyright notice,
 * credit, usage terms) out of EXIF, IPTC and XMP blocks and builds new,
 * minimal blocks that hold only those fields.
 *
 * It lets the cleaners keep that information, as 17 U.S.C. §1202 (DMCA)
 * forbids removing it, while everything else (GPS, device, dates, editing
 * history...) is still removed.
 *
 * Kept fields:
 * - EXIF: Artist, Copyright (and Orientation when the cleaner asks for it);
 * - IPTC: By-line, Credit, CopyrightNotice (and the coded character set);
 * - XMP: dc:creator, dc:rights, every xmpRights property, photoshop:Credit,
 *   tiff:Artist and tiff:Copyright, PLUS CopyrightOwner and ImageCreator.
 *
 * Only plain text is kept: every value must be valid text without control
 * characters and at most MAX_VALUE_BYTES long, and XMP values are rebuilt
 * from their text (simple values, or Seq/Bag/Alt lists of text items), so
 * that no other data can hide in the kept fields.
 *
 * The built blocks are deterministic: building again from a built block
 * gives the same bytes, so a file cleaned once is not changed again.
 */
final class CopyrightKeeper
{
    public const TAG_ARTIST = 0x013B;
    public const TAG_COPYRIGHT = 0x8298;

    /** EXIF tags kept, with their name in the log. */
    public const EXIF_TAGS = [self::TAG_ARTIST => 'Artist', self::TAG_COPYRIGHT => 'Copyright'];

    /** IPTC IIM datasets of record 2 kept, with their name in the log. */
    public const IPTC_DATASETS = [80 => 'By-line', 110 => 'Credit', 116 => 'CopyrightNotice'];

    /** XMP properties kept: namespace => local names, or null for every property of the namespace. */
    public const XMP_PROPERTIES = [
        'http://purl.org/dc/elements/1.1/' => ['creator', 'rights'],
        'http://ns.adobe.com/xap/1.0/rights/' => null,
        'http://ns.adobe.com/photoshop/1.0/' => ['Credit'],
        'http://ns.adobe.com/tiff/1.0/' => ['Artist', 'Copyright'],
        'http://ns.useplus.org/ldf/xmp/1.0/' => ['CopyrightOwner', 'ImageCreator'],
    ];

    /**
     * Prefix written for each kept namespace. The source prefixes are not
     * reused: two packets can bind the same prefix to different namespaces.
     */
    private const XMP_PREFIXES = [
        'http://purl.org/dc/elements/1.1/' => 'dc',
        'http://ns.adobe.com/xap/1.0/rights/' => 'xmpRights',
        'http://ns.adobe.com/photoshop/1.0/' => 'photoshop',
        'http://ns.adobe.com/tiff/1.0/' => 'tiff',
        'http://ns.useplus.org/ldf/xmp/1.0/' => 'plus',
    ];

    private const RDF_NS = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
    private const PHOTOSHOP_ID = "Photoshop 3.0\x00";
    /**
     * Largest kept value, in bytes. A copyright notice or an author name is
     * short: a larger value, or one that is not plain text, is not kept, so
     * that the kept fields cannot carry hidden data.
     */
    public const MAX_VALUE_BYTES = 4096;

    /** Largest kept XMP property (all its values together), in bytes. */
    private const MAX_PROPERTY_BYTES = 16384;
    private const MAX_XMP_BYTES = 4194304;

    /**
     * Marks fields of a removed block as written back into the file, so the log does not list them as removed.
     *
     * @param MetadataBlock[] $removed
     * @param string[] $fields
     */
    public static function markKept(array &$removed, ?int $index, array $fields): void
    {
        if ($index !== null && isset($removed[$index]) && $fields !== []) {
            $removed[$index] = $removed[$index]->withKeptFields(array_values(array_unique(array_merge($removed[$index]->keptFields, $fields))));
        }
    }

    /**
     * True for plain text of at most MAX_VALUE_BYTES: UTF-8 (or, when
     * $utf8Only is false, Latin-1 as older EXIF and IPTC writers use)
     * without control characters other than tab and line breaks.
     */
    public static function isText(string $value, bool $utf8Only = true): bool
    {
        if (strlen($value) > self::MAX_VALUE_BYTES) {
            return false;
        }
        if (mb_check_encoding($value, 'UTF-8')) {
            return !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{80}-\x{9F}]/u', $value);
        }

        return !$utf8Only && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/', $value);
    }

    // ---------------------------------------------------------------- EXIF

    /**
     * Copyright tags of IFD0 of a TIFF block: tag => ASCII value including
     * its final NUL. Values that are not ASCII strings are ignored.
     *
     * @return array<int, string>
     */
    public static function exifTags(string $tiff): array
    {
        $ifd = TiffHeader::readIfd0($tiff);
        if ($ifd === null) {
            return [];
        }
        $u32 = $ifd['order'] === 'II' ? 'V' : 'N';
        $tags = [];
        foreach (array_keys(self::EXIF_TAGS) as $tag) {
            $entry = $ifd['tags'][$tag] ?? null;
            if ($entry === null || $entry['type'] !== 2 || $entry['count'] < 2 || $entry['count'] > self::MAX_VALUE_BYTES) {
                continue;
            }
            if ($entry['count'] <= 4) {
                $value = substr($entry['value'], 0, $entry['count']);
            } else {
                $offset = unpack($u32, $entry['value'])[1];
                if ($offset + $entry['count'] > strlen($tiff)) {
                    continue;
                }
                $value = substr($tiff, $offset, $entry['count']);
            }
            if (!str_ends_with($value, "\x00")) {
                $value .= "\x00";
            }
            // Copyright may hold two NUL-separated parts (photographer, editor).
            $parts = explode("\x00", rtrim($value, "\x00"));
            if (trim($value, "\x00 ") !== '' && count($parts) <= 2
                && array_filter($parts, static fn($part) => !self::isText($part, false)) === []) {
                $tags[$tag] = $value;
            }
        }

        return $tags;
    }

    /**
     * A big-endian TIFF block with a single IFD holding the given tags, or
     * null when there is nothing to write.
     *
     * @param int|null $orientation Orientation value, written only when not null
     * @param array<int, string> $tags copyright tags as returned by exifTags()
     */
    public static function buildExif(?int $orientation, array $tags): ?string
    {
        $entries = [];
        if ($orientation !== null) {
            $entries[TiffHeader::TAG_ORIENTATION] = [3, 1, pack('n', $orientation) . "\x00\x00"];
        }
        foreach ($tags as $tag => $value) {
            $entries[$tag] = [2, strlen($value), $value];
        }
        if ($entries === []) {
            return null;
        }
        ksort($entries);

        $dataOffset = 8 + 2 + 12 * count($entries) + 4;
        $ifd = pack('n', count($entries));
        $data = '';
        foreach ($entries as $tag => [$type, $count, $value]) {
            if (strlen($value) <= 4) {
                $ifd .= pack('nnN', $tag, $type, $count) . str_pad($value, 4, "\x00");
                continue;
            }
            $ifd .= pack('nnN', $tag, $type, $count) . pack('N', $dataOffset + strlen($data));
            $data .= $value . (strlen($value) % 2 === 1 ? "\x00" : '');
        }

        return "MM\x00\x2A" . pack('N', 8) . $ifd . pack('N', 0) . $data;
    }

    /**
     * Names of the fields of a built EXIF block, as the EXIF reader writes them in the log.
     *
     * @param array<int, string> $tags
     * @return string[]
     */
    public static function exifFieldNames(bool $orientation, array $tags): array
    {
        $names = $orientation ? [TiffHeader::ORIENTATION_FIELD] : [];
        foreach (array_keys($tags) as $tag) {
            $names[] = 'EXIF:IFD0:' . self::EXIF_TAGS[$tag];
        }

        return $names;
    }

    // ---------------------------------------------------------------- IPTC

    /**
     * Raw IIM datasets worth keeping, from a Photoshop resource block or raw IIM.
     *
     * @return array{charset: string, datasets: list<array{0: int, 1: string}>}
     *     charset = raw 1:90 dataset or ''; datasets = [dataset number, raw dataset bytes]
     */
    public static function iptcDatasets(string $payload): array
    {
        $iim = str_starts_with($payload, self::PHOTOSHOP_ID)
            ? self::findIimResource(substr($payload, strlen(self::PHOTOSHOP_ID)))
            : $payload;
        $found = ['charset' => '', 'datasets' => []];
        if ($iim === null) {
            return $found;
        }
        $len = strlen($iim);
        $p = 0;
        while ($p + 5 <= $len && $iim[$p] === "\x1C") {
            $record = ord($iim[$p + 1]);
            $dataset = ord($iim[$p + 2]);
            $size = unpack('n', $iim, $p + 3)[1];
            if ($size & 0x8000 || $p + 5 + $size > $len) {
                break;
            }
            $raw = substr($iim, $p, 5 + $size);
            if ($record === 1 && $dataset === 90) {
                $found['charset'] = $raw;
            } elseif ($record === 2 && isset(self::IPTC_DATASETS[$dataset]) && trim(substr($raw, 5)) !== ''
                && self::isText(substr($raw, 5), false)) {
                $found['datasets'][] = [$dataset, $raw];
            }
            $p += 5 + $size;
        }
        if ($found['datasets'] === []) {
            $found['charset'] = '';
        }

        return $found;
    }

    /**
     * Raw IIM data holding only the kept datasets, or null when there are none.
     *
     * @param array{charset: string, datasets: list<array{0: int, 1: string}>} $found
     */
    public static function buildIim(array $found): ?string
    {
        if ($found['datasets'] === []) {
            return null;
        }

        return $found['charset'] . "\x1C\x02\x00\x00\x02\x00\x04" . implode('', array_column($found['datasets'], 1));
    }

    /**
     * A Photoshop image resource block ("Photoshop 3.0" + one 8BIM 0x0404
     * IPTC resource) holding only the kept datasets, or null when there are none.
     *
     * @param array{charset: string, datasets: list<array{0: int, 1: string}>} $found
     */
    public static function buildIptcResource(array $found): ?string
    {
        $iim = self::buildIim($found);
        if ($iim === null) {
            return null;
        }

        return self::PHOTOSHOP_ID . '8BIM' . pack('n', 0x0404) . "\x00\x00" . pack('N', strlen($iim))
            . $iim . (strlen($iim) % 2 === 1 ? "\x00" : '');
    }

    /**
     * @param array{charset: string, datasets: list<array{0: int, 1: string}>} $found
     * @return string[]
     */
    public static function iptcFieldNames(array $found): array
    {
        $names = [];
        foreach ($found['datasets'] as [$dataset]) {
            $names[] = 'IPTC:' . self::IPTC_DATASETS[$dataset];
        }

        return array_values(array_unique($names));
    }

    private static function findIimResource(string $irb): ?string
    {
        $len = strlen($irb);
        $p = 0;
        while ($p + 12 <= $len && substr($irb, $p, 4) === '8BIM') {
            $id = unpack('n', $irb, $p + 4)[1];
            $nameLen = ord($irb[$p + 6]);
            $p += 7 + $nameLen + (($nameLen + 1) % 2);
            if ($p + 4 > $len) {
                return null;
            }
            $size = unpack('N', $irb, $p)[1];
            $p += 4;
            if ($p + $size > $len) {
                return null;
            }
            if ($id === 0x0404) {
                return substr($irb, $p, $size);
            }
            $p += $size + ($size % 2);
        }

        return null;
    }

    // ----------------------------------------------------------------- XMP

    /**
     * A new XMP packet holding only the copyright properties of the given
     * packet (or packets, merged), with the names of those properties for the log, or null when
     * the packet has none (or cannot be read safely).
     *
     * @param int $size exact size of the packet in bytes, reached with
     *     whitespace padding as the XMP specification allows; 0 for no padding.
     *     When the packet does not fit, null is returned.
     * @return array{0: string, 1: string[]}|null
     */
    public static function buildXmp(string|array $packets, int $size = 0): ?array
    {
        try {
            return self::rebuildXmp($packets, $size);
        } catch (\DOMException|\ValueError) {
            // A packet the DOM cannot copy is not kept: its block is removed as before.
            return null;
        }
    }

    private static function rebuildXmp(string|array $packets, int $size): ?array
    {
        $sources = [];
        foreach ((array)$packets as $packet) {
            $source = self::parseXmp($packet);
            if ($source !== null) {
                $sources[] = $source;
            }
        }
        if ($sources === []) {
            return null;
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $meta = $doc->createElementNS('adobe:ns:meta/', 'x:xmpmeta');
        $doc->appendChild($meta);
        $rdf = $doc->createElementNS(self::RDF_NS, 'rdf:RDF');
        $meta->appendChild($rdf);
        $description = $doc->createElementNS(self::RDF_NS, 'rdf:Description');
        $description->setAttributeNS(self::RDF_NS, 'rdf:about', '');
        $rdf->appendChild($description);

        $names = [];
        // Properties of the first packet win when several packets are merged.
        foreach ($sources as $source) {
            foreach ($source->getElementsByTagNameNS(self::RDF_NS, 'Description') as $sourceDescription) {
                /** @var DOMElement $sourceDescription */
                foreach ($sourceDescription->attributes as $attr) {
                    if (self::keeps($attr->namespaceURI, $attr->localName) && !isset($names['XMP:' . self::name($attr)])
                        && self::isText($attr->value)) {
                        self::declare($description, $attr->namespaceURI);
                        $description->setAttributeNS($attr->namespaceURI, self::name($attr), $attr->value);
                        $names['XMP:' . self::name($attr)] = true;
                    }
                }
                foreach ($sourceDescription->childNodes as $child) {
                    if ($child instanceof DOMElement && self::keeps($child->namespaceURI, $child->localName)
                        && !isset($names['XMP:' . self::name($child)])
                        && ($copy = self::copyProperty($child, $doc)) !== null) {
                        self::declare($description, $child->namespaceURI);
                        $description->appendChild($copy);
                        $names['XMP:' . self::name($child)] = true;
                    }
                }
            }
        }
        if ($names === []) {
            return null;
        }

        $head = "<?xpacket begin=\"\xEF\xBB\xBF\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n";
        $tail = "\n<?xpacket end=\"w\"?>";
        $body = $doc->saveXML($meta);
        // Copied elements repeat their namespace declarations: drop the redundant ones.
        $clean = new DOMDocument();
        if (!$clean->loadXML($body, LIBXML_NONET | LIBXML_NSCLEAN) || $clean->documentElement === null) {
            return null;
        }
        $body = $clean->saveXML($clean->documentElement);
        $built = $head . $body . $tail;
        if ($size > 0) {
            $missing = $size - strlen($built);
            if ($missing < 0) {
                return null;
            }
            $padding = '';
            while (strlen($padding) < $missing) {
                $padding .= str_repeat(' ', min(99, $missing - strlen($padding) - 1)) . "\n";
            }
            $built = $head . $body . "\n" . substr($padding, 0, $missing) . substr($tail, 1);
            if (strlen($built) !== $size) {
                return null;
            }
        }

        return [$built, array_keys($names)];
    }

    /**
     * A clean copy of a property element, rebuilt from its text: a simple
     * text value, or a Seq, Bag or Alt list whose items are text (with their
     * language) or, for PLUS structures, plain text fields of the same
     * namespace. Anything else inside (other elements, attributes, comments)
     * is not copied; a property that is not of that shape returns null.
     */
    private static function copyProperty(DOMElement $property, DOMDocument $doc): ?DOMElement
    {
        $copy = $doc->createElementNS($property->namespaceURI, self::name($property));
        $elements = self::childElements($property);
        if ($elements === []) {
            $text = trim($property->textContent);
            if ($text === '' || !self::isText($text)) {
                return null;
            }
            $copy->appendChild($doc->createTextNode($text));

            return $copy;
        }
        $list = $elements[0];
        if (count($elements) !== 1 || $list->namespaceURI !== self::RDF_NS || !in_array($list->localName, ['Seq', 'Bag', 'Alt'], true)) {
            return null;
        }
        $listCopy = $doc->createElementNS(self::RDF_NS, 'rdf:' . $list->localName);
        $size = 0;
        foreach (self::childElements($list) as $item) {
            if ($item->namespaceURI !== self::RDF_NS || $item->localName !== 'li') {
                continue;
            }
            $itemCopy = $doc->createElementNS(self::RDF_NS, 'rdf:li');
            $fields = self::childElements($item);
            if ($fields === []) {
                $text = trim($item->textContent);
                if ($text === '' || !self::isText($text)) {
                    continue;
                }
                $lang = $item->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang');
                if ($lang !== '' && preg_match('/^[A-Za-z0-9-]{1,35}$/', $lang)) {
                    $itemCopy->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:lang', $lang);
                }
                $itemCopy->appendChild($doc->createTextNode($text));
                $size += strlen($text);
            } else {
                // A structure (rdf:parseType="Resource"), as PLUS uses for owners and creators.
                if ($item->getAttributeNS(self::RDF_NS, 'parseType') !== 'Resource') {
                    continue;
                }
                $itemCopy->setAttributeNS(self::RDF_NS, 'rdf:parseType', 'Resource');
                foreach ($fields as $field) {
                    $text = trim($field->textContent);
                    if ($field->namespaceURI !== $property->namespaceURI || self::childElements($field) !== []
                        || $text === '' || !self::isText($text)) {
                        continue;
                    }
                    $fieldCopy = $doc->createElementNS($field->namespaceURI, self::name($field));
                    $fieldCopy->appendChild($doc->createTextNode($text));
                    $itemCopy->appendChild($fieldCopy);
                    $size += strlen($text);
                }
                if (!$itemCopy->hasChildNodes()) {
                    continue;
                }
            }
            $listCopy->appendChild($itemCopy);
        }
        if (!$listCopy->hasChildNodes() || $size > self::MAX_PROPERTY_BYTES) {
            return null;
        }
        $copy->appendChild($listCopy);

        return $copy;
    }

    /**
     * @return DOMElement[]
     */
    private static function childElements(DOMElement $element): array
    {
        $children = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /**
     * Parses an XMP packet, or returns null when it is not well-formed XML
     * or could declare entities.
     */
    private static function parseXmp(string $packet): ?DOMDocument
    {
        if (strlen($packet) > self::MAX_XMP_BYTES) {
            return null;
        }
        $start = strpos($packet, '<');
        if ($start === false) {
            return null;
        }
        $xml = substr($packet, $start);
        $end = strrpos($xml, '>');
        $xml = $end === false ? $xml : substr($xml, 0, $end + 1);
        // A DOCTYPE could declare entities: such packets are never copied.
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }

        $source = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $source->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $ok && $source->doctype === null ? $source : null;
    }

    /**
     * Declares the namespace of a kept property once, on rdf:Description.
     */
    private static function declare(DOMElement $description, string $namespace): void
    {
        $prefix = self::XMP_PREFIXES[$namespace];
        if (!$description->hasAttribute('xmlns:' . $prefix)) {
            $description->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:' . $prefix, $namespace);
        }
    }

    /**
     * Qualified name written for a kept node (its namespace is one of XMP_PREFIXES).
     */
    private static function name(\DOMNode $node): string
    {
        return self::XMP_PREFIXES[$node->namespaceURI] . ':' . $node->localName;
    }

    private static function keeps(?string $namespace, ?string $localName): bool
    {
        if ($namespace === null || !array_key_exists($namespace, self::XMP_PROPERTIES)) {
            return false;
        }
        $names = self::XMP_PROPERTIES[$namespace];

        return $names === null || in_array($localName, $names, true);
    }

    // --------------------------------------------------------------- Audio

    /** ID3v2 text frames kept: artist, album artist, copyright, lyricist (v2.2 names mapped to v2.3/2.4). */
    public const ID3_FRAMES = ['TPE1' => 'TPE1', 'TPE2' => 'TPE2', 'TCOP' => 'TCOP', 'TEXT' => 'TEXT',
        'TP1' => 'TPE1', 'TP2' => 'TPE2', 'TCR' => 'TCOP', 'TXT' => 'TEXT'];

    /** Vorbis comment fields kept (FLAC, Ogg Vorbis, Opus). */
    public const VORBIS_FIELDS = ['ARTIST', 'COPYRIGHT', 'LICENSE'];

    /** Values kept for one ID3 frame or Vorbis field. */
    private const MAX_AUDIO_VALUES = 16;

    /**
     * The kept text frames of an ID3v2 tag, as frame id => values (UTF-8).
     * A tag or frame that uses unsynchronisation, compression or encryption
     * is not read: nothing is kept from it.
     *
     * @return array<string, string[]>
     */
    public static function id3Frames(string $tag): array
    {
        $len = strlen($tag);
        if ($len < 10 || !str_starts_with($tag, 'ID3')) {
            return [];
        }
        $version = ord($tag[3]);
        $flags = ord($tag[5]);
        if ($version < 2 || $version > 4 || ($flags & 0x80) || ($version === 2 && ($flags & 0x40))) {
            return [];
        }
        $end = min($len, 10 + self::syncsafe(substr($tag, 6, 4)));
        $p = 10;
        if ($flags & 0x40) {
            if ($p + 4 > $end) {
                return [];
            }
            $p += $version === 4 ? self::syncsafe(substr($tag, $p, 4)) : 4 + unpack('N', $tag, $p)[1];
        }
        $idLength = $version === 2 ? 3 : 4;
        $headerLength = $version === 2 ? 6 : 10;
        $frames = [];
        while ($p + $headerLength <= $end) {
            $id = substr($tag, $p, $idLength);
            if (!preg_match('/^[A-Z0-9]+$/', $id)) {
                break;
            }
            $size = match ($version) {
                2 => unpack('N', "\x00" . substr($tag, $p + 3, 3))[1],
                3 => unpack('N', $tag, $p + 4)[1],
                default => self::syncsafe(substr($tag, $p + 4, 4)),
            };
            $formatFlags = $version === 2 ? 0 : ord($tag[$p + 9]);
            $body = substr($tag, $p + $headerLength, $size);
            $p += $headerLength + $size;
            if ($p > $end || $size < 1) {
                break;
            }
            $unreadable = $version === 3 ? ($formatFlags & 0xE0) : ($formatFlags & 0x0F);
            if (!isset(self::ID3_FRAMES[$id]) || $unreadable || isset($frames[self::ID3_FRAMES[$id]])) {
                continue;
            }
            $values = self::id3Text($body);
            if ($values !== []) {
                $frames[self::ID3_FRAMES[$id]] = $values;
            }
        }

        return $frames;
    }

    /**
     * A minimal ID3v2.4 tag with the given frames (UTF-8, in a fixed order),
     * or null when there is nothing to keep.
     *
     * @param array<string, string[]> $frames
     */
    public static function buildId3(array $frames): ?string
    {
        $body = '';
        foreach (array_unique(array_values(self::ID3_FRAMES)) as $id) {
            if (!empty($frames[$id])) {
                $data = "\x03" . implode("\x00", $frames[$id]);
                $body .= $id . self::toSyncsafe(strlen($data)) . "\x00\x00" . $data;
            }
        }

        return $body === '' ? null : "ID3\x04\x00\x00" . self::toSyncsafe(strlen($body)) . $body;
    }

    /**
     * @param array<string, string[]> $frames
     * @return string[]
     */
    public static function id3FieldNames(array $frames): array
    {
        return array_map(static fn($id) => 'ID3:' . $id, array_keys(array_filter($frames)));
    }

    /**
     * The kept fields of a Vorbis comment block (vendor string at $at), as
     * a list of [NAME, value], in their order.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function vorbisFields(string $data, int $at): array
    {
        $len = strlen($data);
        if ($at + 8 > $len) {
            return [];
        }
        $p = $at + 4 + unpack('V', $data, $at)[1];
        if ($p + 4 > $len) {
            return [];
        }
        $count = unpack('V', $data, $p)[1];
        $p += 4;
        $kept = [];
        $perField = [];
        for ($i = 0; $i < $count && $p + 4 <= $len; $i++) {
            $size = unpack('V', $data, $p)[1];
            if ($p + 4 + $size > $len) {
                break;
            }
            $entry = substr($data, $p + 4, $size);
            $p += 4 + $size;
            $eq = strpos($entry, '=');
            if ($eq === false) {
                continue;
            }
            $name = strtoupper(substr($entry, 0, $eq));
            $value = substr($entry, $eq + 1);
            if (in_array($name, self::VORBIS_FIELDS, true) && $value !== '' && self::isText($value)
                && ($perField[$name] = ($perField[$name] ?? 0) + 1) <= self::MAX_AUDIO_VALUES) {
                $kept[] = [$name, $value];
            }
        }

        return $kept;
    }

    /**
     * A Vorbis comment block body: vendor string and the given fields.
     *
     * @param list<array{0: string, 1: string}> $fields
     */
    public static function buildVorbis(string $vendor, array $fields): string
    {
        $out = pack('V', strlen($vendor)) . $vendor . pack('V', count($fields));
        foreach ($fields as [$name, $value]) {
            $entry = $name . '=' . $value;
            $out .= pack('V', strlen($entry)) . $entry;
        }

        return $out;
    }

    /**
     * @param list<array{0: string, 1: string}> $fields
     * @return string[]
     */
    public static function vorbisFieldNames(array $fields, string $prefix): array
    {
        return array_values(array_unique(array_map(static fn($field) => $prefix . ':' . $field[0], $fields)));
    }

    /**
     * @return string[] the text values of an ID3 text frame body, in UTF-8
     */
    private static function id3Text(string $body): array
    {
        $encoding = ord($body[0]);
        $text = substr($body, 1);
        $text = match ($encoding) {
            0 => (string)@mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1'),
            1, 2 => strlen($text) % 2 === 0 && $text !== '' ? self::utf16($text, $encoding === 2) : null,
            3 => $text,
            default => null,
        };
        if ($text === null) {
            return [];
        }
        $values = [];
        foreach (explode("\x00", $text) as $value) {
            if ($value === '') {
                continue;
            }
            if (!self::isText($value) || count($values) >= self::MAX_AUDIO_VALUES) {
                return [];
            }
            $values[] = $value;
        }

        return $values;
    }

    /**
     * UTF-16 text (each value may start with a BOM) as UTF-8, or null.
     */
    private static function utf16(string $text, bool $bigEndianOnly): ?string
    {
        $parts = [];
        foreach (str_split($text, 2) as $unit) {
            $parts[] = $unit;
        }
        // Split on 16-bit NUL units, then decode each value with its own BOM.
        $values = [];
        $current = '';
        foreach ($parts as $unit) {
            if ($unit === "\x00\x00") {
                $values[] = $current;
                $current = '';
            } else {
                $current .= $unit;
            }
        }
        $values[] = $current;
        $out = [];
        foreach ($values as $value) {
            if ($value === '') {
                $out[] = '';
                continue;
            }
            $from = 'UTF-16BE';
            if (!$bigEndianOnly && str_starts_with($value, "\xFF\xFE")) {
                $from = 'UTF-16LE';
                $value = substr($value, 2);
            } elseif (!$bigEndianOnly && str_starts_with($value, "\xFE\xFF")) {
                $value = substr($value, 2);
            } elseif (!$bigEndianOnly) {
                return null;
            }
            $utf8 = @mb_convert_encoding($value, 'UTF-8', $from);
            if (!is_string($utf8) || mb_convert_encoding($utf8, $from, 'UTF-8') !== $value) {
                return null;
            }
            $out[] = $utf8;
        }

        return implode("\x00", $out);
    }

    private static function syncsafe(string $bytes): int
    {
        $b = array_values(unpack('C4', $bytes));

        return ($b[0] & 0x7F) << 21 | ($b[1] & 0x7F) << 14 | ($b[2] & 0x7F) << 7 | ($b[3] & 0x7F);
    }

    private static function toSyncsafe(int $value): string
    {
        return chr(($value >> 21) & 0x7F) . chr(($value >> 14) & 0x7F) . chr(($value >> 7) & 0x7F) . chr($value & 0x7F);
    }
}
