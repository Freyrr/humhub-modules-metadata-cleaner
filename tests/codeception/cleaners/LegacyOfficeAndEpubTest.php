<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CfbCleaner;
use humhub\modules\metadataCleaner\cleaners\CleanerException;
use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\cleaners\SignedDocumentException;
use humhub\modules\metadataCleaner\readers\FieldExtractor;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;
use ZipArchive;

/**
 * Legacy Word, Excel and PowerPoint files (Compound File Binary) and EPUB
 * e-books. The fixtures are made by tests/bin/make-legacy-office-and-epub.py.
 */
class LegacyOfficeAndEpubTest extends CleanerTestCase
{
    private const SECRETS = ['Mario', 'Secret', 'secret', 'ACME'];

    public static function legacyDocuments(): array
    {
        return [
            'doc' => ['meta.doc'],
            'xls' => ['meta.xls'],
            'ppt' => ['meta.ppt'],
        ];
    }

    /**
     * @dataProvider legacyDocuments
     */
    public function testLegacyPropertiesAreRemovedInPlace(string $name): void
    {
        $path = $this->copyFixture($name);
        $before = file_get_contents($path);
        $this->assertSame(FormatDetector::FORMAT_OFFICE, FormatDetector::detect($path));
        foreach (['Mario Rossi', 'Secret title'] as $secret) {
            $this->assertTrue(str_contains($before, $secret) || str_contains($before, self::utf16($secret)), "$name holds $secret before");
        }

        $result = (new MetadataCleanerService())->cleanPath($path);

        $this->assertSame(FormatDetector::FORMAT_OFFICE, $result->format);
        $this->assertTrue($result->changed);
        $after = file_get_contents($path);
        $this->assertSame(strlen($before), strlen($after), 'nothing changes size');
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $after, "$name: $secret (8-bit)");
            $this->assertStringNotContainsString(self::utf16($secret), $after, "$name: $secret (UTF-16)");
        }
        if ($this->hasExiftool()) {
            $tags = $this->exiftoolTags($path);
            foreach (['FlashPix:Author', 'FlashPix:Title', 'FlashPix:LastModifiedBy', 'FlashPix:Company', 'FlashPix:CreateDate'] as $tag) {
                $this->assertArrayNotHasKey($tag, $tags, "$name: $tag");
            }
        }
    }

    /**
     * @dataProvider legacyDocuments
     */
    public function testLegacySecondRunChangesNothing(string $name): void
    {
        $path = $this->copyFixture($name);
        (new MetadataCleanerService())->cleanPath($path);
        $once = file_get_contents($path);

        $result = (new MetadataCleanerService())->cleanPath($path);

        $this->assertFalse($result->changed);
        $this->assertSame($once, file_get_contents($path));
    }

    public function testLegacyFieldsAreReadForTheLog(): void
    {
        $path = $this->copyFixture('meta.doc');

        $result = (new MetadataCleanerService(new CleanOptions(collectPayloads: true)))->cleanPath($path);
        $fields = (new FieldExtractor())->extract($result->removed);

        $this->assertSame('Mario Rossi', $fields['Office:Author'] ?? null);
        $this->assertSame('Secret title', $fields['Office:Title'] ?? null);
        $this->assertSame('ACME Secret', $fields['Office:Custom:Company'] ?? null);
        $this->assertArrayHasKey('Office:WordCreateDate', $fields);
    }

    public function testExcelWriteAccessAndPowerPointUserAreBlanked(): void
    {
        $xls = $this->copyFixture('meta.xls');
        $result = (new MetadataCleanerService(new CleanOptions(collectPayloads: true)))->cleanPath($xls);
        $fields = (new FieldExtractor())->extract($result->removed);
        $this->assertArrayHasKey('Office:ExcelWriteAccess', $fields);

        $ppt = $this->copyFixture('meta.ppt');
        $result = (new MetadataCleanerService(new CleanOptions(collectPayloads: true)))->cleanPath($ppt);
        $fields = (new FieldExtractor())->extract($result->removed);
        $this->assertArrayHasKey('Office:PowerPointCurrentUser', $fields);
        if ($this->hasExiftool()) {
            $this->assertSame('', trim((string)($this->exiftoolTags($ppt)['FlashPix:CurrentUser'] ?? '')));
        }
    }

    public function testDirectoryTimesAreCleared(): void
    {
        $path = $this->copyFixture('meta.doc');
        // Give the root entry a modification time, as Word does.
        $offset = $this->directoryEntryOffset($path, 'Root Entry');
        $this->patch($path, $offset + 108, pack('P', 133500000000000000));

        $result = (new MetadataCleanerService(new CleanOptions(collectPayloads: true)))->cleanPath($path);

        $this->assertContains('Office:DirectoryTimes', array_map(static fn ($b) => $b->location, $result->removed));
        $this->assertSame(str_repeat("\x00", 16), substr(file_get_contents($path), $offset + 100, 16));
    }

    public function testSignedLegacyDocumentIsLeftUnchanged(): void
    {
        $path = $this->copyFixture('meta.doc');
        $this->renameEntry($path, "\x01CompObj", '_signatures');
        $before = file_get_contents($path);

        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('A signed document must not be cleaned.');
        } catch (SignedDocumentException) {
        }
        $this->assertSame($before, file_get_contents($path));
    }

    /**
     * Excel and PowerPoint keep the signature of the macros in the
     * DocumentSummaryInformation stream (GKPIDDSI_DIGSIG, id 0x18):
     * emptying it would leave the macros unsigned, so the file is stored
     * as it is, like a signed document.
     */
    public function testSignedMacrosInTheDocumentSummaryLeaveTheFileUnchanged(): void
    {
        foreach (['meta.xls', 'meta.ppt'] as $name) {
            $path = $this->copyFixture($name);
            $data = file_get_contents($path);
            // FMTID_DocSummaryInformation, at byte 28 of the stream.
            $fmtid = pack('H*', '02d5cdd59c2e1b10939708002b2cf9ae');
            $at = strpos($data, $fmtid);
            $this->assertNotFalse($at, "$name has a document summary");
            $stream = $at - 28;
            $section = $stream + unpack('V', $data, $stream + 44)[1];
            $count = unpack('V', $data, $section + 4)[1];
            $this->assertGreaterThanOrEqual(1, $count, "$name: properties in the document summary");
            // The id of the last property becomes the one of the signature.
            $this->patch($path, $section + 8 + ($count - 1) * 8, pack('V', 0x18));
            $before = file_get_contents($path);

            try {
                (new MetadataCleanerService())->cleanPath($path);
                $this->fail("$name: a document with signed macros must not be cleaned.");
            } catch (SignedDocumentException) {
            }
            $this->assertSame($before, file_get_contents($path), $name);
        }
    }

    /**
     * Word keeps the signature of the macros in a \005DigitalSignature
     * stream (also ...Ex and ...Ext for newer signatures).
     */
    public function testSignedMacroStreamLeavesTheFileUnchanged(): void
    {
        foreach (["\x05DigitalSignature", "\x05DigitalSignatureEx", "\x05DigitalSignatureExt"] as $stream) {
            $path = $this->copyFixture('meta.doc');
            $this->renameEntry($path, "\x01CompObj", $stream);
            $before = file_get_contents($path);

            try {
                (new MetadataCleanerService())->cleanPath($path);
                $this->fail('A document with signed macros must not be cleaned.');
            } catch (SignedDocumentException) {
            }
            $this->assertSame($before, file_get_contents($path));
        }
    }

    public function testVbaSignatureIsFoundInAnyPosition(): void
    {
        $set = static function (array $ids, int $claimed = -1): string {
            $section = pack('VV', 8 + count($ids) * 8, $claimed < 0 ? count($ids) : $claimed);
            foreach ($ids as $i => $id) {
                $section .= pack('VV', $id, 8 + count($ids) * 8);
            }

            return pack('vvV', 0xFFFE, 0, 0x00020006) . str_repeat("\x00", 16) . pack('V', 1)
                . pack('H*', '02d5cdd59c2e1b10939708002b2cf9ae') . pack('V', 48) . $section . pack('vvvv', 2, 0, 1252, 0);
        };
        $this->assertFalse(CfbCleaner::hasVbaSignature($set([1, 2, 0x0F])));
        $this->assertTrue(CfbCleaner::hasVbaSignature($set([1, 0x18])));
        $ids = range(2, 1500);
        $ids[] = 0x18;
        $this->assertTrue(CfbCleaner::hasVbaSignature($set($ids)), 'a long property list cannot hide the signature');
        $this->expectException(CleanerException::class);
        CfbCleaner::hasVbaSignature($set([1, 2], 100000));
    }

    /**
     * A directory of 65,536 entries spread over sectors that are not next
     * to each other: every entry is found with a binary search, not by
     * walking the whole directory again (MG-QUAL-11).
     */
    public function testFragmentedDirectoryIsCleanedQuickly(): void
    {
        $entries = 65536;
        $dirSectors = intdiv($entries * 128, 512);
        $total = $dirSectors * 2;
        $fatCount = intdiv(($total + 200) * 4 + 511, 512);
        $difatCount = (int)ceil(max(0, $fatCount - 109) / 127);
        $fatStart = $total;
        $difatStart = $fatStart + $fatCount;
        $fat = array_fill(0, $fatCount * 128, 0xFFFFFFFF);
        for ($k = 0; $k < $dirSectors; $k++) {
            $fat[$k * 2] = $k + 1 < $dirSectors ? ($k + 1) * 2 : 0xFFFFFFFE;
        }
        for ($k = 0; $k < $fatCount; $k++) {
            $fat[$fatStart + $k] = 0xFFFFFFFD;
        }
        for ($k = 0; $k < $difatCount; $k++) {
            $fat[$difatStart + $k] = 0xFFFFFFFC;
        }
        $sectors = array_fill(0, $difatStart + $difatCount, str_repeat("\x00", 512));
        $entry = static function (string $name, int $type, int $child): string {
            $utf16 = self::utf16($name) . "\x00\x00";

            return str_pad($utf16, 64, "\x00") . pack('vCCVVV', strlen($utf16), $type, 1, 0xFFFFFFFF, 0xFFFFFFFF, $child)
                . str_repeat("\x00", 20) . str_repeat("\x01", 16) . pack('VP', 0xFFFFFFFE, 0);
        };
        $directory = $entry('Root Entry', 5, 1) . $entry('WordDocument', 2, 0xFFFFFFFF);
        for ($i = 2; $i < $entries; $i++) {
            $directory .= $entry('S' . $i, 2, 0xFFFFFFFF);
        }
        for ($k = 0; $k < $dirSectors; $k++) {
            $sectors[$k * 2] = substr($directory, $k * 512, 512);
        }
        $fatBytes = pack('V*', ...$fat);
        for ($k = 0; $k < $fatCount; $k++) {
            $sectors[$fatStart + $k] = substr($fatBytes, $k * 512, 512);
        }
        $rest = range($fatStart + 109, $fatStart + $fatCount - 1);
        for ($d = 0; $d < $difatCount; $d++) {
            $chunk = array_pad(array_slice($rest, $d * 127, 127), 127, 0xFFFFFFFF);
            $chunk[] = $d + 1 < $difatCount ? $difatStart + $d + 1 : 0xFFFFFFFE;
            $sectors[$difatStart + $d] = pack('V*', ...$chunk);
        }
        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 16)
            . pack('vvvvv', 0x3E, 3, 0xFFFE, 9, 6) . str_repeat("\x00", 6)
            . pack('VVVVVVVVV', 0, $fatCount, 0, 0, 4096, 0xFFFFFFFE, 0, $difatStart, $difatCount)
            . pack('V109', ...range($fatStart, $fatStart + 108));
        $path = $this->tempPath('fragmented.doc');
        file_put_contents($path, $header . implode('', $sectors));
        unset($sectors, $directory, $fat, $fatBytes, $rest);

        $start = microtime(true);
        $result = (new CfbCleaner())->clean($path, new CleanOptions());

        $this->assertTrue($result->changed, 'the directory times are cleared');
        $this->assertLessThan(5.0, microtime(true) - $start, 'linear time (about 12 s with a linear search)');
        unset($result);
        gc_mem_caches();
    }

    public static function otherCompoundFiles(): array
    {
        return [
            'not an Office document' => ['WordDocument', 'MyDocument'],
            'encrypted Office 2007+ package' => ["\x01CompObj", 'EncryptedPackage'],
        ];
    }

    /**
     * @dataProvider otherCompoundFiles
     */
    public function testOtherCompoundFilesAreNotHandled(string $from, string $to): void
    {
        $path = $this->copyFixture('meta.doc');
        $this->renameEntry($path, $from, $to);
        $before = file_get_contents($path);

        $result = (new MetadataCleanerService())->cleanPath($path);

        $this->assertNull($result->format);
        $this->assertSame($before, file_get_contents($path));
    }

    /**
     * A damaged Word file that still names its WordDocument stream is a
     * file that cannot be cleaned (rejected when the setting says so).
     */
    public function testBrokenLegacyDocumentIsRejectedAndLeftUntouched(): void
    {
        $path = $this->copyFixture('meta.doc');
        // The first FAT sector points outside of the file.
        $this->patch($path, 76, pack('V', 0x00FFFFF0));
        $before = file_get_contents($path);

        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('No exception for a broken file.');
        } catch (CleanerException) {
        }
        $this->assertSame($before, file_get_contents($path));
    }

    /**
     * A Word file cut before its directory names no stream any more: it
     * cannot be told from other compound files and is stored as it is.
     */
    public function testTruncatedLegacyDocumentIsStoredAsItIs(): void
    {
        $path = $this->copyFixture('broken.doc');
        $before = file_get_contents($path);

        $result = (new MetadataCleanerService())->cleanPath($path);

        $this->assertNull($result->format);
        $this->assertSame($before, file_get_contents($path));
    }

    /**
     * A damaged compound file that names no Word, Excel or PowerPoint
     * stream (installer, Outlook message...) is not treated as a damaged
     * Office document: it is stored as it is, as before 1.0.12.
     */
    public function testBrokenOtherCompoundFileIsNotHandled(): void
    {
        $path = $this->tempPath('broken.msi');
        file_put_contents($path, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 16) . pack('vvvvv', 0x3E, 3, 0xFFFE, 9, 6) . str_repeat("\xFF", 2000));
        $before = file_get_contents($path);

        $result = (new MetadataCleanerService())->cleanPath($path);

        $this->assertNull($result->format);
        $this->assertSame($before, file_get_contents($path));
    }

    /**
     * A header that claims far more FAT sectors than the file needs must
     * not make the cleaner load them: memory stays a small fraction of the
     * file size, so a crafted file cannot exhaust PHP memory (a fatal error
     * that would fail the upload).
     */
    public function testCraftedFatSizeKeepsMemoryLow(): void
    {
        $sectors = 16384;
        $data = str_repeat("\x00", ($sectors + 1) * 512);
        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 16)
            . pack('vvvvv', 0x3E, 3, 0xFFFE, 9, 6) . str_repeat("\x00", 6)
            . pack('VVVVVVVVV', 0, $sectors, 0, 0, 4096, 0xFFFFFFFE, 0, 109, intdiv($sectors, 127) + 1);
        $header .= pack('V109', ...range(0, 108));
        $data = substr_replace($data, $header, 0, strlen($header));
        // DIFAT sectors from 109 on, each listing 127 more "FAT sectors".
        for ($k = 0, $next = 109; $k < 130; $k++, $next++) {
            $values = range(109 + 130 + $k * 127, 109 + 130 + $k * 127 + 126);
            $data = substr_replace($data, pack('V127', ...$values) . pack('V', $next + 1), ($next + 1) * 512, 512);
        }
        $path = $this->tempPath('crafted.doc');
        file_put_contents($path, $data . self::utf16('WordDocument'));
        $before = md5_file($path);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        try {
            (new CfbCleaner())->clean($path, new CleanOptions());
        } catch (CleanerException) {
        }

        $this->assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $base);
        $this->assertSame($before, md5_file($path));
    }

    public function testEmptyPropertySetKeepsTheCodePage(): void
    {
        $path = $this->copyFixture('meta.doc');
        (new MetadataCleanerService())->cleanPath($path);
        $data = file_get_contents($path);
        // The FMTID of SummaryInformation, followed by the offset 48 and an
        // empty section holding only the code page (UTF-8, 65001).
        $fmtid = hex2bin('e0859ff2f94f6810ab9108002b27b3d9');
        $at = strpos($data, $fmtid);
        $this->assertNotFalse($at);
        $set = substr($data, $at - 28, 72);
        $this->assertSame(1, unpack('V', $set, 24)[1], 'one section');
        $this->assertSame([1 => 24, 2 => 1], unpack('V2', $set, 48), 'size 24, one property');
        $this->assertSame(65001, unpack('v', $set, 68)[1]);
        $this->assertSame($set, CfbCleaner::emptyPropertySet($set), 'an empty property set stays as it is');
    }

    // EPUB

    public function testEpubMetadataIsRemovedAndContentKept(): void
    {
        foreach (['meta.epub' => 'OEBPS/content.opf', 'meta-epub2.epub' => 'content.opf'] as $name => $opf) {
            $path = $this->copyFixture($name);
            $before = $this->entries($path);

            $result = (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($path);

            $this->assertSame(FormatDetector::FORMAT_OFFICE, $result->format);
            $this->assertTrue($result->changed);
            $after = $this->entries($path);
            $this->assertSame('mimetype', array_key_first($after), "$name: mimetype stays first");
            $this->assertArrayNotHasKey('iTunesMetadata.plist', $after);
            $this->assertArrayNotHasKey('META-INF/calibre_bookmarks.txt', $after);
            foreach ($before as $entry => $content) {
                if ($entry === $opf || !isset($after[$entry])) {
                    continue;
                }
                $this->assertSame($content, $after[$entry], "$name: $entry unchanged");
            }
            $package = $after[$opf];
            foreach (array_merge(self::SECRETS, ['calibre', 'Jane Author', '2026-11-04']) as $secret) {
                $this->assertStringNotContainsString($secret, $package, "$name: $secret");
            }
            foreach (['The Stormy Night', '<dc:language>en</dc:language>', 'unique-identifier='] as $kept) {
                $this->assertStringContainsString($kept, $package, "$name keeps $kept");
            }
            $doc = new \DOMDocument();
            $this->assertTrue($doc->loadXML($package), "$name: valid package document");

            $second = (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($path);
            $this->assertFalse($second->changed, "$name: second run");
        }
    }

    public function testEpubRequiredMetadataIsKept(): void
    {
        $path = $this->copyFixture('meta.epub');
        (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($path);
        $package = $this->entries($path)['OEBPS/content.opf'];

        $this->assertStringContainsString('<dc:identifier id="pub-id">urn:uuid:12345678-1234-4234-8234-123456789abc</dc:identifier>', $package);
        $this->assertStringContainsString('<meta property="dcterms:modified">', $package);
        $this->assertStringContainsString('refines="#t1"', $package);
        $this->assertStringNotContainsString('refines="#bkp"', $package);

        $path = $this->copyFixture('meta-epub2.epub');
        (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($path);
        $this->assertStringContainsString('<meta name="cover" content="cover-image"/>', $this->entries($path)['content.opf']);
    }

    /**
     * Fixed-layout and read-aloud e-books need their rendering properties,
     * and obfuscated fonts may be keyed to an identifier other than the
     * unique one.
     */
    public function testEpubRenderingPropertiesAndFontKeysAreKept(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }
        $path = $this->copyFixture('meta.epub');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $opf = (string)$zip->getFromName('OEBPS/content.opf');
        $extra = '<dc:identifier id="calibre-id">urn:uuid:aaaaaaaa-1234-4234-8234-123456789abc</dc:identifier>'
            . '<meta property="rendition:layout">pre-paginated</meta>'
            . '<meta property="media:duration" refines="#mo1">0:01:02</meta>'
            . '<meta property="schema:accessMode">textual</meta>'
            . '<meta name="original-resolution" content="1024x768"/>'
            . '<meta property="calibre:user_categories">Mario</meta>';
        $zip->addFromString('OEBPS/content.opf', str_replace('</metadata>', $extra . '</metadata>', $opf));
        $zip->addFromString('META-INF/encryption.xml', '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container"/>');
        $zip->close();

        (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($path);

        $package = $this->entries($path)['OEBPS/content.opf'];
        foreach (['calibre-id', 'rendition:layout', 'refines="#mo1"', 'schema:accessMode', 'original-resolution'] as $kept) {
            $this->assertStringContainsString($kept, $package, $kept);
        }
        $this->assertStringNotContainsString('Mario', $package);
    }

    /**
     * EPUB Accessibility: the conformance statement (meta or link) and the
     * certifier stay, other links (records in shop catalogues) go.
     */
    public function testEpubAccessibilityConformanceIsKept(): void
    {
        $path = $this->epubWithMetadata(
            '<meta property="dcterms:conformsTo">EPUB Accessibility 1.1 - WCAG 2.1 Level AA</meta>'
            . '<meta property="a11y:certifiedBy" id="cert">Accessible Books Inc.</meta>'
            . '<meta property="a11y:certifierCredential" refines="#cert">Certified</meta>'
            . '<link rel="dcterms:conformsTo" href="http://www.idpf.org/epub/a11y/accessibility-20170105.html#wcag-aa"/>'
            . '<link rel="a11y:certifierReport" href="https://example.org/report"/>'
            . '<link rel="record" href="https://shop.example/Mario.xml" media-type="application/marc"/>'
            . '<meta name="dcterms:conformsTo" content="EPUB Accessibility 1.0"/>'
        );

        (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($path);

        $package = $this->entries($path)['OEBPS/content.opf'];
        foreach (['<meta property="dcterms:conformsTo">EPUB Accessibility 1.1', 'a11y:certifiedBy', 'refines="#cert"',
            '<link rel="dcterms:conformsTo"', 'a11y:certifierReport', '<meta name="dcterms:conformsTo"'] as $kept) {
            $this->assertStringContainsString($kept, $package, $kept);
        }
        $this->assertStringNotContainsString('Mario', $package);
    }

    /**
     * MG-QUAL-11: a small file with hundreds of thousands of empty
     * metadata elements must not keep a PHP worker busy. Over the limits
     * the e-book is a file that cannot be cleaned: stored as it is (or
     * rejected, depending on the settings), quickly.
     */
    public function testEpubWithTooManyMetadataElementsIsRefusedQuickly(): void
    {
        foreach (['<x-metadata/>' => 150000, '<dc:subject>Mario</dc:subject>' => 20000] as $element => $count) {
            $path = $this->epubWithMetadata(str_repeat($element, $count));
            $before = file_get_contents($path);
            $this->assertLessThan(1048576, strlen($before), 'small file');

            $start = microtime(true);
            try {
                (new MetadataCleanerService())->cleanPath($path);
                $this->fail('No exception for too many metadata elements.');
            } catch (CleanerException $e) {
                $this->assertStringContainsString('too many', $e->getMessage());
            }
            $this->assertLessThan(2.0, microtime(true) - $start, "$element: refused quickly");
            $this->assertSame($before, file_get_contents($path));
        }
    }

    public function testEpubWithHugePackageDocumentIsRefused(): void
    {
        $path = $this->epubWithMetadata('<!--' . str_repeat(' ', 5 * 1048576) . '-->');

        $this->expectException(CleanerException::class);
        $this->expectExceptionMessage('too large');
        (new MetadataCleanerService())->cleanPath($path);
    }

    public function testEpubWithManyRemovedValuesStaysFastAndTheLogIsBounded(): void
    {
        $path = $this->epubWithMetadata(str_repeat('<dc:subject>' . str_repeat('Mario ', 340) . '</dc:subject>', 1500));

        $start = microtime(true);
        $result = (new MetadataCleanerService(new CleanOptions(collectPayloads: true)))->cleanPath($path);

        $this->assertTrue($result->changed);
        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertStringNotContainsString('Mario', $this->entries($path)['OEBPS/content.opf']);
        $subjects = (new FieldExtractor())->extract($result->removed)['EPUB:dc:subject'] ?? '';
        $this->assertLessThan(30000, strlen($subjects), 'only the first values, cut, go to the log');
    }

    public function testEpubCopyrightIsKeptWhenAsked(): void
    {
        $path = $this->copyFixture('meta.epub');

        $result = (new MetadataCleanerService(new CleanOptions(collectPayloads: true, keepCopyright: true)))->cleanPath($path);

        $package = $this->entries($path)['OEBPS/content.opf'];
        $this->assertStringContainsString('<dc:creator id="cre">Jane Author</dc:creator>', $package);
        $this->assertStringContainsString('refines="#cre"', $package);
        $this->assertStringContainsString('<dc:rights>Copyright 2026 Jane Author</dc:rights>', $package);
        $this->assertStringNotContainsString('Mario', $package);
        $fields = (new FieldExtractor())->extract($result->removed);
        $this->assertSame('Mario Rossi', $fields['EPUB:dc:contributor'] ?? null);
        $this->assertArrayNotHasKey('EPUB:dc:creator', $fields);
    }

    public function testSignedEpubIsLeftUnchanged(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }
        $path = $this->copyFixture('meta.epub');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $zip->addFromString('META-INF/signatures.xml', '<signatures/>');
        $zip->close();
        $before = file_get_contents($path);

        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('A signed e-book must not be cleaned.');
        } catch (SignedDocumentException) {
        }
        $this->assertSame($before, file_get_contents($path));
    }

    public function testBrokenEpubIsRejectedAndLeftUntouched(): void
    {
        $path = $this->copyFixture('broken.epub');
        $before = file_get_contents($path);

        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('No exception for a broken file.');
        } catch (CleanerException) {
        }
        $this->assertSame($before, file_get_contents($path));
    }

    public function testDisabledOfficeTypeLeavesLegacyAndEpubFilesAlone(): void
    {
        foreach (['meta.doc', 'meta.epub'] as $name) {
            $path = $this->copyFixture($name);
            $before = file_get_contents($path);
            $formats = array_values(array_diff(FormatDetector::ALL_FORMATS, [FormatDetector::FORMAT_OFFICE]));

            $result = (new MetadataCleanerService(new CleanOptions(), $formats))->cleanPath($path);

            $this->assertNull($result->format, $name);
            $this->assertSame($before, file_get_contents($path), $name);
        }
    }

    /**
     * The meta.epub fixture with $xml added to the metadata of its package
     * document.
     */
    private function epubWithMetadata(string $xml): string
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }
        $path = $this->copyFixture('meta.epub');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $opf = (string)$zip->getFromName('OEBPS/content.opf');
        $zip->addFromString('OEBPS/content.opf', str_replace('</metadata>', $xml . '</metadata>', $opf));
        $zip->setCompressionName('OEBPS/content.opf', ZipArchive::CM_DEFLATE, 9);
        $zip->close();

        return $path;
    }

    private function hasExiftool(): bool
    {
        exec('exiftool -ver 2>' . self::nullDevice(), $out, $code);

        return $code === 0;
    }

    private function tempPath(string $name): string
    {
        $path = sys_get_temp_dir() . '/mdct-' . bin2hex(random_bytes(6)) . '-' . $name;
        $this->registerTmp($path);

        return $path;
    }

    private static function utf16(string $text): string
    {
        return (string)mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    }

    /**
     * @return array<string, string> entry name => content, in archive order
     */
    private function entries(string $path): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true, "$path opens as ZIP");
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string)$zip->getNameIndex($i)] = (string)$zip->getFromIndex($i);
        }
        $zip->close();

        return $entries;
    }

    /**
     * File offset of the directory entry of a compound file with this name.
     * Follows the directory chain (small files: the FAT fits in one sector).
     */
    private function directoryEntryOffset(string $path, string $name): int
    {
        $data = file_get_contents($path);
        $sectorSize = 1 << unpack('v', $data, 30)[1];
        $fat = array_values(unpack('V*', substr($data, (unpack('V', $data, 76)[1] + 1) * $sectorSize, $sectorSize)));
        $needle = str_pad(self::utf16($name) . "\x00\x00", 64, "\x00");
        for ($sector = unpack('V', $data, 48)[1], $n = 0; $sector < 0xFFFFFFFA && $n < 100; $sector = $fat[$sector], $n++) {
            for ($i = 0; $i < $sectorSize / 128; $i++) {
                $offset = ($sector + 1) * $sectorSize + $i * 128;
                if (substr($data, $offset, 64) === $needle) {
                    return $offset;
                }
            }
        }
        $this->fail("No directory entry $name in $path");
    }

    private function renameEntry(string $path, string $from, string $to): void
    {
        $offset = $this->directoryEntryOffset($path, $from);
        $name = self::utf16($to) . "\x00\x00";
        $this->patch($path, $offset, str_pad($name, 64, "\x00") . pack('v', strlen($name)));
    }

    private function patch(string $path, int $offset, string $bytes): void
    {
        $data = file_get_contents($path);
        file_put_contents($path, substr_replace($data, $bytes, $offset, strlen($bytes)));
    }
}
