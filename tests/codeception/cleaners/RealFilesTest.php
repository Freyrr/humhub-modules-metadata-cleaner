<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * Real photos and videos from cameras, phones and editors, with their full
 * metadata: the copyright information must be kept exactly, the identifying
 * metadata (GPS, device, serial numbers) removed, the image or video left
 * intact, and with the setting off the result must be the one of 1.0.7.
 *
 * The files come from the public metadata-extractor image database
 * (https://github.com/drewnoakes/metadata-extractor-images, "You are free to
 * use these media files however you wish"). They are not stored in this
 * repository: they are downloaded once, at a fixed commit and checked by
 * SHA-1, into the system temp folder (or read from the folder named by the
 * METADATA_CLEANER_REAL_FILES environment variable). Without network access
 * and without that folder the tests are skipped.
 */
class RealFilesTest extends CleanerTestCase
{
    private const SOURCE = 'https://raw.githubusercontent.com/drewnoakes/metadata-extractor-images/7b56b649039c57903bcd5cbe9846ab81eb518ec4/';

    /** Fields kept by the copyright setting, as exiftool names them. */
    private const COPYRIGHT_TAGS = '/^(IFD0:(Artist|Copyright)|IPTC:(By-line|Credit|CopyrightNotice|CodedCharacterSet|ApplicationRecordVersion)'
        . '|XMP-dc:(Creator|Rights)|XMP-xmpRights:\w+|XMP-photoshop:Credit|XMP-tiff:(Artist|Copyright)|XMP-plus:\w+'
        . '|XMP-x:XMPToolkit|QuickTime:HandlerType|ItemList:(Copyright|Artist|Author)|Keys:(Copyright|Author|Artist)|UserData:(Copyright|Author)|PNG:(Copyright|Author))$/';

    /** Identifying fields that must never survive, whatever the setting. */
    private const IDENTIFYING_TAGS = '/^(?!ICC)(.*)(^GPS|:GPS|Make$|Model$|SerialNumber|LensModel|OwnerName|CameraOwner|LocationInformation|Location(-\w+)?$|CreatorWorkEmail|CreatorCity)/';

    private const IMAGE_COPYRIGHT = ['-EXIF:Artist=Jane Doe', '-EXIF:Copyright=© 2026 Jane Doe', '-XMP-dc:Creator=Jane Doe', '-XMP-dc:Rights=© 2026 Jane Doe, all rights reserved'];
    private const VIDEO_COPYRIGHT = ['-QuickTime:Copyright=© 2026 Jane Doe', '-QuickTime:Author=Jane Doe', '-XMP-dc:Rights=© 2026 Jane Doe, all rights reserved'];

    /**
     * File, SHA-1, copyright written before the test (for files that have none).
     */
    public static function realFiles(): array
    {
        return [
            'Canon EOS 7D, photographer copyright' => ['jpg/Canon EOS 7D.jpg', 'e23e8ab5f010e35bb60e13f1b5c93b0c13771b34', []],
            'Canon EOS-1D Mark III via Lightroom, IPTC Core' => ['jpg/Canon EOS-1D Mark III (via Adobe Lightroom).jpg', '14f4d410b26e782b556729e4ab4eccc3ad544337', []],
            'FujiFilm FinePix S1 Pro, FreeFoto.com credit' => ['jpg/FujiFilm FinePixS1Pro (1).jpg', 'd8e75b6b2e54e8e82a08a889f211cd54ddd91089', []],
            'Photoshop, UTF-8 IPTC' => ['jpg/Photoshop (3).jpg', '40a51d18be58c2df94f840c4e6477cdbe9d53138', []],
            'Apple iPhone 6 with GPS' => ['jpg/Apple iPhone 6.jpg', 'be7023b5c7aa309b69e19a5fa297662ed2235f88', self::IMAGE_COPYRIGHT],
            'Google Pixel 2 with maker notes' => ['jpg/Google Pixel 2.jpg', 'bdbfd356d00cc56236250e5909aacaf66267e388', self::IMAGE_COPYRIGHT],
            'Apple iPhone HEIC' => ['heic/IMG_2927.HEIC', '04234ecd2f44b4bfd013dafceab2a18583938b47', self::IMAGE_COPYRIGHT],
            'Nikon D1X WebP' => ['webp/Nikon D1X.webp', 'e052cf5a8e2fde0f5a4c55cb98f2c7c34b0ec1cc', []],
            'PNG with EXIF' => ['png/sampleWithExifData.png', 'f6d14af2cc04f8d6a1adf451009bde056bd91f6f', []],
            'iPhone MOV with GPS' => ['mov/with-gps.mov', 'bba7e83d4b514eceffa9d864b0a2c908b83245ee', self::VIDEO_COPYRIGHT],
            'Apple Live Photo MOV' => ['mov/apple-livephoto-quicktime.mov', '8668274301547cd72502d0d078a92bae38fd8408', ['-Keys:Copyright=© 2026 Jane Doe', '-Keys:Author=Jane Doe']],
            'MOV with XMP' => ['mov/xmp480qt.mov', '67a7ce04c56fc1de1d7e059a8e8a81967e67b9c0', self::VIDEO_COPYRIGHT],
            'MP4 with GPS' => ['mp4/with-gps.mp4', '7843fc6bcb2296b84d0c04c22595e8f37e5465e5', self::VIDEO_COPYRIGHT],
            'Nokia 6.1 MP4' => ['mp4/Nokia 6.1.mp4', '6c0267a180961694e2b58e20d51825f6b6affcaf', self::VIDEO_COPYRIGHT],
        ];
    }

    /**
     * @dataProvider realFiles
     */
    public function testRealFile(string $file, string $sha1, array $write): void
    {
        $this->requireExiftool();
        $source = $this->download($file, $sha1);
        $original = $this->copy($source, $file);
        if ($write !== []) {
            $this->assertSame(0, $this->writeTags($write, $original), 'exiftool could not add the copyright.');
        }
        $before = $this->exiftoolTags($original);
        $copyright = array_filter($before, static fn($key) => preg_match(self::COPYRIGHT_TAGS, $key) === 1, ARRAY_FILTER_USE_KEY);
        $this->assertNotEmpty(array_intersect_key($copyright, array_flip(preg_grep('/^(IFD0|IPTC|XMP-dc|ItemList|Keys|PNG):/', array_keys($copyright)))), 'The file must hold copyright information.');
        $identifying = preg_grep(self::IDENTIFYING_TAGS, array_keys($before));

        $on = $this->copy($original, $file);
        $off = $this->copy($original, $file);
        $default = $this->copy($original, $file);
        $keep = new MetadataCleanerService(new CleanOptions(keepCopyright: true));
        $remove = new MetadataCleanerService(new CleanOptions(keepCopyright: false));
        $this->assertTrue($keep->cleanPath($on)->changed);
        $this->assertTrue($remove->cleanPath($off)->changed);
        (new MetadataCleanerService())->cleanPath($default);

        // Setting off: the same bytes as the default options (the 1.0.7 behaviour), and no copyright left.
        $this->assertSame(sha1_file($default), sha1_file($off), 'Setting off must work as before.');
        $afterOff = $this->exiftoolTags($off);

        // Setting on: every copyright field kept with its exact value...
        $afterOn = $this->exiftoolTags($on);
        foreach ($copyright as $key => $value) {
            if (preg_match('/^(IPTC:(CodedCharacterSet|ApplicationRecordVersion)|XMP-x:XMPToolkit|QuickTime:HandlerType)$/', $key)) {
                continue;
            }
            $this->assertSame($value, $afterOn[$key] ?? null, "$key must be kept");
            $this->assertArrayNotHasKey($key, $afterOff, "$key must be removed with the setting off");
        }
        // ...nothing else than the copyright fields added to what the setting off leaves...
        foreach (array_diff_key($afterOn, $afterOff) as $key => $value) {
            $this->assertMatchesRegularExpression(self::COPYRIGHT_TAGS, $key, "$key = " . json_encode($value) . ' must not be kept');
        }
        // ...and the identifying fields removed.
        foreach ($identifying as $key) {
            $this->assertArrayNotHasKey($key, $afterOn, "$key must be removed");
            $this->assertArrayNotHasKey($key, $afterOff, "$key must be removed");
        }

        // A second run changes nothing.
        $this->assertFalse($keep->cleanPath($on)->changed, 'A second run must change nothing.');
        $this->assertFalse($remove->cleanPath($off)->changed, 'A second run must change nothing.');

        // The picture or the video is intact.
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (in_array($extension, ['jpg', 'png', 'webp'], true) && function_exists('imagecreatefromstring')) {
            $this->assertSame($this->pixels($original), $this->pixels($on), 'Pixels must not change.');
        }
        if (in_array($extension, ['mov', 'mp4'], true)) {
            $this->assertSame($this->decodeErrors($original), $this->decodeErrors($on), 'The video must decode as before.');
        }
    }

    /**
     * ffmpeg's decoding errors, or null when ffmpeg is not installed.
     */
    private function decodeErrors(string $path): ?array
    {
        exec('ffmpeg -version 2>' . self::nullDevice(), $version, $code);
        if ($code !== 0) {
            return null;
        }
        exec('ffmpeg -nostdin -v error -i ' . escapeshellarg($path) . ' -f null - 2>&1', $out);

        return $out;
    }

    /**
     * The file from the cache folder, downloaded first when missing.
     */
    private function download(string $file, string $sha1): string
    {
        $dir = getenv('METADATA_CLEANER_REAL_FILES') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metadata-cleaner-real-files';
        $path = $dir . DIRECTORY_SEPARATOR . $sha1 . '.' . strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (is_file($path) && sha1_file($path) === $sha1) {
            return $path;
        }
        $byName = $dir . DIRECTORY_SEPARATOR . basename($file);
        if (is_file($byName) && sha1_file($byName) === $sha1) {
            return $byName;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $url = self::SOURCE . implode('/', array_map('rawurlencode', explode('/', $file)));
        exec('curl -sfL --max-time 120 -o ' . escapeshellarg($path . '.part') . ' ' . escapeshellarg($url) . ' 2>' . self::nullDevice(), $out, $code);
        if ($code !== 0 || !is_file($path . '.part') || sha1_file($path . '.part') !== $sha1) {
            @unlink($path . '.part');
            $this->markTestSkipped("$file could not be downloaded (no network?).");
        }
        rename($path . '.part', $path);

        return $path;
    }

    private function copy(string $from, string $file): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdcr');
        $path = $tmp . '.' . strtolower(pathinfo($file, PATHINFO_EXTENSION));
        rename($tmp, $path);
        copy($from, $path);
        $this->registerTmp($path);

        return $path;
    }
}
