<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\CopyrightCollector;
use humhub\modules\metadataCleaner\cleaners\CopyrightKeeper;
use humhub\modules\metadataCleaner\cleaners\MetadataBlock;
use humhub\modules\metadataCleaner\cleaners\TiffHeader;
use humhub\modules\metadataCleaner\readers\FieldExtractor;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * The "Keep the copyright information" setting (DMCA §1202): the copyright
 * fields survive, everything else is still removed, and with the setting
 * off the fields are removed as before.
 */
class CopyrightTest extends CleanerTestCase
{
    private const EXIF = ['-EXIF:Artist=Jane Doe', '-EXIF:Copyright=(c) 2026 Jane Doe'];
    private const IPTC = ['-IPTC:By-line=Jane Doe', '-IPTC:Credit=Example Agency', '-IPTC:CopyrightNotice=(c) Jane Doe', '-IPTC:City=Milano'];
    private const XMP = [
        '-XMP-dc:Creator=Jane Doe', '-XMP-dc:Rights=All rights reserved', '-XMP-xmpRights:Marked=True',
        '-XMP-xmpRights:WebStatement=https://example.com/license', '-XMP-photoshop:Credit=Example Agency',
        '-XMP-photoshop:City=Milano', '-XMP-xmp:CreatorTool=Editor',
    ];
    private const NOISE = ['-EXIF:Make=TestPhone', '-EXIF:Software=TestOS', '-GPSLatitude=45.46', '-GPSLatitudeRef=N'];

    private const KEPT_EXIF = ['IFD0:Artist' => 'Jane Doe', 'IFD0:Copyright' => '(c) 2026 Jane Doe'];
    private const KEPT_IPTC = ['IPTC:By-line' => 'Jane Doe', 'IPTC:Credit' => 'Example Agency', 'IPTC:CopyrightNotice' => '(c) Jane Doe'];
    private const KEPT_XMP = [
        'XMP-dc:Creator' => 'Jane Doe', 'XMP-dc:Rights' => 'All rights reserved', 'XMP-xmpRights:Marked' => true,
        'XMP-xmpRights:WebStatement' => 'https://example.com/license', 'XMP-photoshop:Credit' => 'Example Agency',
    ];

    public static function files(): array
    {
        return [
            'jpeg' => ['meta-plain.jpg', [...self::EXIF, ...self::IPTC, ...self::XMP, ...self::NOISE], self::KEPT_EXIF + self::KEPT_IPTC + self::KEPT_XMP, true],
            'png' => ['meta.png', [...self::EXIF, ...self::XMP, ...self::NOISE, '-PNG:Copyright=(c) Jane Doe', '-PNG:Author=Jane Doe', '-PNG:Comment=hello'],
                self::KEPT_EXIF + self::KEPT_XMP + ['PNG:Copyright' => '(c) Jane Doe', 'PNG:Author' => 'Jane Doe'], true],
            'webp' => ['meta.webp', [...self::EXIF, ...self::XMP, ...self::NOISE], self::KEPT_EXIF + self::KEPT_XMP, false],
            'gif' => ['meta.gif', self::XMP, self::KEPT_XMP, true],
            'tiff' => ['meta-plain.tif', [...self::EXIF, ...self::IPTC, ...self::XMP, ...self::NOISE], self::KEPT_EXIF + self::KEPT_IPTC + self::KEPT_XMP, false],
            'dng' => ['meta.dng', [...self::EXIF, ...self::XMP, ...self::NOISE], self::KEPT_EXIF + self::KEPT_XMP, false],
            'heic' => ['meta.heic', [...self::EXIF, ...self::XMP, ...self::NOISE], self::KEPT_EXIF + self::KEPT_XMP, false],
            'mov' => ['meta.mov', ['-UserData:Copyright=(c) 2026 Jane Doe', '-UserData:Author=Jane Doe', '-UserData:Make=TestPhone'],
                ['UserData:Copyright' => '(c) 2026 Jane Doe', 'UserData:Author' => 'Jane Doe'], false],
        ];
    }

