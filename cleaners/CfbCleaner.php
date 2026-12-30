<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

/**
 * Removes the document properties from legacy Microsoft Office files
 * (Word .doc/.dot, Excel .xls/.xlt, PowerPoint .ppt/.pps/.pot), which are
 * Compound File Binary (OLE2) containers.
 *
 * Removed:
 * - the "\005SummaryInformation" stream (title, subject, author, keywords,
 *   comments, template, last saved by, revision number, editing time,
 *   print, creation and save dates, application, thumbnail) and the
 *   "\005DocumentSummaryInformation" stream (category, manager, company,
 *   titles of the parts, custom properties), in the document and in the
 *   objects embedded in it. Each one is rewritten in place as an empty
 *   property set (only the code page is kept, which every property set
 *   must have), followed by zeros up to the old length;
 * - Word 97 and later: the dates and editing time of the document
 *   properties (DOP), the save date of the FIB, and the characters of the
 *   template path, title, subject, keywords, author and last author
 *   (SttbfAssoc) and of the list of the last saves with their authors and
 *   file paths (SttbSavedBy), which become spaces;
 * - Excel 97 and later: the user name of the WRITEACCESS record;
 * - PowerPoint 97 and later: the user name of the "Current User" stream,
 *   which becomes spaces;
 * - the creation and modification times of the directory entries.
 * Nothing moves and nothing changes size: the text, sheets, slides,
 * pictures and macros stay byte for byte as they were. A part whose
 * structure is not the expected one is left as it is.
 *
 * Other compound files (Outlook messages, installers, Visio drawings...),
 * encrypted Office 2007+ packages, signed documents and documents with
 * signed macros are not changed: Excel and PowerPoint keep the signature
 * of the macros (VBA project) in the DocumentSummaryInformation stream,
 * and emptying it would leave the macros unsigned.
 * In encrypted Word and Excel files only the property streams, which are
 * not encrypted, are cleaned. Comments and their authors and tracked
 * changes are content of the document and are not changed.
 */
final class CfbCleaner implements CleanerInterface
{
    private const SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    private const FREE = 0xFFFFFFFF;
    private const END_OF_CHAIN = 0xFFFFFFFE;
    private const MAX_REGULAR = 0xFFFFFFFA;
    private const NO_STREAM = 0xFFFFFFFF;

    private const TYPE_STORAGE = 1;
    private const TYPE_STREAM = 2;
    private const TYPE_ROOT = 5;

    private const SUMMARY = "\x05SummaryInformation";
    private const DOC_SUMMARY = "\x05DocumentSummaryInformation";

    /** Streams that tell a Word, Excel or PowerPoint document. */
    private const DOCUMENT_STREAMS = ['WordDocument', 'Workbook', 'Book', 'PowerPoint Document'];

    /** Root entries of a digital signature (Office XP and later). */
    private const SIGNATURE_ENTRIES = ['_signatures', '_xmlsignatures'];

    /**
     * Names of the streams of a VBA project signature (MS-OVBA): the
     * legacy, agile and V3 signatures, looked for in every storage.
     */
    private const VBA_SIGNATURE_STREAMS = ["\x05DigitalSignature", "\x05DigitalSignatureEx", "\x05DigitalSignatureExt"];

    /**
     * Id of the VBA project signature in the DocumentSummaryInformation
     * property set (GKPIDDSI_DIGSIG, MS-OSHARED 2.3.3.2.2.1): where Excel
     * and PowerPoint 2000 and later keep the signature of their macros.
     */
    private const PID_VBA_SIGNATURE = 0x18;

    /** Entries of an encrypted Office 2007+ package: not a legacy document. */
    private const ENCRYPTED_ENTRIES = ['EncryptedPackage', 'EncryptionInfo'];

    private const MAX_FILE_BYTES = 2147483648;
    private const MAX_SECTORS = 4194304;
    private const MAX_DIRECTORY_ENTRIES = 65536;
    private const MAX_PROPERTY_STREAM_BYTES = 16777216;
    private const MAX_MINI_STREAM_BYTES = 67108864;

    /**
     * Most separate pieces a stream may be read in. The pieces of a stream
     * are kept in memory; real files store their streams in few pieces.
     */
    private const MAX_RANGES = 131072;

    /** Bytes of the WordDocument stream read: the FIB up to its FibRgFcLcb97 pairs. */
    private const WORD_FIB_BYTES = 1024;

    /** Names of the properties of SummaryInformation, by id. */
    private const SUMMARY_NAMES = [
        2 => 'Title', 3 => 'Subject', 4 => 'Author', 5 => 'Keywords', 6 => 'Comments', 7 => 'Template',
        8 => 'LastSavedBy', 9 => 'RevisionNumber', 10 => 'TotalEditTime', 11 => 'LastPrinted',
        12 => 'CreateDate', 13 => 'ModifyDate', 14 => 'Pages', 15 => 'Words', 16 => 'Characters',
        17 => 'Thumbnail', 18 => 'Software', 19 => 'Security',
    ];

    /** Names of the properties of DocumentSummaryInformation, by id. */
    private const DOC_SUMMARY_NAMES = [
        2 => 'Category', 3 => 'PresentationTarget', 4 => 'Bytes', 5 => 'Lines', 6 => 'Paragraphs',
        7 => 'Slides', 8 => 'Notes', 9 => 'HiddenSlides', 10 => 'MMClips', 11 => 'ScaleCrop',
        12 => 'HeadingPairs', 13 => 'TitlesOfParts', 14 => 'Manager', 15 => 'Company',
        16 => 'LinksUpToDate', 17 => 'CharactersWithSpaces', 19 => 'SharedDoc', 22 => 'HyperlinksChanged',
        23 => 'AppVersion', 26 => 'ContentType', 27 => 'ContentStatus', 28 => 'Language', 29 => 'DocVersion',
    ];

