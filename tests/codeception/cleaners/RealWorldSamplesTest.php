<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\CleanResult;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * Files from real phones, cameras, drones and editors, with their metadata
 * untouched: GPS, serial numbers, maker notes, Apple and Samsung data,
 * IPTC, XMP, ID3, QuickTime keys. The fixtures of the other tests are made
 * with exiftool and ffmpeg; these show what users actually upload.
 *
 * The files are listed in _data/real-world/manifest.json and are not part
 * of the repository. Download them once with
 *
 *   php tests/bin/fetch-real-samples.php
 *
 * (the script is in the GitHub repository, not in the Marketplace package).
 * Without them the tests are skipped. exiftool checks the metadata;
 * ImageMagick and ffmpeg check that the content is unchanged.
 */
class RealWorldSamplesTest extends CleanerTestCase
{
    /** Groups exiftool may still show after cleaning: the file structure. */
    private const ALLOWED_GROUPS = '/^(QuickTime|Track\d+|Meta|JFIF|ICC-header\d*|ICC_Profile\d*|ICC-(view|meas|chrm)\d*|Adobe|PNG|GIF|RIFF|MPEG|Jpeg2000|IFD0|SubIFD\d*)$/';

    /** Tags that tell where, when, with what or by whom a file was made. */
    private const PRIVATE_TAGS = '/^(GPS\w*|\w*Location\w*|Make|Model|\w*SerialNumber|\w*Owner\w*|Artist|Author|Creator\w*|By-line\w*|Credit|Copyright\w*|Rights|UsageTerms|Software|HostComputer|ImageUniqueID|DateTime\w*|CreateDate|ModifyDate|DateCreated|ContentIdentifier|City|Country\w*|Province-State|Sub-location|State|Keywords|Description|ImageDescription|Title|ObjectName|Caption-Abstract|Comment|UserComment|Lens\w*|AndroidModel|AndroidMake|Encoder|DocumentName|TimeStamp|MCCData)$/';

    /**
     * Tags matching PRIVATE_TAGS that may stay, as "Group:Tag" patterns:
     * - the ICC colour profile names who made the profile, not the photo;
     * - the LAME tag and the copyright bit of MP3 files are part of the
     *   audio frames;
     * - the creation and modification times in the QuickTime movie, track
     *   and media headers (mvhd, tkhd, mdhd) are kept: the MP4 cleaner
     *   removes udta, meta and XMP only (see the MANUAL).
     */
    private const ALLOWED_TAGS = '/^(ICC-header\d*:(DeviceManufacturer|ProfileCreator|PrimaryPlatform|ProfileCMMType|ProfileDateTime)|ICC_Profile\d*:ProfileCopyright|MPEG:(Encoder|CopyrightFlag)|(QuickTime|Track\d+):(CreateDate|ModifyDate|TrackCreateDate|TrackModifyDate|MediaCreateDate|MediaModifyDate)|IFD0:UniqueCameraModel)$/';

    /** The copyright information kept with keepCopyright (see CopyrightKeeper). */
    private const COPYRIGHT_TAGS = '/^(Artist|Copyright|CopyrightNotice|By-line|Credit|Creator|Rights|UsageTerms|WebStatement|Marked|Owner|Certificate|CopyrightOwner\w*|ImageCreator\w*|Author)$/';

    /** Samples that are recognised but stored unchanged, as documented. */
    private const NOT_CLEANED = ['psd'];

    /** Types whose copyright information is kept (see the MANUAL); in
     *  the others (MP3, JPEG 2000) it is removed like the rest. */
    private const COPYRIGHT_KEPT = ['jpg', 'heic', 'hif', 'avif', 'webp', 'png', 'gif', 'tif', 'dng', 'mov', 'mp4', '3gp', 'm4a'];

    private const IMAGE = ['jpg', 'heic', 'hif', 'avif', 'webp', 'png', 'gif', 'tif', 'dng', 'jp2'];
    private const AV = ['mov', 'mp4', '3gp', 'm4a', 'mp3'];

