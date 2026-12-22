<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CleanerException;
use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\cleaners\OfficeCleaner;
use humhub\modules\metadataCleaner\cleaners\PdfCleaner;
use humhub\modules\metadataCleaner\cleaners\TiffCleaner;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * Fixes of the 1.0.11 code review: Canon CR3 detection, damaged TIFF files,
 * TIFF zeroing limits, PDF information in several object streams, Office
 * archive comments.
 */
class ReviewFixesTest extends CleanerTestCase
{
    private function tmpFile(string $content, string $ext): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdct');
        $path = $tmp . '.' . $ext;
        rename($tmp, $path);
        file_put_contents($path, $content);
        $this->registerTmp($path);

        return $path;
    }

    private static function box(string $type, string $body): string
    {
        return pack('N', 8 + strlen($body)) . $type . $body;
    }

    public function testCanonCr3IsNotTakenForAVideo(): void
    {
        $canon = hex2bin('85c0b687820f11e08111f4ce462b6a48');
        $xmp = hex2bin('be7acfcb97a942e89c71999491e3afac');
        $moov = self::box('moov', self::box('uuid', $canon . self::box('CMT4', "II*\x00GPS 45.4642N 9.1900E"))
            . self::box('mvhd', str_repeat("\x00", 100)));
        $data = self::box('ftyp', 'crx ' . pack('N', 1) . 'crx isom') . $moov
            . self::box('uuid', $xmp . '<x:xmpmeta/>') . self::box('mdat', str_repeat("\x11", 64));
        $path = $this->tmpFile($data, 'cr3');

        $this->assertNull(FormatDetector::detectType($path));
        $this->assertNull(FormatDetector::detectFromBytes(substr($data, 0, 64)));
        $result = (new MetadataCleanerService())->cleanPath($path);
        $this->assertNull($result->format);
        $this->assertSame($data, file_get_contents($path), 'the CR3 file is stored unchanged');
    }

    public function testOtherIsoBmffVideosAreStillCleaned(): void
    {
        $this->assertSame(FormatDetector::FORMAT_VIDEO, FormatDetector::detect($this->fixture('meta.mp4')));
        $this->assertSame(FormatDetector::FORMAT_VIDEO, FormatDetector::detect($this->fixture('meta.mov')));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function damagedTiffProvider(): array
    {
        return [
            'shorter than a header' => ["II*\x00\x08\x00"],
            'first directory without entries' => ["II*\x00\x08\x00\x00\x00\x00\x00\x00\x00\x00\x00" . str_repeat("\x00", 16)],
        ];
    }

    /**
     * @dataProvider damagedTiffProvider
     */
    public function testDamagedTiffIsNotAnErrorOfTheModule(string $data): void
    {
        $path = $this->tmpFile($data, 'tif');
        $this->assertSame(FormatDetector::FORMAT_TIFF, FormatDetector::detectType($path));
        try {
            // Either refused as a file that cannot be cleaned, or left as it is.
            $this->assertFalse((new MetadataCleanerService())->cleanPath($path)->changed);
        } catch (InternalErrorException $e) {
            $this->fail('A damaged TIFF is not an error of the module: ' . $e->getMessage());
        } catch (CleanerException) {
        }
        $this->assertSame($data, file_get_contents($path));
    }

    /**
     * A little-endian 1x1 grey TIFF: Make (removed) at offset $makeOffset,
     * XResolution (kept) at offset $xResOffset.
     */
    private static function tiff(int $makeOffset, int $xResOffset): string
    {
        $entries = [
            [0x0100, 3, 1, pack('v', 1) . "\x00\x00"],
            [0x0101, 3, 1, pack('v', 1) . "\x00\x00"],
            [0x0102, 3, 1, pack('v', 8) . "\x00\x00"],
            [0x0103, 3, 1, pack('v', 1) . "\x00\x00"],
            [0x0106, 3, 1, pack('v', 1) . "\x00\x00"],
            [0x010F, 2, 12, pack('V', $makeOffset)],
            [0x0111, 4, 1, pack('V', 200)],
            [0x0115, 3, 1, pack('v', 1) . "\x00\x00"],
            [0x0116, 4, 1, pack('V', 1)],
            [0x0117, 4, 1, pack('V', 1)],
            [0x011A, 5, 1, pack('V', $xResOffset)],
        ];
        $ifd = pack('v', count($entries));
        foreach ($entries as [$tag, $type, $count, $value]) {
            $ifd .= pack('vvV', $tag, $type, $count) . $value;
        }
        $ifd .= pack('V', 0);
        $data = "II*\x00" . pack('V', 8) . $ifd;
        $data = str_pad($data, 256, "\x00");
        $data = substr_replace($data, 'SecretCamera', $makeOffset, 12);
        $data = substr_replace($data, pack('VV', 72, 1), $xResOffset, 8);

        return substr_replace($data, "\x80", 200, 1);
    }

    public function testTiffValueInsideTheHeaderIsRefused(): void
    {
        $data = self::tiff(160, 180);
        // Make now points into the header.
        $data = substr_replace($data, pack('V', 2), 8 + 2 + 5 * 12 + 8, 4);
        $path = $this->tmpFile($data, 'tif');
        try {
            (new TiffCleaner())->clean($path, new CleanOptions());
            $this->fail('A value inside the header must be refused.');
        } catch (InternalErrorException $e) {
            $this->fail('Not an error of the module: ' . $e->getMessage());
        } catch (CleanerException) {
        }
        $this->assertSame($data, file_get_contents($path));
    }

    public function testTiffKeptValueSharingBytesWithARemovedOneStaysIntact(): void
    {
        // Make (12 bytes at 160) overlaps XResolution (8 bytes at 164).
        $path = $this->tmpFile(self::tiff(160, 164), 'tif');
        $result = (new TiffCleaner())->clean($path, new CleanOptions());
        $this->assertTrue($result->changed);
        $out = file_get_contents($path);
        $this->assertSame("II*\x00", substr($out, 0, 4), 'the header is kept');
        $this->assertSame("\x00\x00\x00\x00", substr($out, 160, 4), 'the part of Make outside XResolution is zeroed');
        $this->assertSame(pack('VV', 72, 1), substr($out, 164, 8), 'XResolution is intact');
        $this->assertSame("\x80", $out[200], 'the image data is intact');
        $this->assertSame(FormatDetector::FORMAT_TIFF, FormatDetector::detectType($path));
    }

    /**
     * A PDF whose information dictionary (object 5) is in two object
     * streams, one per revision, and optionally also as a plain object.
     */
    private static function pdfWithInfoInObjectStreams(bool $alsoPlain): string
    {
        $pdf = "%PDF-1.5\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n";
        foreach (['Alice' => 10, 'Bob' => 11] as $author => $num) {
            $objects = '<< /Author (' . $author . ') /Producer (Secret Writer 1.0) >>';
            $header = '5 0 ';
            $plain = $header . $objects . str_repeat(' ', 64);
            $stream = gzcompress($plain, 1);
            $pdf .= "$num 0 obj\n<< /Type /ObjStm /N 1 /First " . strlen($header) . ' /Length ' . strlen($stream) . " /Filter /FlateDecode >>\nstream\n" . $stream . "\nendstream\nendobj\n";
        }
        if ($alsoPlain) {
            $pdf .= "5 0 obj\n<< /Author (Carol) >>\nendobj\n";
        }

        return $pdf . "trailer\n<< /Root 1 0 R /Info 5 0 R >>\n%%EOF\n";
    }

    public function testPdfInformationIsRemovedFromEveryObjectStream(): void
    {
        foreach ([false, true] as $alsoPlain) {
            $path = $this->tmpFile(self::pdfWithInfoInObjectStreams($alsoPlain), 'pdf');
            $result = (new PdfCleaner())->clean($path, new CleanOptions());
            $this->assertTrue($result->changed);
            $out = file_get_contents($path);
            preg_match_all('/stream\n(.*?)\nendstream/s', $out, $streams);
            $this->assertCount(2, $streams[1]);
            foreach ($streams[1] as $stream) {
                $decoded = gzuncompress($stream);
                $this->assertIsString($decoded);
                $this->assertStringNotContainsString('Author', $decoded);
                $this->assertStringNotContainsString('Secret Writer', $decoded);
            }
            $this->assertStringNotContainsString('Carol', $out);
            $this->assertSame(strlen(self::pdfWithInfoInObjectStreams($alsoPlain)), strlen($out), 'the size does not change');
        }
    }

    public function testOfficeArchiveCommentIsListedAsRemoved(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }
        $path = $this->copyFixture('meta.docx');
        // First clean the properties, then add only a comment.
        (new OfficeCleaner())->clean($path, new CleanOptions());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $zip->setArchiveComment('Made on the PC of Mario Rossi');
        $zip->close();

        $result = (new OfficeCleaner())->clean($path, new CleanOptions(collectPayloads: true));
        $this->assertTrue($result->changed);
        $this->assertTrue($result->hadMetadata(), 'the comment counts as removed metadata');
        $this->assertSame(['Office:ZipComment' => 'Made on the PC of Mario Rossi'], $result->removed[0]->fields);
        $this->assertStringNotContainsString('Mario Rossi', (string)file_get_contents($path));
        $this->assertFalse((new OfficeCleaner())->clean($path, new CleanOptions())->changed);
    }
}