    /** @var resource */
    private $fh;
    private int $fileSize = 0;
    private int $sectorSize = 512;
    /** The FAT, as packed 32-bit entries: memory stays a fraction of the file size. */
    private string $fat = '';
    /** The mini FAT, as packed 32-bit entries. */
    private string $miniFat = '';
    /** @var list<array{0: int, 1: int}> file ranges of the mini stream */
    private array $miniStream = [];
    /** Whether the walk of the directory found a VBA signature stream. */
    private bool $vbaSignatureStream = false;
    /** @var list<int> start of each range of the mini stream, see starts() */
    private array $miniStarts = [];

    public function clean(string $path, CleanOptions $options): CleanResult
    {
        if ((int)@filesize($path) > self::MAX_FILE_BYTES) {
            throw new CleanerException('Office file too large.');
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new InternalErrorException('Cannot read file.');
        }
        $this->fh = $fh;
        try {
            $this->fileSize = (int)fstat($fh)['size'];
            try {
                [$entries, $directoryRanges] = $this->readStructure();
            } catch (CleanerException $e) {
                // A damaged compound file is a damaged Office document only
                // when it names a Word, Excel or PowerPoint stream; other
                // compound files (installers, Outlook messages...) are
                // stored as they are, as before this cleaner existed.
                if (!$this->namesDocumentStream()) {
                    return CleanResult::notHandled();
                }
                throw $e;
            }
            $root = $this->rootChildren($entries);
            if (array_intersect(self::ENCRYPTED_ENTRIES, array_keys($root)) !== []
                || array_intersect(self::DOCUMENT_STREAMS, array_keys($root)) === []) {
                return CleanResult::notHandled();
            }

            $patches = [];
            $removed = [];
            // Signed macros: their signature is a property of the document
            // summary (Excel, PowerPoint) or a stream (Word). The file is
            // stored unchanged, like a signed document.
            $vbaSigned = false;
            // The property streams of the document, and those of the objects
            // embedded in it (ObjectPool, MBD... storages).
            foreach ($this->propertyStreams($entries) as [$id, $streamPath]) {
                $entry = $entries[$id];
                $names = $entry['name'] === self::SUMMARY ? self::SUMMARY_NAMES : self::DOC_SUMMARY_NAMES;
                if ($entry['size'] > self::MAX_PROPERTY_STREAM_BYTES) {
                    throw new CleanerException('Property stream too large.');
                }
                $ranges = $this->streamRanges($entry);
                $old = $this->readRanges($ranges);
                if ($entry['name'] === self::DOC_SUMMARY && self::hasVbaSignature($old)) {
                    $vbaSigned = true;
                }
                $new = self::emptyPropertySet($old);
                if ($new === $old) {
                    continue;
                }
                foreach (self::spread($new, $ranges) as $offset => $bytes) {
                    $patches[$offset] = $bytes;
                }
                $removed[] = new MetadataBlock(
                    MetadataBlock::TYPE_OTHER,
                    'Office:' . $streamPath,
                    strlen($old),
                    null,
                    $options->collectPayloads ? self::fields($old, $names) : [],
                );
            }

            // User names and dates kept in the document streams themselves.
            foreach ([
                'WordDocument' => fn (array $e) => $this->wordPatches($e, $entries, $root),
                'Workbook' => fn (array $e) => $this->excelPatches($e),
                'Current User' => fn (array $e) => $this->powerPointPatches($e),
            ] as $name => $handler) {
                if (!isset($root[$name]) || $entries[$root[$name]]['type'] !== self::TYPE_STREAM) {
                    continue;
                }
                try {
                    [$streamPatches, $block] = $handler($entries[$root[$name]]);
                } catch (CleanerException) {
                    // A structure this cleaner does not know is left as it is;
                    // the property streams are still cleaned.
                    continue;
                }
                if ($streamPatches !== []) {
                    $patches += $streamPatches;
                    $removed[] = $options->collectPayloads ? $block : new MetadataBlock($block->type, $block->location, $block->size);
                }
            }

            // Creation and modification times of the storages.
            $times = 0;
            $directoryStarts = self::starts($directoryRanges);
            foreach ($entries as $i => $entry) {
                if ($entry['type'] === 0 || $entry['times'] === str_repeat("\x00", 16)) {
                    continue;
                }
                $offset = self::locate($directoryRanges, $directoryStarts, $i * 128 + 100);
                if ($offset !== null) {
                    $patches[$offset] = 16;
                    $times++;
                }
            }
            if ($times > 0) {
                $removed[] = new MetadataBlock(MetadataBlock::TYPE_OTHER, 'Office:DirectoryTimes', $times * 16, null, $options->collectPayloads ? ['Office:DirectoryTimes' => ''] : []);
            }

            if ($patches === []) {
                return new CleanResult(FormatDetector::FORMAT_OFFICE, false);
            }
            if ($vbaSigned || $this->vbaSignatureStream || array_intersect(self::SIGNATURE_ENTRIES, array_keys($root)) !== []) {
                throw new SignedDocumentException();
            }
        } finally {
            fclose($fh);
        }
        FilePatcher::apply($path, $patches);

        return new CleanResult(FormatDetector::FORMAT_OFFICE, true, $removed);
    }