    public static function samples(): array
    {
        $manifest = json_decode((string)file_get_contents(self::manifestPath()), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($manifest['files'] as $file) {
            $cases[$file['name']] = [$file['name'], $file['path']];
        }

        return $cases;
    }

    /**
     * @dataProvider samples
     */
    public function testPrivateMetadataIsRemoved(string $name, string $origin): void
    {
        $this->requireExiftool();
        $path = $this->copySample($name);
        $before = file_get_contents($path);

        $result = $this->clean($path, false);

        if ($this->isNotCleaned($name)) {
            $this->assertNull($result->format, "$origin is documented as stored unchanged");
            $this->assertSame($before, file_get_contents($path));
            return;
        }
        $this->assertNotNull($result->format, "$origin was not handled");
        $this->assertSame([], $this->leftovers($this->exiftoolTags($path), false), "Metadata left in $origin");
    }

    /**
     * With the copyright information kept, the author and copyright fields
     * are the same as before, and nothing else is left.
     *
     * @dataProvider samples
     */
    public function testOnlyTheCopyrightInformationIsKept(string $name, string $origin): void
    {
        $this->requireExiftool();
        if ($this->isNotCleaned($name)) {
            $this->markTestSkipped('Not cleaned.');
        }
        $path = $this->copySample($name);
        $copyrightBefore = $this->copyrightValues($this->exiftoolTags($path));

        $this->clean($path, true);

        $after = $this->exiftoolTags($path);
        $this->assertSame([], $this->leftovers($after, true), "Metadata left in $origin");
        $copyrightAfter = $this->copyrightValues($after);
        foreach ($copyrightAfter as $value) {
            $this->assertContains($value, $copyrightBefore, "$origin: copyright value that was not in the original");
        }
        if (!in_array(pathinfo($name, PATHINFO_EXTENSION), self::COPYRIGHT_KEPT, true)) {
            $this->assertSame([], $copyrightAfter, "$origin: copyright is not kept in this type");
            return;
        }
        foreach ($copyrightBefore as $value) {
            $this->assertContains($value, $copyrightAfter, "$origin: copyright value lost");
        }
    }

    /**
     * The picture, the video and the sound are exactly the same.
     *
     * @dataProvider samples
     */
    public function testContentIsUnchanged(string $name, string $origin): void
    {
        if ($this->isNotCleaned($name)) {
            $this->markTestSkipped('Not cleaned.');
        }
        $path = $this->copySample($name);
        $before = $this->content($path);

        $this->assertNotNull($this->clean($path, false)->format);
        clearstatcache(true, $path);

        $this->assertSame($before, $this->content($path), "$origin: content changed");
    }

    /**
     * A cleaned file has nothing left to remove: cleaning it again changes
     * nothing.
     *
     * @dataProvider samples
     */
    public function testCleaningTwiceChangesNothing(string $name, string $origin): void
    {
        if ($this->isNotCleaned($name)) {
            $this->markTestSkipped('Not cleaned.');
        }
        $path = $this->copySample($name);
        $this->clean($path, false);
        $once = file_get_contents($path);

        $again = $this->clean($path, false);

        $this->assertFalse($again->changed, "$origin changed on the second run");
        $this->assertSame($once, file_get_contents($path));
    }

    private static function manifestPath(): string
    {
        return codecept_data_dir('real-world/manifest.json');
    }

    private function copySample(string $name): string
    {
        $source = codecept_data_dir('real-world/files/' . $name);
        if (!is_file($source)) {
            $this->markTestSkipped('Real-world samples not downloaded: run php tests/bin/fetch-real-samples.php (in the GitHub repository)');
        }
        $path = tempnam(sys_get_temp_dir(), 'mdcr');
        $this->registerTmp($path);
        $path .= '.' . pathinfo($name, PATHINFO_EXTENSION);
        copy($source, $path);
        $this->registerTmp($path);

        return $path;
    }

    private function clean(string $path, bool $keepCopyright): CleanResult
    {
        return (new MetadataCleanerService(new CleanOptions(keepCopyright: $keepCopyright)))->cleanPath($path);
    }

    private function isNotCleaned(string $name): bool
    {
        return in_array(pathinfo($name, PATHINFO_EXTENSION), self::NOT_CLEANED, true);
    }

    /**
     * Tags that should not be there any more, as "Group:Tag" => value.
     *
     * @param array<string, mixed> $tags
     * @return array<string, mixed>
     */
    private function leftovers(array $tags, bool $copyrightKept): array
    {
        $left = [];
        foreach ($tags as $key => $value) {
            [$group, $tag] = explode(':', $key, 2) + [1 => ''];
            if ($copyrightKept && preg_match(self::COPYRIGHT_TAGS, $tag)) {
                continue;
            }
            if ($copyrightKept && $this->isCopyrightWrapper($group, $tag)) {
                continue;
            }
            if (!preg_match(self::ALLOWED_GROUPS, $group)
                || (preg_match(self::PRIVATE_TAGS, $tag) && !preg_match(self::ALLOWED_TAGS, $key))) {
                $left[$key] = $value;
            }
        }

        return $left;
    }

    /**
     * The tags of the minimal blocks that hold the kept copyright
     * information: XMP packet and IPTC record headers, EXIF version.
     */
    private function isCopyrightWrapper(string $group, string $tag): bool
    {
        return ($group === 'XMP-x' && $tag === 'XMPToolkit')
            || ($group === 'IPTC' && in_array($tag, ['ApplicationRecordVersion', 'CodedCharacterSet', 'EnvelopeRecordVersion'], true))
            || ($group === 'Photoshop' && $tag === 'IPTCDigest')
            || ($group === 'ExifIFD' && $tag === 'ExifVersion')
            || ($group === 'IFD0' && in_array($tag, ['XResolution', 'YResolution', 'ResolutionUnit', 'YCbCrPositioning'], true));
    }

    /**
     * The copyright values, without their group: a field may move to the
     * one block of its type that the module writes.
     *
     * @param array<string, mixed> $tags
     * @return string[]
     */
    private function copyrightValues(array $tags): array
    {
        $values = [];
        foreach ($tags as $key => $value) {
            $tag = explode(':', $key, 2)[1] ?? '';
            if (preg_match(self::COPYRIGHT_TAGS, $tag)) {
                foreach ((array)$value as $v) {
                    $values[] = trim((string)$v);
                }
            }
        }
        $values = array_values(array_unique(array_filter($values, static fn($v) => $v !== '')));
        sort($values);

        return $values;
    }

    /**
     * What a program shows of the file: ImageMagick's pixel signature of
     * every frame of an image, or the MD5 of every decoded audio and video
     * stream. Skips the test when the original cannot be decoded here.
     */
    private function content(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, self::IMAGE, true)) {
            $identify = $this->imageMagick();
            // Warnings (such as a truncated JPEG from a real camera) are
            // allowed: the signature is computed all the same.
            [, $out] = $this->shell($identify . ' -format "%m %wx%h %#\n" ' . escapeshellarg($path));
            $out = implode("\n", array_filter(explode("\n", $out), static fn($l) => preg_match('/^\w+ \d+x\d+ [0-9a-f]{64}$/', trim($l))));
        } elseif (in_array($ext, self::AV, true)) {
            $this->requireTool('ffmpeg -version', 'ffmpeg');
            [, $out] = $this->shell('ffmpeg -v error -nostdin -i ' . escapeshellarg($path) . ' -map 0:V? -map 0:a? -f streamhash -hash md5 -');
            $out = implode("\n", array_filter(explode("\n", $out), static fn($l) => str_contains($l, 'MD5=')));
        } else {
            $this->fail("No content check for .$ext");
        }
        if (trim($out) === '') {
            $this->markTestSkipped("Cannot decode $ext here: " . substr($out, 0, 300));
        }

        return $out;
    }

    private function imageMagick(): string
    {
        exec('magick -version 2>&1', $out, $code);
        if ($code === 0) {
            return 'magick identify';
        }
        $this->requireTool('identify -version', 'ImageMagick');

        return 'identify';
    }

    /**
     * @return array{0: int, 1: string} exit code and output (stdout and stderr)
     */
    private function shell(string $command): array
    {
        exec($command . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }
}