    /**
     * @dataProvider files
     */
    public function testCopyrightIsKeptAndTheRestRemoved(string $fixture, array $write, array $expected, bool $checkPixels): void
    {
        $path = $this->prepare($fixture, $write);
        $pixels = $checkPixels ? $this->pixels($path) : null;

        $result = (new MetadataCleanerService(new CleanOptions(keepCopyright: true, collectPayloads: true)))->cleanPath($path);
        $this->assertTrue($result->changed);

        $tags = $this->exiftoolTags($path);
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $tags[$key] ?? null, "$key must be kept");
        }
        foreach ($tags as $key => $value) {
            [$group, $tag] = explode(':', $key, 2);
            $this->assertStringStartsNotWith('GPS', $group, "$key must be removed");
            $this->assertStringStartsNotWith('ExifIFD', $group, "$key must be removed");
            $this->assertNotContains($tag, ['Make', 'Model', 'Software', 'City', 'CreatorTool', 'Comment', 'SerialNumber', 'LocationInformation'], "$key must be removed");
            if (str_starts_with($group, 'XMP') || $group === 'IPTC' || $group === 'IFD0') {
                $allowed = array_key_exists($key, $expected)
                    || in_array($key, ['IFD0:Orientation', 'IPTC:ApplicationRecordVersion', 'IPTC:CodedCharacterSet'], true)
                    || ($group === 'IFD0' && !in_array($fixture, ['meta-plain.jpg', 'meta.png', 'meta.webp', 'meta.heic'], true));
                $this->assertTrue($allowed, "$key must be removed");
            }
        }
        if ($pixels !== null) {
            $this->assertSame($pixels, $this->pixels($path), 'The image must not change.');
        }

        // The kept fields are not listed as removed in the log.
        $logged = array_keys((new FieldExtractor())->extract($result->removed));
        foreach (['EXIF:IFD0:Artist', 'EXIF:IFD0:Copyright', 'IPTC:CopyrightNotice', 'XMP:dc:rights', 'QuickTime:©cpy'] as $field) {
            $this->assertNotContains($field, $logged);
        }

        // A second run finds nothing left to remove.
        $again = (new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($path);
        $this->assertFalse($again->changed, 'A second run must not change the file.');
    }

    /**
     * @dataProvider files
     */
    public function testCopyrightIsRemovedWhenTheSettingIsOff(string $fixture, array $write, array $expected): void
    {
        $path = $this->prepare($fixture, $write);
        $copy = $this->copyFixture($fixture);
        copy($path, $copy);

        (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($path);
        (new MetadataCleanerService())->cleanPath($copy);

        $tags = $this->exiftoolTags($path);
        foreach (array_keys($expected) as $key) {
            $this->assertArrayNotHasKey($key, $tags, "$key must be removed");
        }
        $this->assertSame(file_get_contents($copy), file_get_contents($path), 'Off must work as the default options.');
    }

    public function testFileWithoutCopyrightIsCleanedAsBefore(): void
    {
        $this->requireExiftool();
        foreach (['meta-plain.jpg', 'meta.png', 'meta.webp', 'meta.gif', 'meta-plain.tif', 'meta.heic', 'meta.mp4'] as $fixture) {
            $on = $this->copyFixture($fixture);
            $off = $this->copyFixture($fixture);
            // Some fixtures carry an author: strip the copyright fields first.
            $strip = ['-XMP-dc:Creator=', '-XMP-dc:Rights=', '-IPTC:By-line=', '-IPTC:Credit=', '-IPTC:CopyrightNotice=', '-EXIF:Artist=', '-EXIF:Copyright=', '-PNG:Author=', '-PNG:Copyright='];
            $this->writeTags($strip, $on, $off);
            (new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($on);
            (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($off);
            $this->assertSame(file_get_contents($off), file_get_contents($on), $fixture);
        }
    }

    public function testBuiltBlocksAreStable(): void
    {
        $tiff = CopyrightKeeper::buildExif(6, [CopyrightKeeper::TAG_COPYRIGHT => "(c) Jane\x00", CopyrightKeeper::TAG_ARTIST => "Jane\x00"]);
        $this->assertSame([CopyrightKeeper::TAG_ARTIST => "Jane\x00", CopyrightKeeper::TAG_COPYRIGHT => "(c) Jane\x00"], CopyrightKeeper::exifTags($tiff));
        $this->assertSame(6, \humhub\modules\metadataCleaner\cleaners\TiffHeader::orientation($tiff));

        $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:GPSLatitude="45,1N">'
            . '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">(c) Jane</rdf:li></rdf:Alt></dc:rights><dc:title>Holiday</dc:title>'
            . '</rdf:Description></rdf:RDF></x:xmpmeta>';
        [$packet, $names] = CopyrightKeeper::buildXmp($xmp);
        $this->assertSame(['XMP:dc:rights'], $names);
        $this->assertStringNotContainsString('GPS', $packet);
        $this->assertStringNotContainsString('Holiday', $packet);
        $this->assertSame($packet, CopyrightKeeper::buildXmp($packet)[0]);
        $padded = CopyrightKeeper::buildXmp($xmp, 4096)[0];
        $this->assertSame(4096, strlen($padded));
        $this->assertSame($padded, CopyrightKeeper::buildXmp($padded, 4096)[0]);
        $this->assertNull(CopyrightKeeper::buildXmp($xmp, 100), 'A packet that does not fit is not built.');
        $this->assertNull(CopyrightKeeper::buildXmp('<!DOCTYPE x [<!ENTITY e "(c)">]><x:xmpmeta xmlns:x="adobe:ns:meta/"/>'));
    }

    /**
     * Where real tools write the copyright: ffmpeg and exiftool use the
     * iTunes items of udta/meta/ilst, Apple devices the "mdta" keys,
     * exiftool also an XMP box; photo editors write UTF-8 IPTC, little-endian
     * EXIF, extended XMP and PLUS/tiff XMP properties.
     */
    public static function realWorldFiles(): array
    {
        return [
            'mp4, exiftool items and XMP' => ['meta.mp4', ['-QuickTime:Copyright=(c) 2026 Jane Doe', '-QuickTime:Artist=Jane Doe', '-XMP-dc:Rights=All rights reserved', '-XMP-dc:Title=Holiday'],
                ['ItemList:Copyright' => '(c) 2026 Jane Doe', 'ItemList:Artist' => 'Jane Doe', 'XMP-dc:Rights' => 'All rights reserved'],
                ['Keys:Make', 'Keys:Model', 'Keys:Title', 'UserData:LocationInformation', 'XMP-dc:Title']],
            'mov, Apple keys' => ['meta.mov', ['-Keys:Copyright=(c) 2026 Jane Doe', '-Keys:Author=Jane Doe'],
                ['Keys:Copyright' => '(c) 2026 Jane Doe', 'Keys:Author' => 'Jane Doe'],
                ['Keys:Make', 'Keys:Model', 'Keys:Location', 'UserData:LocationInformation']],
            'mov, exiftool items, author and XMP_ atom' => ['meta.mov', ['-QuickTime:Copyright=(c) 2026 Jane Doe', '-QuickTime:Author=Jane Doe', '-XMP-dc:Rights=All rights reserved', '-XMP-iptcCore:CreatorWorkEmail=jane@example.com', '-XMP-exif:GPSLatitude=45.4'],
                ['ItemList:Copyright' => '(c) 2026 Jane Doe', 'ItemList:Author' => 'Jane Doe', 'XMP-dc:Rights' => 'All rights reserved'],
                ['XMP-iptcCore:CreatorWorkEmail', 'XMP-exif:GPSLatitude', 'Keys:Make', 'UserData:LocationInformation']],
            'm4a, iTunes items' => ['meta.m4a', ['-QuickTime:Copyright=(c) 2026 Jane Doe', '-QuickTime:Artist=Jane Doe'],
                ['ItemList:Copyright' => '(c) 2026 Jane Doe', 'ItemList:Artist' => 'Jane Doe', 'Keys:Artist' => 'Jane Doe'],
                ['Keys:Title', 'Keys:Comment', 'Keys:Location', 'Keys:DateTimeOriginal', 'UserData:LocationInformation']],
            'jpeg, UTF-8 IPTC, little-endian EXIF, PLUS and contact info' => ['meta-plain.jpg', [
                '-ExifByteOrder=Little-endian', '-charset', 'iptc=UTF8', '-IPTC:CodedCharacterSet=UTF8', '-EXIF:Copyright=© José Müller',
                '-IPTC:CopyrightNotice=© José Müller', '-XMP-plus:CopyrightOwnerName=José Müller', '-XMP-iptcCore:CreatorWorkEmail=jose@example.com',
                '-XMP-xmpMM:DocumentID=abc', '-XMP-tiff:Copyright=© José Müller'],
                ['IFD0:Copyright' => '© José Müller', 'IPTC:CopyrightNotice' => '© José Müller', 'IPTC:CodedCharacterSet' => 'UTF8',
                    'XMP-plus:CopyrightOwnerName' => 'José Müller', 'XMP-tiff:Copyright' => '© José Müller'],
                ['XMP-iptcCore:CreatorWorkEmail', 'XMP-xmpMM:DocumentID', 'IPTC:City', 'GPS:GPSLatitude']],
        ];
    }

    /**
     * @dataProvider realWorldFiles
     */
    public function testRealWorldCopyrightLocations(string $fixture, array $write, array $expected, array $gone): void
    {
        $path = $this->prepare($fixture, $write);
        $before = $this->exiftoolTags($path);
        foreach ([...array_keys($expected), ...$gone] as $key) {
            // Make sure the file holds what the test checks.
            $this->assertArrayHasKey($key, $before, "$key missing before cleaning");
        }

        $result = (new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($path);
        $this->assertTrue($result->changed);

        $tags = $this->exiftoolTags($path);
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $tags[$key] ?? null, "$key must be kept");
        }
        foreach ($gone as $key) {
            $this->assertArrayNotHasKey($key, $tags, "$key must be removed");
        }
        $this->assertFalse((new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($path)->changed);
        if (in_array(pathinfo($path, PATHINFO_EXTENSION), ['mp4', 'mov', 'm4a'], true)) {
            $this->requireTool('ffmpeg -version', 'ffmpeg');
            exec('ffmpeg -v error -i ' . escapeshellarg($path) . ' -f null - 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $this->assertSame([], $out, 'The cleaned file must still decode without errors.');
        }
    }

    public function testExtendedXmpAndPngTextChunks(): void
    {
        $jpeg = $this->prepare('plain.jpg', ['-EXIF:Copyright=(c)', '-XMP-dc:Rights=R', '-XMP-dc:Description=' . str_repeat('x', 100000)]);
        $this->assertArrayHasKey('XMP-xmpNote:HasExtendedXMP', $this->exiftoolTags($jpeg));
        (new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($jpeg);
        $tags = $this->exiftoolTags($jpeg);
        $this->assertSame('(c)', $tags['IFD0:Copyright'] ?? null, 'A value of 4 bytes is stored inline.');
        $this->assertSame('R', $tags['XMP-dc:Rights'] ?? null);
        $this->assertArrayNotHasKey('XMP-dc:Description', $tags);
        $this->assertArrayNotHasKey('XMP-xmpNote:HasExtendedXMP', $tags);

        $png = $this->prepare('plain.png', ['-PNG:Copyright-it=Diritti riservati', '-PNG:Author=Jane', '-PNG:Title=Holiday']);
        (new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($png);
        $tags = $this->exiftoolTags($png);
        $this->assertSame('Diritti riservati', $tags['PNG:Copyright-it'] ?? null);
        $this->assertSame('Jane', $tags['PNG:Author'] ?? null);
        $this->assertArrayNotHasKey('PNG:Title', $tags);
    }

    public function testHostileValuesAreDroppedNotKept(): void
    {
        // A copyright value larger than the limit, and an XMP packet with entities.
        $huge = str_repeat('A', 70000);
        $tiff = "MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnNN', CopyrightKeeper::TAG_COPYRIGHT, 2, strlen($huge) + 1, 26) . pack('N', 0) . $huge . "\x00";
        $this->assertSame([], CopyrightKeeper::exifTags($tiff));
        $this->assertSame([], CopyrightKeeper::exifTags("MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnNN', CopyrightKeeper::TAG_COPYRIGHT, 2, 50, 9999) . pack('N', 0)), 'Offset outside the block.');
        $bomb = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]>'
            . '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:rights>&b;</dc:rights></rdf:Description></rdf:RDF></x:xmpmeta>';
        $this->assertNull(CopyrightKeeper::buildXmp($bomb));
        $this->assertNull(CopyrightKeeper::buildXmp('<x:xmpmeta xmlns:x="adobe:ns:meta/"><broken'));
        $this->assertNull(CopyrightKeeper::buildXmp('not xml at all'));
        // Truncated IPTC: nothing kept, no error.
        $this->assertSame([], CopyrightKeeper::iptcDatasets("\x1C\x02\x74\x00\xFFshort")['datasets']);
    }

    /**
     * A file cleaned once, to which an editor then adds a second EXIF and
     * XMP block instead of changing the first: the copyright of both is
     * merged into one block of each type.
     */
    public function testSecondBlockAddedAfterCleaningIsMerged(): void
    {
        $this->requireExiftool();
        $service = new MetadataCleanerService(new CleanOptions(keepCopyright: true));
        $path = $this->prepare('meta-plain.jpg', ['-EXIF:Artist=Jane Doe']);
        $service->cleanPath($path);

        // Copy the APP1 segments of another file, written by exiftool, after the first ones.
        $other = $this->prepare('plain.jpg', ['-EXIF:Copyright=(c) Later', '-EXIF:Make=X', '-XMP-dc:Rights=Later rights', '-XMP-xmp:CreatorTool=Editor']);
        $data = file_get_contents($path);
        $insert = '';
        foreach ($this->segments(file_get_contents($other)) as $segment) {
            if ($segment[1] === "\xE1") {
                $insert .= $segment;
            }
        }
        $firstScanTable = strpos($data, "\xFF\xDB");
        file_put_contents($path, substr($data, 0, $firstScanTable) . $insert . substr($data, $firstScanTable));

        $this->assertTrue($service->cleanPath($path)->changed);
        $tags = $this->exiftoolTags($path);
        $this->assertSame('Jane Doe', $tags['IFD0:Artist'] ?? null);
        $this->assertSame('(c) Later', $tags['IFD0:Copyright'] ?? null);
        $this->assertSame('Mario Rossi', $tags['XMP-dc:Creator'] ?? null);
        $this->assertSame('Later rights', $tags['XMP-dc:Rights'] ?? null);
        $this->assertArrayNotHasKey('IFD0:Make', $tags);
        $this->assertArrayNotHasKey('XMP-xmp:CreatorTool', $tags);

        $app1 = array_filter($this->segments(file_get_contents($path)), static fn($s) => $s[1] === "\xE1");
        $this->assertCount(1, array_filter($app1, static fn($s) => substr($s, 4, 6) === "Exif\x00\x00"), 'One EXIF block.');
        $this->assertCount(1, array_filter($app1, static fn($s) => str_starts_with(substr($s, 4), 'http://ns.adobe.com/xap/1.0/')), 'One XMP block.');
        $this->assertFalse($service->cleanPath($path)->changed);
    }

    public function testSeveralBlocksAreMergedInPngAndWebp(): void
    {
        $this->requireExiftool();
        $service = new MetadataCleanerService(new CleanOptions(keepCopyright: true));
        foreach (['meta.png' => 'eXIf', 'meta.webp' => 'EXIF'] as $fixture => $exifChunk) {
            $path = $this->prepare($fixture, ['-EXIF:Artist=Jane Doe', '-XMP-dc:Rights=First']);
            $service->cleanPath($path);
            $data = file_get_contents($path);
            // Add a second EXIF chunk written by hand, with another copyright.
            $tiff = \humhub\modules\metadataCleaner\cleaners\CopyrightKeeper::buildExif(null, [CopyrightKeeper::TAG_COPYRIGHT => "(c) Second\x00"]);
            if ($exifChunk === 'eXIf') {
                $chunk = \humhub\modules\metadataCleaner\cleaners\PngCleaner::chunk('eXIf', $tiff);
                $data = substr($data, 0, 33) . $chunk . substr($data, 33);
            } else {
                $chunk = 'EXIF' . pack('V', strlen($tiff)) . $tiff . (strlen($tiff) % 2 ? "\x00" : '');
                $data .= $chunk;
                $data = substr_replace($data, pack('V', strlen($data) - 8), 4, 4);
            }
            file_put_contents($path, $data);

            $this->assertTrue($service->cleanPath($path)->changed, $fixture);
            $tags = $this->exiftoolTags($path);
            $this->assertSame('Jane Doe', $tags['IFD0:Artist'] ?? null, $fixture);
            $this->assertSame('(c) Second', $tags['IFD0:Copyright'] ?? null, $fixture);
            $this->assertSame('First', $tags['XMP-dc:Rights'] ?? null, $fixture);
            $this->assertSame(1, substr_count(file_get_contents($path), $exifChunk), $fixture . ': one EXIF chunk');
            $this->assertFalse($service->cleanPath($path)->changed, $fixture);
        }
    }

    /**
     * When blocks are merged, each removed block lists in the log only the
     * kept fields it held itself; IPTC text in another character set than
     * the merged block is not mixed in.
     */
    public function testMergeLogsOwnFieldsAndKeepsOneIptcCharset(): void
    {
        $collector = new CopyrightCollector(false);
        $collector->addExif(CopyrightKeeper::buildExif(null, [CopyrightKeeper::TAG_ARTIST => "Jane\x00"]), 'a', 0, 0);
        $collector->addExif(CopyrightKeeper::buildExif(null, [CopyrightKeeper::TAG_COPYRIGHT => "(c) Jane\x00"]), 'b', 1, 1);
        $collector->addExif(TiffHeader::buildOrientationOnly(1), 'c', 2, 2);
        $removed = [new MetadataBlock(MetadataBlock::TYPE_EXIF, 'APP1', 1), new MetadataBlock(MetadataBlock::TYPE_EXIF, 'APP1', 1), new MetadataBlock(MetadataBlock::TYPE_EXIF, 'APP1', 1)];
        $out = ['', '', ''];
        $this->assertNotNull($collector->settle(CopyrightCollector::EXIF, $collector->exif(), $out, $removed, $collector->fieldNames(CopyrightCollector::EXIF)));
        $this->assertSame(['EXIF:IFD0:Artist'], $removed[0]->keptFields);
        $this->assertSame(['EXIF:IFD0:Copyright'], $removed[1]->keptFields);
        $this->assertSame([], $removed[2]->keptFields);

        $dataset = static fn(int $record, int $number, string $value) => "\x1C" . chr($record) . chr($number) . pack('n', strlen($value)) . $value;
        $collector = new CopyrightCollector(false);
        $collector->addIptc($dataset(1, 90, "\x1B%G") . $dataset(2, 80, 'Jos\xC3\xA9'), 'a', 0, 0);
        $collector->addIptc($dataset(2, 116, '(c) Jos\xE9'), 'b', 1, 1);
        $collector->addIptc($dataset(1, 90, "\x1B%G") . $dataset(2, 110, 'Agenzia'), 'c', 2, 2);
        $this->assertSame([[80, $dataset(2, 80, 'Jos\xC3\xA9')], [110, $dataset(2, 110, 'Agenzia')]], $collector->iptc()['datasets']);
        $this->assertSame($dataset(1, 90, "\x1B%G"), $collector->iptc()['charset']);
        $this->assertSame([['IPTC:By-line'], [], ['IPTC:Credit']], array_column($collector->sources(CopyrightCollector::IPTC), 'fields'));
    }

    /**
     * Audio files: the artist, album artist, copyright and lyricist (MP3)
     * or artist, copyright and licence (FLAC, Ogg Vorbis, Opus) are kept,
     * everything else is removed, the sound is unchanged, and with the
     * setting off the file is cleaned as before.
     */
    public function testAudioCopyrightIsKept(): void
    {
        $this->requireExiftool();
        $this->requireTool('ffmpeg -version', 'ffmpeg');
        $cases = [
            'meta.mp3' => [['-id3v2_version', '3', '-metadata', 'copyright=© 2026 Kevin MacLeod', '-metadata', 'album_artist=Incompetech'],
                ['ID3v2_4:Artist' => 'Mario Rossi', 'ID3v2_4:Band' => 'Incompetech', 'ID3v2_4:Copyright' => '© 2026 Kevin MacLeod']],
            'meta.flac' => [['-metadata', 'copyright=CC BY 4.0', '-metadata', 'LICENSE=https://creativecommons.org/licenses/by/4.0/'],
                ['Vorbis:Artist' => 'Mario Rossi', 'Vorbis:Copyright' => 'CC BY 4.0', 'Vorbis:License' => 'https://creativecommons.org/licenses/by/4.0/']],
            'meta.ogg' => [['-metadata', 'copyright=CC BY 4.0'], ['Vorbis:Artist' => 'Mario Rossi', 'Vorbis:Copyright' => 'CC BY 4.0']],
            'meta.opus' => [['-metadata', 'copyright=CC BY 4.0'], ['Vorbis:Artist' => 'Mario Rossi', 'Vorbis:Copyright' => 'CC BY 4.0']],
        ];
        $keep = new MetadataCleanerService(new CleanOptions(keepCopyright: true));
        foreach ($cases as $fixture => [$args, $expected]) {
            $path = $this->copyFixture($fixture);
            $tagged = $path . '.tagged.' . pathinfo($fixture, PATHINFO_EXTENSION);
            $this->registerTmp($tagged);
            exec('ffmpeg -nostdin -v error -y -i ' . escapeshellarg($path) . ' -map 0 -c copy ' . implode(' ', array_map('escapeshellarg', $args))
                . ' ' . escapeshellarg($tagged) . ' 2>' . self::nullDevice(), $out, $code);
            $this->assertSame(0, $code, "ffmpeg could not tag $fixture");
            $before = $this->exiftoolTags($tagged);
            foreach ($expected as $value) {
                $this->assertContains($value, $before, "$fixture: $value missing before cleaning");
            }
            $off = $tagged . '.off';
            $default = $tagged . '.default';
            copy($tagged, $off);
            copy($tagged, $default);
            $this->registerTmp($off);
            $this->registerTmp($default);
            $sound = $this->decodedAudio($tagged);

            $this->assertTrue($keep->cleanPath($tagged)->changed, $fixture);
            $tags = $this->exiftoolTags($tagged);
            foreach ($expected as $key => $value) {
                $this->assertSame($value, $tags[$key] ?? null, "$fixture: $key must be kept");
            }
            foreach (array_keys($tags) as $key) {
                $this->assertDoesNotMatchRegularExpression('/:(Title|Comment|Year|Date|Album|Genre|EncoderSettings|UserDefinedText)$/', $key, "$fixture: $key must be removed");
            }
            $this->assertSame($sound, $this->decodedAudio($tagged), "$fixture: the sound must not change");
            $this->assertFalse($keep->cleanPath($tagged)->changed, "$fixture: a second run changes nothing");

            (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($off);
            (new MetadataCleanerService())->cleanPath($default);
            $this->assertSame(file_get_contents($default), file_get_contents($off), "$fixture: setting off works as before");
            foreach ($expected as $value) {
                $this->assertNotContains($value, $this->exiftoolTags($off), "$fixture: removed with the setting off");
            }
        }
    }

    public function testId3FramesAreReadSafely(): void
    {
        $frame = static fn(string $id, string $body) => $id . pack('N', strlen($body)) . "\x00\x00" . $body;
        $tag = static fn(int $version, int $flags, string $frames) => 'ID3' . chr($version) . "\x00" . chr($flags) . "\x00\x00" . chr(strlen($frames) >> 7) . chr(strlen($frames) & 0x7F) . $frames;

        // ID3v2.3: Latin-1, UTF-16 with BOM, several values; other frames are ignored.
        $frames = CopyrightKeeper::id3Frames($tag(3, 0, $frame('TIT2', "\x00Secret") . $frame('TPE1', "\x00Jos\xE9\x00Ana")
            . $frame('TCOP', "\x01\xFF\xFE" . mb_convert_encoding('© Jane', 'UTF-16LE', 'UTF-8') . "\x00\x00")));
        $this->assertSame(['TPE1' => ['José', 'Ana'], 'TCOP' => ['© Jane']], $frames);
        $built = CopyrightKeeper::buildId3($frames);
        $this->assertSame($frames, CopyrightKeeper::id3Frames($built), 'The built tag reads back the same.');
        $this->assertSame(['ID3:TPE1', 'ID3:TCOP'], CopyrightKeeper::id3FieldNames($frames));

        // ID3v2.2 names are mapped.
        $v22 = 'ID3' . "\x02\x00\x00\x00\x00\x00\x0B" . 'TP1' . "\x00\x00\x05" . "\x00Jane";
        $this->assertSame(['TPE1' => ['Jane']], CopyrightKeeper::id3Frames($v22));

        // Binary data, oversized values, unsynchronised tags and compressed frames are not kept.
        $this->assertSame([], CopyrightKeeper::id3Frames($tag(3, 0, $frame('TCOP', "\x03\x01\x02binary\xFF"))));
        $this->assertSame([], CopyrightKeeper::id3Frames($tag(3, 0, $frame('TCOP', "\x03" . str_repeat('A', CopyrightKeeper::MAX_VALUE_BYTES + 1)))));
        $this->assertSame([], CopyrightKeeper::id3Frames($tag(3, 0x80, $frame('TCOP', "\x03(c) Jane"))));
        $this->assertSame([], CopyrightKeeper::id3Frames($tag(3, 0, 'TCOP' . pack('N', 9) . "\x00\x80" . "\x03(c) Jane")));
        $this->assertSame([], CopyrightKeeper::id3Frames("ID3\x03\x00\x00\x7F\x7F\x7F\x7FTCOP"));

        // Vorbis comments: only the kept fields, plain text.
        $vorbis = CopyrightKeeper::buildVorbis('vendor', [['TITLE', 'Secret'], ['artist', 'Jane'], ['COPYRIGHT', "\x01\x02"], ['LICENSE', 'CC BY']]);
        $this->assertSame([['ARTIST', 'Jane'], ['LICENSE', 'CC BY']], CopyrightKeeper::vorbisFields($vorbis, 0));
    }

    /**
     * A FLAC comment block too small to leave room for a padding header
     * after the kept fields is removed as before.
     */
    public function testFlacCommentWithoutRoomIsRemovedAsBefore(): void
    {
        $data = file_get_contents($this->fixture('plain.flac'));
        $streamInfo = substr($data, 4, 38);
        $comment = CopyrightKeeper::buildVorbis('ab', [['ARTIST', 'Jane']]);
        $file = 'fLaC' . chr(0x00) . substr($streamInfo, 1) . chr(0x84) . substr(pack('N', strlen($comment)), 1) . $comment;
        // Re-attach the audio frames after the original metadata blocks.
        $p = 4;
        do {
            $last = ord($data[$p]) & 0x80;
            $p += 4 + unpack('N', "\x00" . substr($data, $p + 1, 3))[1];
        } while (!$last);
        $file .= substr($data, $p);
        $path = $this->copyFixture('plain.flac');
        file_put_contents($path, $file);

        $result = (new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($path);
        $this->assertTrue($result->changed);
        $this->assertStringNotContainsString('ARTIST=Jane', file_get_contents($path));
    }

    private function decodedAudio(string $path): string
    {
        exec('ffmpeg -nostdin -v error -i ' . escapeshellarg($path) . ' -map 0:a -f md5 - 2>' . self::nullDevice(), $out);

        return implode("\n", $out);
    }

    /**
     * @return string[] the marker segments of a JPEG file before the image data
     */
    private function segments(string $data): array
    {
        $segments = [];
        $pos = 2;
        while ($data[$pos] === "\xFF" && $data[$pos + 1] !== "\xDA") {
            $length = unpack('n', $data, $pos + 2)[1];
            $segments[] = substr($data, $pos, 2 + $length);
            $pos += 2 + $length;
        }

        return $segments;
    }

    /**
     * Only plain text survives in the kept fields: binary data, oversized
     * values and foreign XML hidden inside them are removed.
     */
    public function testHiddenDataInKeptFieldsIsRemoved(): void
    {
        // EXIF: binary or oversized values are not kept; two NUL-separated parts are.
        $exif = static fn(string $value) => CopyrightKeeper::exifTags(CopyrightKeeper::buildExif(null, [CopyrightKeeper::TAG_COPYRIGHT => $value]) ?? '');
        $this->assertSame([], $exif("\x01\x02binary\xFF\x00"));
        $this->assertSame([], $exif(str_repeat('A', CopyrightKeeper::MAX_VALUE_BYTES + 1) . "\x00"));
        $this->assertSame([CopyrightKeeper::TAG_COPYRIGHT => "Jane\x00Editor\x00"], $exif("Jane\x00Editor\x00"));
        $this->assertSame([CopyrightKeeper::TAG_COPYRIGHT => "Fot\xF3grafo\x00"], $exif("Fot\xF3grafo\x00"), 'Latin-1 text is accepted.');

        // IPTC: a binary dataset is not kept.
        $this->assertSame([], CopyrightKeeper::iptcDatasets("\x1C\x02\x74\x00\x04\x00\x01\x02\x03")['datasets']);

        // XMP: foreign elements, comments and attributes inside a kept property are not copied.
        $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:plus="http://ns.useplus.org/ldf/xmp/1.0/" xmlns:g="urn:hidden">'
            . '<dc:creator><rdf:Seq><rdf:li>Jane<g:lat>45.1</g:lat></rdf:li></rdf:Seq></dc:creator>'
            . '<dc:rights g:secret="x"><rdf:Alt><!-- hidden --><rdf:li xml:lang="x-default" g:more="y">(c) Jane</rdf:li><g:extra>data</g:extra></rdf:Alt></dc:rights>'
            . '<plus:Licensor><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:LicensorEmail>a@b.c</plus:LicensorEmail></rdf:li></rdf:Seq></plus:Licensor>'
            . '<plus:CopyrightOwner><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:CopyrightOwnerName>Jane</plus:CopyrightOwnerName><g:x>1</g:x></rdf:li></rdf:Seq></plus:CopyrightOwner>'
            . '</rdf:Description></rdf:RDF></x:xmpmeta>';
        [$packet, $names] = CopyrightKeeper::buildXmp($xmp);
        $this->assertSame(['XMP:dc:rights', 'XMP:plus:CopyrightOwner'], $names);
        foreach (['urn:hidden', '45.1', 'hidden', 'secret', 'data', 'a@b.c', 'Licensor'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $packet);
        }
        $this->assertStringContainsString('<rdf:li xml:lang="x-default">(c) Jane</rdf:li>', $packet);
        $this->assertStringContainsString('<plus:CopyrightOwnerName>Jane</plus:CopyrightOwnerName>', $packet);
        $this->assertSame($packet, CopyrightKeeper::buildXmp($packet)[0]);

        // XMP: the same prefix bound to two namespaces in two descriptions still gives correct XML.
        $clash = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description xmlns:a="http://purl.org/dc/elements/1.1/" a:rights="R"/>'
            . '<rdf:Description xmlns:a="http://ns.adobe.com/xap/1.0/rights/" a:Marked="True"><a:Owner>O</a:Owner></rdf:Description>'
            . '</rdf:RDF></x:xmpmeta>';
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML(substr(CopyrightKeeper::buildXmp($clash)[0], 54, -19)));
        $description = $doc->getElementsByTagNameNS('http://www.w3.org/1999/02/22-rdf-syntax-ns#', 'Description')->item(0);
        $this->assertSame('R', $description->getAttributeNS('http://purl.org/dc/elements/1.1/', 'rights'));
        $this->assertSame('True', $description->getAttributeNS('http://ns.adobe.com/xap/1.0/rights/', 'Marked'));
        $this->assertSame('O', $doc->getElementsByTagNameNS('http://ns.adobe.com/xap/1.0/rights/', 'Owner')->item(0)->textContent);
    }

    public function testHiddenDataInPngTextChunksIsRemoved(): void
    {
        $png = file_get_contents($this->fixture('plain.png'));
        $chunk = static fn(string $type, string $body) => \humhub\modules\metadataCleaner\cleaners\PngCleaner::chunk($type, $body);
        $with = static fn(string ...$chunks) => substr($png, 0, 33) . implode('', $chunks) . substr($png, 33);
        $cleaner = new \humhub\modules\metadataCleaner\cleaners\PngCleaner();
        $options = new CleanOptions(keepCopyright: true);

        // Compressed text is rewritten as plain text; compressed binary data and oversized text are removed.
        [$out] = $cleaner->cleanBytes($with(
            $chunk('zTXt', "Copyright\x00\x00" . zlib_encode('(c) Jane', ZLIB_ENCODING_DEFLATE)),
            $chunk('zTXt', "Author\x00\x00" . zlib_encode(random_bytes(3000), ZLIB_ENCODING_DEFLATE)),
            $chunk('tEXt', "Copyright\x00" . str_repeat('A', CopyrightKeeper::MAX_VALUE_BYTES + 1)),
            $chunk('iTXt', "Author\x00\x01\x00it\x00Autore\x00" . zlib_encode('Giovanna', ZLIB_ENCODING_DEFLATE)),
        ), $options);
        $this->assertStringContainsString($chunk('tEXt', "Copyright\x00(c) Jane"), $out);
        $this->assertStringContainsString($chunk('iTXt', "Author\x00\x00\x00it\x00Autore\x00Giovanna"), $out);
        $this->assertStringNotContainsString('zTXt', $out);
        $this->assertStringNotContainsString(str_repeat('A', 100), $out);
        $this->assertSame([$out, []], $cleaner->cleanBytes($out, $options), 'A second run changes nothing.');
    }

    public function testHiddenDataInVideoAtomsIsRemoved(): void
    {
        $cleaner = new \humhub\modules\metadataCleaner\cleaners\VideoCleaner();
        $atom = new \ReflectionMethod($cleaner, 'isTextAtom');
        $item = new \ReflectionMethod($cleaner, 'isTextItem');

        $this->assertTrue($atom->invoke($cleaner, "\xA9cpy", pack('nn', 8, 0) . '(c) Jane'));
        $this->assertFalse($atom->invoke($cleaner, "\xA9cpy", pack('nn', 6, 0) . "\x00\x01\x02\xFF\xFE\x03"));
        $this->assertFalse($atom->invoke($cleaner, "\xA9cpy", pack('nn', 8, 0) . '(c) Jane' . 'trailing data'));
        $this->assertTrue($atom->invoke($cleaner, 'cprt', "\x00\x00\x00\x00\x15\xC7(c) Jane\x00"));
        $this->assertTrue($atom->invoke($cleaner, 'cprt', "\x00\x00\x00\x00\x15\xC7\xFE\xFF" . mb_convert_encoding('(c) Jane', 'UTF-16BE') . "\x00\x00"));
        $this->assertFalse($atom->invoke($cleaner, 'cprt', "\x00\x00\x00\x00\x15\xC7(c) Jane\x00hidden\x00"));

        $data = static fn(int $type, string $value) => pack('N', 16 + strlen($value)) . 'data' . pack('NN', $type, 0) . $value;
        $ilstItem = static fn(string ...$children) => pack('N', 8 + strlen(implode('', $children))) . 'cprt' . implode('', $children);
        $check = static fn(string $raw) => $item->invoke($cleaner, $raw, ['start' => 0, 'size' => strlen($raw), 'header' => 8]);
        $this->assertTrue($check($ilstItem($data(1, '(c) Jane'))));
        $this->assertFalse($check($ilstItem($data(13, "\xFF\xD8 picture"))), 'Not UTF-8 text.');
        $this->assertFalse($check($ilstItem($data(1, '(c) Jane'), $data(1, 'second value'))), 'Only one value.');
        $this->assertFalse($check($ilstItem($data(1, "\x00\x01binary"))));
    }

    private function prepare(string $fixture, array $write): string
    {
        $this->requireExiftool();
        $path = $this->copyFixture($fixture);
        $this->assertSame(0, $this->writeTags($write, $path), 'exiftool could not prepare the fixture.');

        return $path;
    }
}