    /**
     * Word 97 and later: the creation, save and print dates and the editing
     * time kept in the document properties (DOP) of the table stream.
     *
     * @return array{0: array<int, string|int>, 1: MetadataBlock|null}
     */
    private function wordPatches(array $entry, array $entries, array $root): array
    {
        $ranges = $this->streamRanges($entry, self::WORD_FIB_BYTES);
        $fib = $this->readStreamAt($ranges, 0, 410);
        $base = unpack('vident/vnFib', $fib);
        $flags = unpack('v', $fib, 10)[1];
        if ($base['ident'] !== 0xA5EC || $base['nFib'] < 0x00C1 || ($flags & 0x0100)
            || unpack('v', $fib, 32)[1] !== 14 || unpack('v', $fib, 62)[1] !== 22 || unpack('v', $fib, 152)[1] < 32) {
            // Word 95 and older, or an encrypted document.
            return [[], null];
        }
        $table = ($flags & 0x0200) ? '1Table' : '0Table';
        if (!isset($root[$table]) || $entries[$root[$table]]['type'] !== self::TYPE_STREAM) {
            return [[], null];
        }
        [, $fcDop, $lcbDop] = unpack('V2', $fib, 402);
        $cbRgFcLcb = unpack('v', $fib, 152)[1];
        // Only the part of the table stream that holds the DOP and the
        // string tables is walked.
        $needed = $fcDop + 0x26;
        foreach ([32, 71] as $pair) {
            if ($pair < $cbRgFcLcb && 154 + $pair * 8 + 8 <= self::WORD_FIB_BYTES) {
                [, $fc, $lcb] = unpack('V2', $this->readStreamAt($ranges, 154 + $pair * 8, 8));
                if ($lcb <= self::MAX_PROPERTY_STREAM_BYTES) {
                    $needed = max($needed, $fc + $lcb);
                }
            }
        }
        $tableRanges = $this->streamRanges($entries[$root[$table]], $needed);
        $tableStarts = self::starts($tableRanges);
        $fibStarts = self::starts($ranges);
        // dttmCreated, dttmRevised, dttmLastPrint (0x14-0x1F), tmEdited (0x22-0x25).
        $patches = [];
        $fields = [];
        $dates = $lcbDop >= 0x26 ? ['CreateDate' => [0x14, 4], 'ModifyDate' => [0x18, 4], 'LastPrinted' => [0x1C, 4], 'TotalEditTime' => [0x22, 4]] : [];
        foreach ($dates as $name => [$offset, $length]) {
            $bytes = $this->readStreamAt($tableRanges, $fcDop + $offset, $length);
            if ($bytes === str_repeat("\x00", $length)) {
                continue;
            }
            $start = self::locate($tableRanges, $tableStarts, $fcDop + $offset);
            if ($start === null || self::locate($tableRanges, $tableStarts, $fcDop + $offset + $length - 1) !== $start + $length - 1) {
                throw new CleanerException('Word document properties across sectors.');
            }
            $patches[$start] = $length;
            $fields['Office:Word' . $name] = $name === 'TotalEditTime' ? unpack('V', $bytes)[1] . ' min' : self::dttm(unpack('V', $bytes)[1]);
        }

        // dwLowDateTime/dwHighDateTime of the FIB (FibRgFcLcb97 pair 87):
        // when the document was last saved.
        if ($cbRgFcLcb > 87) {
            $savedAt = $this->readStreamAt($ranges, 154 + 87 * 8, 8);
            if ($savedAt !== str_repeat("\x00", 8)) {
                $start = self::locate($ranges, $fibStarts, 154 + 87 * 8);
                if ($start === null || self::locate($ranges, $fibStarts, 154 + 87 * 8 + 7) !== $start + 7) {
                    throw new CleanerException('Word FIB across sectors.');
                }
                $patches[$start] = 8;
                $fields['Office:WordSaveDate'] = self::fileTime($savedAt);
            }
        }

        // SttbfAssoc (FibRgFcLcb97 pair 32): template path, title, subject,
        // keywords, author, last saved by. SttbSavedBy (pair 71): the
        // authors and file paths of the last saves.
        $sttbs = ['WordAssociatedStrings' => [32, [1, 2, 3, 4, 6, 7]], 'WordSavedBy' => [71, null]];
        foreach ($sttbs as $name => [$pair, $indexes]) {
            if ($pair >= $cbRgFcLcb) {
                continue;
            }
            [, $fc, $lcb] = unpack('V2', $this->readStreamAt($ranges, 154 + $pair * 8, 8));
            if ($lcb < 6 || $lcb > self::MAX_PROPERTY_STREAM_BYTES || $fc + $lcb > $entries[$root[$table]]['size']) {
                continue;
            }
            $sttbRanges = self::subRanges($tableRanges, $fc, $lcb);
            $old = $this->readRanges($sttbRanges);
            [$new, $strings] = self::blankSttb($old, $indexes);
            if ($new === $old) {
                continue;
            }
            foreach (self::spread($new, $sttbRanges) as $offset => $bytes) {
                $patches[$offset] = $bytes;
            }
            foreach ($strings as $i => $text) {
                $fields['Office:' . $name . ($indexes === null ? '' : ':' . $i)] = isset($fields['Office:' . $name]) && $indexes === null
                    ? $fields['Office:' . $name] . '; ' . $text
                    : $text;
            }
        }

        return [$patches, new MetadataBlock(MetadataBlock::TYPE_OTHER, 'Office:WordDocumentProperties', 16, null, $fields)];
    }

