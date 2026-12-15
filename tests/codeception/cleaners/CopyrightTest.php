<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\CopyrightKeeper;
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
            $strip = '-XMP-dc:Creator= -XMP-dc:Rights= -IPTC:By-line= -IPTC:Credit= -IPTC:CopyrightNotice= -EXIF:Artist= -EXIF:Copyright= -PNG:Author= -PNG:Copyright= ';
            exec('exiftool -q -m -overwrite_original ' . $strip . escapeshellarg($on) . ' ' . escapeshellarg($off) . ' 2>' . self::nullDevice());
            (new MetadataCleanerService(new CleanOptions(keepCopyright: true)))->cleanPath($on);
            (new MetadataCleanerService(new CleanOptions(keepCopyright: false)))->cleanPath($off);
            $this->assertSame(file_get_contents($off), file_get_contents($on), $fixture);
        }
    }

    public function testBuiltBlocksAreStable(): void
    {
        $tiff = CopyrightKeeper::buildExif(6, [CopyrightKeeper::TAG_COPYRIGHT => "(c) Jane\x00", CopyrightKeeper::TAG_ARTIST => "Jane\x00"]);
        $this->assertSame([CopyrightKeeper::TAG_ARTIST => "Jane\x00", CopyrightKeeper::TAG_COPYRIGHT => "(c) Jane\x00"], CopyrightKeeper::exifTags($tiff));
        $this->assertTrue(CopyrightKeeper::isOwnExif($tiff, true));
        $this->assertFalse(CopyrightKeeper::isOwnExif($tiff, false));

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

    private function prepare(string $fixture, array $write): string
    {
        $this->requireExiftool();
        $path = $this->copyFixture($fixture);
        $args = implode(' ', array_map('escapeshellarg', $write));
        exec('exiftool -q -m -overwrite_original ' . $args . ' ' . escapeshellarg($path) . ' 2>' . self::nullDevice(), $out, $code);
        $this->assertSame(0, $code, 'exiftool could not prepare the fixture.');

        return $path;
    }
}
