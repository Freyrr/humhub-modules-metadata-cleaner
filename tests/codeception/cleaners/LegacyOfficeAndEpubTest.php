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

    public function testBrokenLegacyDocumentIsRejectedAndLeftUntouched(): void
    {
        $path = $this->copyFixture('broken.doc');
        $before = file_get_contents($path);

        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('No exception for a broken file.');
        } catch (CleanerException) {
        }
        $this->assertSame($before, file_get_contents($path));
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

    private function hasExiftool(): bool
    {
        exec('exiftool -ver 2>' . self::nullDevice(), $out, $code);

        return $code === 0;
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