    /**
     * An extended string table (STTB) of Word with the characters of the
     * given strings (all when null) replaced by spaces: same length, same
     * structure.
     *
     * @param int[]|null $indexes
     * @return array{0: string, 1: array<int, string>} new table, and the replaced non-blank strings
     */
    private static function blankSttb(string $data, ?array $indexes): array
    {
        if (strlen($data) < 6 || unpack('v', $data)[1] !== 0xFFFF) {
            return [$data, []];
        }
        [, $count, $extra] = unpack('v2', $data, 2);
        $p = 6;
        $new = $data;
        $strings = [];
        for ($i = 0; $i < $count; $i++) {
            if ($p + 2 > strlen($data)) {
                throw new CleanerException('Truncated Word string table.');
            }
            $cch = unpack('v', $data, $p)[1];
            $p += 2;
            if ($p + $cch * 2 + $extra > strlen($data)) {
                throw new CleanerException('Truncated Word string table.');
            }
            if ($indexes === null || in_array($i, $indexes, true)) {
                $text = self::text(substr($data, $p, $cch * 2), 1200);
                if ($text !== '') {
                    $strings[$i] = $text;
                }
                $new = substr_replace($new, str_repeat(" \x00", $cch), $p, $cch * 2);
            }
            $p += $cch * 2 + $extra;
        }

        return [$new, $strings];
    }

    /**
     * Excel 97 and later: the user name of the WRITEACCESS record, at the
     * start of the workbook globals. Excel pads it with spaces; it becomes a
     * single space.
     *
     * @return array{0: array<int, string|int>, 1: MetadataBlock|null}
     */
    private function excelPatches(array $entry): array
    {
        $ranges = $this->streamRanges($entry, 65536);
        $head = $this->readStreamAt($ranges, 0, (int)min($entry['size'], 65536));
        $p = 0;
        $first = true;
        while ($p + 4 <= strlen($head)) {
            [, $type, $length] = unpack('v2', $head, $p);
            if ($first && ($type !== 0x0809 || $length < 2 || strlen($head) < 6 || unpack('v', $head, 4)[1] !== 0x0600)) {
                // Not BIFF8.
                return [[], null];
            }
            $first = false;
            if ($type === 0x002F || $type === 0x000A) {
                // FILEPASS (the rest is encrypted) or the end of the globals.
                break;
            }
            if ($type === 0x005C && $length === 112) {
                $body = substr($head, $p + 4, 112);
                $neutral = "\x01\x00\x00" . str_repeat(' ', 109);
                if (strlen($body) !== 112 || $body === $neutral) {
                    return [[], null];
                }
                $patches = [];
                foreach (self::spread($neutral, self::subRanges($ranges, $p + 4, 112)) as $offset => $bytes) {
                    $patches[$offset] = $bytes;
                }
                $cch = unpack('v', $body)[1];
                $name = ord($body[2]) & 0x01
                    ? self::text(substr($body, 3, min(108, $cch * 2)), 1200)
                    : self::text(substr($body, 3, min(109, $cch)), 1252);

                return [$patches, new MetadataBlock(MetadataBlock::TYPE_OTHER, 'Office:ExcelWriteAccess', 112, null, ['Office:ExcelWriteAccess' => $name])];
            }
            $p += 4 + $length;
        }

        return [[], null];
    }

    /**
     * PowerPoint 97 and later: the user name of the "Current User" stream,
     * in ANSI and Unicode. It becomes spaces of the same length.
     *
     * @return array{0: array<int, string|int>, 1: MetadataBlock|null}
     */
    private function powerPointPatches(array $entry): array
    {
        $ranges = $this->streamRanges($entry, 4096);
        $data = $this->readStreamAt($ranges, 0, (int)min($entry['size'], 4096));
        if (strlen($data) < 28 || unpack('v', $data, 2)[1] !== 0x0FF6 || unpack('V', $data, 8)[1] !== 0x14) {
            return [[], null];
        }
        $recordEnd = 8 + unpack('V', $data, 4)[1];
        $length = unpack('v', $data, 20)[1];
        if ($length > 255 || 28 + $length > min($recordEnd, strlen($data))) {
            return [[], null];
        }
        $ansi = substr($data, 28, $length);
        $name = self::text($ansi, 1252);
        $new = substr($data, 0, 28) . str_repeat(' ', $length);
        $unicodeAt = 28 + $length + 4;
        $hasUnicode = $unicodeAt + $length * 2 <= min($recordEnd, strlen($data));
        if ($hasUnicode) {
            $new .= substr($data, 28 + $length, 4) . str_repeat(" \x00", $length);
        }
        $old = substr($data, 0, strlen($new));
        if ($old === $new || $length === 0) {
            return [[], null];
        }
        $patches = [];
        foreach (self::spread($new, self::subRanges($ranges, 0, strlen($new))) as $offset => $bytes) {
            $patches[$offset] = $bytes;
        }

        return [$patches, new MetadataBlock(MetadataBlock::TYPE_OTHER, 'Office:PowerPointCurrentUser', $length * ($hasUnicode ? 3 : 1), null, ['Office:PowerPointCurrentUser' => $name])];
    }

    /**
     * Word date and time (DTTM).
     */
    private static function dttm(int $value): string
    {
        return sprintf(
            '%04d-%02d-%02d %02d:%02d',
            1900 + (($value >> 20) & 0x1FF),
            ($value >> 16) & 0x0F,
            ($value >> 11) & 0x1F,
            ($value >> 6) & 0x1F,
            $value & 0x3F,
        );
    }

    /**
     * Bytes $position to $position + $length of the data made of $ranges.
     *
     * @param list<array{0: int, 1: int}> $ranges
     */
    private function readStreamAt(array $ranges, int $position, int $length): string
    {
        return $this->readRanges(self::subRanges($ranges, $position, $length));
    }

    /**
     * File ranges of bytes $position to $position + $length of the data made of $ranges.
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @return list<array{0: int, 1: int}>
     */
    private static function subRanges(array $ranges, int $position, int $length): array
    {
        $result = [];
        foreach ($ranges as [$offset, $size]) {
            if ($length <= 0) {
                break;
            }
            if ($position >= $size) {
                $position -= $size;
                continue;
            }
            $take = min($size - $position, $length);
            $result[] = [$offset + $position, $take];
            $length -= $take;
            $position = 0;
        }
        if ($length > 0) {
            throw new CleanerException('Read beyond the end of a compound file stream.');
        }

        return $result;
    }

    /**
     * Reads the header, the FAT, the mini FAT and the directory.
     *
     * @return array{0: list<array>, 1: list<array{0: int, 1: int}>} directory entries and the file ranges of the directory
     */
    private function readStructure(): array
    {
        if ($this->fileSize < 512) {
            throw new CleanerException('Compound file too short.');
        }
        $header = FileIo::readAt($this->fh, 0, 512);
        if (!str_starts_with($header, self::SIGNATURE)) {
            throw new CleanerException('Not a compound file.');
        }
        $h = unpack('vminor/vmajor/vbyteOrder/vsectorShift/vminiShift', $header, 24);
        if ($h['byteOrder'] !== 0xFFFE) {
            throw new CleanerException('Invalid compound file byte order.');
        }
        if (!(($h['major'] === 3 && $h['sectorShift'] === 9) || ($h['major'] === 4 && $h['sectorShift'] === 12)) || $h['miniShift'] !== 6) {
            throw new CleanerException('Unsupported compound file version.');
        }
        $this->sectorSize = 1 << $h['sectorShift'];
        $f = unpack('VdirSectors/VfatSectors/VfirstDir/Vtransaction/Vcutoff/VfirstMiniFat/VminiFatSectors/VfirstDifat/VdifatSectors', $header, 40);
        if ($f['cutoff'] !== 4096) {
            throw new CleanerException('Unsupported compound file mini stream cutoff.');
        }
        $sectors = intdiv(max(0, $this->fileSize - $this->sectorSize) + $this->sectorSize - 1, $this->sectorSize);
        if ($f['fatSectors'] > self::MAX_SECTORS || $f['fatSectors'] > $sectors) {
            throw new CleanerException('Invalid compound file FAT size.');
        }

        // The FAT sectors: 109 in the header, the rest in the DIFAT chain.
        // FAT entries past the sectors of the file can never be used: only
        // the FAT sectors that describe the file are read.
        $needed = min($f['fatSectors'], intdiv($sectors * 4 + $this->sectorSize - 1, $this->sectorSize));
        $fatSectors = [];
        foreach (array_values(unpack('V109', $header, 76)) as $sector) {
            if ($sector <= self::MAX_REGULAR) {
                $fatSectors[] = $sector;
            }
        }
        $difat = $f['firstDifat'];
        $seen = [];
        while ($difat <= self::MAX_REGULAR && count($fatSectors) < $needed) {
            if (isset($seen[$difat]) || count($seen) > $f['difatSectors']) {
                throw new CleanerException('Loop in the compound file DIFAT.');
            }
            $seen[$difat] = true;
            $data = $this->readSector($difat);
            $values = array_values(unpack('V' . ($this->sectorSize / 4), $data));
            $next = array_pop($values);
            foreach ($values as $sector) {
                if ($sector <= self::MAX_REGULAR) {
                    $fatSectors[] = $sector;
                }
            }
            $difat = $next;
        }
        $fatSectors = array_slice($fatSectors, 0, $needed);
        if (count($fatSectors) !== $needed) {
            throw new CleanerException('Incomplete compound file FAT.');
        }
        $this->fat = '';
        foreach ($fatSectors as $sector) {
            $this->fat .= $this->readSector($sector);
        }

        $directoryRanges = $this->chainRanges($f['firstDir'], null, self::MAX_DIRECTORY_ENTRIES * 128);
        $directory = $this->readRanges($directoryRanges);
        $count = intdiv(strlen($directory), 128);
        if ($count === 0 || $count > self::MAX_DIRECTORY_ENTRIES) {
            throw new CleanerException('Invalid compound file directory.');
        }
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = substr($directory, $i * 128, 128);
            $e = unpack('vnameLength/Ctype/Ccolor/Vleft/Vright/Vchild', $raw, 64);
            $nameLength = min(64, $e['nameLength']);
            $name = $nameLength >= 2 ? (string)@mb_convert_encoding(substr($raw, 0, $nameLength - 2), 'UTF-8', 'UTF-16LE') : '';
            $start = unpack('V', $raw, 116)[1];
            $size = unpack('P', $raw, 120)[1];
            if ($h['major'] === 3) {
                $size &= 0xFFFFFFFF;
            }
            $entries[] = [
                'name' => $name,
                'type' => $e['type'],
                'left' => $e['left'],
                'right' => $e['right'],
                'child' => $e['child'],
                'start' => $start,
                'size' => $size,
                'times' => substr($raw, 100, 16),
            ];
        }
        if ($entries[0]['type'] !== self::TYPE_ROOT) {
            throw new CleanerException('Compound file without root entry.');
        }

        if ($entries[0]['size'] > self::MAX_MINI_STREAM_BYTES) {
            throw new CleanerException('Compound file mini stream too large.');
        }
        $this->miniFat = '';
        if ($f['miniFatSectors'] > 0 && $f['firstMiniFat'] <= self::MAX_REGULAR) {
            $this->miniFat = $this->readRanges($this->chainRanges($f['firstMiniFat'], null, intdiv(self::MAX_MINI_STREAM_BYTES, 64) * 4));
        }
        $this->miniStream = $entries[0]['size'] > 0
            ? $this->chainRanges($entries[0]['start'], $entries[0]['size'])
            : [];
        $this->miniStarts = self::starts($this->miniStream);

        return [$entries, $directoryRanges];
    }

    /**
     * The SummaryInformation and DocumentSummaryInformation streams of the
     * whole tree, with their paths ("SummaryInformation",
     * "ObjectPool/_1079691976/SummaryInformation").
     *
     * @return list<array{0: int, 1: string}>
     */
    private function propertyStreams(array $entries): array
    {
        $found = [];
        $this->vbaSignatureStream = false;
        $storages = [[0, '']];
        $visited = [];
        while ($storages !== []) {
            [$storage, $prefix] = array_pop($storages);
            if (isset($visited[$storage])) {
                throw new CleanerException('Loop in the compound file directory tree.');
            }
            $visited[$storage] = true;
            foreach ($this->children($entries, $storage) as $name => $id) {
                $type = $entries[$id]['type'];
                if ($type === self::TYPE_STORAGE && strlen($prefix) < 1024) {
                    $storages[] = [$id, $prefix . $name . '/'];
                } elseif ($type === self::TYPE_STREAM && ($name === self::SUMMARY || $name === self::DOC_SUMMARY)) {
                    $found[] = [$id, $prefix . ltrim($name, "\x05")];
                } elseif ($type === self::TYPE_STREAM && in_array($name, self::VBA_SIGNATURE_STREAMS, true)) {
                    $this->vbaSignatureStream = true;
                }
            }
        }
        usort($found, static fn ($a, $b) => $a[0] <=> $b[0]);

        return $found;
    }

    /**
     * Entries directly under the root storage, by name.
     *
     * @return array<string, int>
     */
    private function rootChildren(array $entries): array
    {
        return $this->children($entries, 0);
    }

    /**
     * Entries directly under a storage, by name.
     *
     * @return array<string, int>
     */
    private function children(array $entries, int $storage): array
    {
        $children = [];
        $stack = [$entries[$storage]['child']];
        $seen = [];
        while ($stack !== []) {
            $id = array_pop($stack);
            if ($id === self::NO_STREAM) {
                continue;
            }
            if (!isset($entries[$id]) || isset($seen[$id])) {
                throw new CleanerException('Invalid compound file directory tree.');
            }
            $seen[$id] = true;
            $children[$entries[$id]['name']] ??= $id;
            $stack[] = $entries[$id]['left'];
            $stack[] = $entries[$id]['right'];
        }

        return $children;
    }

    /**
     * File ranges of a stream, in order.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function streamRanges(array $entry, ?int $limit = null): array
    {
        if ($entry['size'] === 0) {
            return [];
        }
        if ($entry['size'] >= 4096) {
            $size = $limit === null ? $entry['size'] : min($entry['size'], max(0, $limit));
            return $size === 0 ? [] : $this->chainRanges($entry['start'], $size);
        }
        // Small streams live in 64-byte sectors of the mini stream.
        $ranges = [];
        $sector = $entry['start'];
        $left = $entry['size'];
        $seen = [];
        while ($left > 0) {
            $next = self::entryAt($this->miniFat, $sector);
            if ($next === null || isset($seen[$sector])) {
                throw new CleanerException('Invalid compound file mini stream chain.');
            }
            $seen[$sector] = true;
            $length = min(64, $left);
            $offset = self::locate($this->miniStream, $this->miniStarts, $sector * 64);
            $end = self::locate($this->miniStream, $this->miniStarts, $sector * 64 + $length - 1);
            if ($offset === null || $end !== $offset + $length - 1) {
                throw new CleanerException('Mini stream sector outside of the mini stream.');
            }
            $ranges[] = [$offset, $length];
            $left -= $length;
            $sector = $next;
        }

        return $ranges;
    }

    /**
     * File ranges of a FAT chain, cut to $size bytes when given. Adjacent
     * sectors make one range. A chain of unknown size longer than $max
     * bytes is refused.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function chainRanges(int $sector, ?int $size, int $max = PHP_INT_MAX): array
    {
        $ranges = [];
        $seen = [];
        $total = 0;
        $last = -1;
        while ($sector !== self::END_OF_CHAIN && ($size === null || $total < $size)) {
            $next = self::entryAt($this->fat, $sector);
            if ($next === null || isset($seen[$sector])) {
                throw new CleanerException('Invalid compound file sector chain.');
            }
            $seen[$sector] = true;
            $offset = ($sector + 1) * $this->sectorSize;
            $length = $size === null ? $this->sectorSize : min($this->sectorSize, $size - $total);
            if ($offset + $length > $this->fileSize) {
                throw new CleanerException('Compound file sector outside of the file.');
            }
            if ($last >= 0 && $ranges[$last][0] + $ranges[$last][1] === $offset) {
                $ranges[$last][1] += $length;
            } else {
                if ($last + 1 >= self::MAX_RANGES) {
                    throw new CleanerException('Compound file stream too fragmented.');
                }
                $ranges[] = [$offset, $length];
                $last++;
            }
            $total += $length;
            if ($size === null && $total > $max) {
                throw new CleanerException('Compound file structure too large.');
            }
            $sector = $next;
        }
        if ($size !== null && $total < $size) {
            throw new CleanerException('Compound file stream shorter than its size.');
        }

        return $ranges;
    }

    /**
     * Entry $index of a packed table of 32-bit values (FAT, mini FAT), or
     * null when the index is not a regular sector or is past the table.
     */
    private static function entryAt(string $table, int $index): ?int
    {
        if ($index < 0 || $index > self::MAX_REGULAR || ($index + 1) * 4 > strlen($table)) {
            return null;
        }

        return unpack('V', $table, $index * 4)[1];
    }

    /**
     * Whether the file holds the UTF-16 name of a Word, Excel or PowerPoint
     * stream, read in chunks. Used to tell a damaged Office document from
     * another compound file.
     */
    private function namesDocumentStream(): bool
    {
        $needles = [];
        foreach (['WordDocument', 'Workbook', 'PowerPoint Document'] as $name) {
            $needles[] = (string)mb_convert_encoding($name, 'UTF-16LE', 'UTF-8');
        }
        $overlap = 64;
        $carry = '';
        if (fseek($this->fh, 0) !== 0) {
            return true;
        }
        while (!feof($this->fh)) {
            $chunk = fread($this->fh, 1048576);
            if ($chunk === false) {
                return true;
            }
            $data = $carry . $chunk;
            foreach ($needles as $needle) {
                if (str_contains($data, $needle)) {
                    return true;
                }
            }
            $carry = substr($data, -$overlap);
            if ($chunk === '') {
                break;
            }
        }

        return false;
    }

    private function readSector(int $sector): string
    {
        $offset = ($sector + 1) * $this->sectorSize;
        if ($sector > self::MAX_REGULAR || $offset + $this->sectorSize > $this->fileSize) {
            throw new CleanerException('Compound file sector outside of the file.');
        }

        return FileIo::readAt($this->fh, $offset, $this->sectorSize);
    }

    /**
     * @param list<array{0: int, 1: int}> $ranges
     */
    private function readRanges(array $ranges): string
    {
        $data = '';
        foreach ($ranges as [$offset, $length]) {
            $data .= FileIo::readAt($this->fh, $offset, $length);
        }

        return $data;
    }

    /**
     * Start of each range in the data made of $ranges, for locate().
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @return list<int>
     */
    private static function starts(array $ranges): array
    {
        $starts = [];
        $position = 0;
        foreach ($ranges as [, $length]) {
            $starts[] = $position;
            $position += $length;
        }

        return $starts;
    }

    /**
     * File offset of byte $position of the data made of $ranges, or null
     * when the data is shorter. A binary search over the starts of the
     * ranges (see starts()): the directory and the mini stream can have
     * tens of thousands of ranges, and are searched once for each entry.
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @param list<int> $starts
     */
    private static function locate(array $ranges, array $starts, int $position): ?int
    {
        $low = 0;
        $high = count($ranges) - 1;
        if ($position < 0 || $high < 0) {
            return null;
        }
        while ($low < $high) {
            $middle = ($low + $high + 1) >> 1;
            if ($starts[$middle] <= $position) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        $inside = $position - $starts[$low];

        return $inside < $ranges[$low][1] ? $ranges[$low][0] + $inside : null;
    }

    /**
     * Splits $data over the file ranges of a stream, as FilePatcher patches.
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @return array<int, string>
     */
    private static function spread(string $data, array $ranges): array
    {
        $patches = [];
        $p = 0;
        foreach ($ranges as [$offset, $length]) {
            $patches[$offset] = substr($data, $p, $length);
            $p += $length;
        }

        return $patches;
    }

    /**
     * The same property set with no property but the code page, padded with
     * zeros to the length of the old stream.
     */
    public static function emptyPropertySet(string $old): string
    {
        if (strlen($old) < 48 || unpack('v', $old)[1] !== 0xFFFE) {
            throw new CleanerException('Invalid property set stream.');
        }
        $sets = unpack('V', $old, 24)[1];
        if ($sets < 1 || $sets > 2) {
            throw new CleanerException('Invalid property set stream.');
        }
        $sectionOffset = unpack('V', $old, 44)[1];
        $codePage = self::codePage($old, $sectionOffset);

        $new = substr($old, 0, 24) . pack('V', 1) . substr($old, 28, 16) . pack('V', 48);
        if ($codePage === null) {
            $new .= pack('VV', 8, 0);
        } else {
            $new .= pack('VV', 24, 1) . pack('VV', 1, 16) . pack('vvvv', 2, 0, $codePage, 0);
        }
        if (strlen($new) > strlen($old)) {
            throw new CleanerException('Property set stream too short.');
        }

        return str_pad($new, strlen($old), "\x00");
    }

    /**
     * Whether a DocumentSummaryInformation property set holds the signature
     * of the VBA project (GKPIDDSI_DIGSIG in its first section). Read
     * without the limits of properties(), so that a long property list
     * cannot hide it; a list that does not fit in the stream is taken as
     * a damaged stream, so that the file is left as it is.
     *
     * @throws CleanerException when the property list does not fit in the stream
     */
    public static function hasVbaSignature(string $data): bool
    {
        if (strlen($data) < 48) {
            return false;
        }
        $offset = unpack('V', $data, 44)[1];
        if ($offset + 8 > strlen($data)) {
            return false;
        }
        $count = unpack('V', $data, $offset + 4)[1];
        if ($offset + 8 + $count * 8 > strlen($data)) {
            throw new CleanerException('Invalid property set stream.');
        }
        for ($i = 0; $i < $count; $i++) {
            if (unpack('V', $data, $offset + 8 + $i * 8)[1] === self::PID_VBA_SIGNATURE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Code page property (id 1) of the section at $offset, or null.
     */
    private static function codePage(string $data, int $offset): ?int
    {
        foreach (self::properties($data, $offset) as $id => $position) {
            if ($id === 1 && $position + 6 <= strlen($data) && unpack('v', $data, $position)[1] === 2) {
                return unpack('v', $data, $position + 4)[1];
            }
        }

        return null;
    }

    /**
     * Property ids of a section and the absolute positions of their values.
     *
     * @return array<int, int>
     */
    private static function properties(string $data, int $offset): array
    {
        if ($offset < 0 || $offset + 8 > strlen($data)) {
            return [];
        }
        $count = unpack('V', $data, $offset + 4)[1];
        if ($count > 1000 || $offset + 8 + $count * 8 > strlen($data)) {
            return [];
        }
        $properties = [];
        for ($i = 0; $i < $count; $i++) {
            [, $id, $position] = unpack('V2', $data, $offset + 8 + $i * 8);
            $properties[$id] = $offset + $position;
        }

        return $properties;
    }

    /**
     * Decoded values of a property set, for the log.
     *
     * @param array<int, string> $names
     * @return array<string, string>
     */
    public static function fields(string $data, array $names): array
    {
        $fields = [];
        try {
            if (strlen($data) < 48) {
                return [];
            }
            $sets = min(2, unpack('V', $data, 24)[1]);
            for ($s = 0; $s < $sets; $s++) {
                $sectionOffset = unpack('V', $data, 44 + $s * 20)[1] ?? 0;
                $properties = self::properties($data, $sectionOffset);
                $codePage = self::codePage($data, $sectionOffset) ?? 1252;
                $dictionary = $s === 1 && isset($properties[0]) ? self::dictionary($data, $properties[0], $codePage) : [];
                foreach ($properties as $id => $position) {
                    if ($id === 0 || $id === 1 || $id === 0x80000000 || $id === 0x80000003) {
                        continue;
                    }
                    $name = $s === 1 ? 'Custom:' . ($dictionary[$id] ?? (string)$id) : ($names[$id] ?? 'Property' . $id);
                    $fields['Office:' . $name] = self::value($data, $position, $codePage);
                    if (count($fields) >= 200) {
                        break 2;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $fields;
    }

    /**
     * Names of the custom properties (dictionary, property id 0).
     *
     * @return array<int, string>
     */
    private static function dictionary(string $data, int $position, int $codePage): array
    {
        $names = [];
        if ($position + 4 > strlen($data)) {
            return [];
        }
        $count = min(1000, unpack('V', $data, $position)[1]);
        $p = $position + 4;
        for ($i = 0; $i < $count && $p + 8 <= strlen($data); $i++) {
            [, $id, $length] = unpack('V2', $data, $p);
            $p += 8;
            $bytes = $codePage === 1200 ? $length * 2 : $length;
            if ($length > 1000 || $p + $bytes > strlen($data)) {
                break;
            }
            $names[$id] = self::text(substr($data, $p, $bytes), $codePage);
            $p += $codePage === 1200 ? ($bytes + 3) & ~3 : $bytes;
        }

        return $names;
    }

    private static function value(string $data, int $position, int $codePage): string
    {
        if ($position + 8 > strlen($data)) {
            return '';
        }
        $type = unpack('v', $data, $position)[1];
        $p = $position + 4;

        return match ($type) {
            2, 0x12 => (string)unpack('v', $data, $p)[1],
            3, 0x13 => (string)unpack('V', $data, $p)[1],
            11 => unpack('v', $data, $p)[1] ? 'true' : 'false',
            30 => self::text(substr($data, $p + 4, min(4096, unpack('V', $data, $p)[1])), $codePage),
            31 => self::text(substr($data, $p + 4, min(8192, unpack('V', $data, $p)[1] * 2)), 1200),
            64 => self::fileTime(substr($data, $p, 8)),
            default => '',
        };
    }

    private static function text(string $bytes, int $codePage): string
    {
        $encoding = match ($codePage) {
            1200 => 'UTF-16LE',
            65001 => 'UTF-8',
            1250, 1251, 1252, 1253, 1254, 1255, 1256, 1257, 1258 => 'Windows-' . $codePage,
            932 => 'SJIS-win',
            936 => 'CP936',
            949 => 'UHC',
            950 => 'BIG-5',
            default => 'Windows-1252',
        };
        $text = (string)@mb_convert_encoding($bytes, 'UTF-8', $encoding);
        $nul = strpos($text, "\x00");

        return trim($nul === false ? $text : substr($text, 0, $nul));
    }

    /**
     * A FILETIME: a date, or a duration (editing time) when before 1602.
     */
    private static function fileTime(string $bytes): string
    {
        if (strlen($bytes) < 8) {
            return '';
        }
        $ticks = unpack('P', $bytes)[1];
        if ($ticks <= 0) {
            return '';
        }
        $seconds = intdiv($ticks, 10000000);
        if ($seconds < 31536000) {
            return sprintf('%d min', intdiv($seconds, 60));
        }

        return gmdate('Y-m-d H:i:s', $seconds - 11644473600);
    }
}
