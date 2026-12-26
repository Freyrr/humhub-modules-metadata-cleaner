<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * Every cleaned file must still open correctly in the usual programs, and
 * show exactly the same content: the same pixels, the same decoded audio
 * and video, the same text. Removing metadata is not enough: a cleaner that
 * breaks a header (as happened with AIFF) is caught here.
 *
 * Besides the fixtures, variants of every format are made on the fly with
 * ffmpeg, ImageMagick, exiftool and LibreOffice. A check whose tool is not
 * installed is skipped.
 */
class IntegrityTest extends CleanerTestCase
{
    private const CHECK_IMAGE = 'image';
    private const CHECK_AV = 'av';
    private const CHECK_PDF = 'pdf';
    private const CHECK_OFFICE = 'office';
    private const CHECK_SVG = 'svg';

    /** Tags written into the generated variants. */
    private const EXIF = '-GPSLatitude=45.4642 -GPSLatitudeRef=N -GPSLongitude=9.19 -GPSLongitudeRef=E '
        . '-Artist="Mario Rossi" -Make=TestCam -Model=X1 -Software=Editor -XMP-dc:Creator="Mario Rossi" '
        . '-XMP-dc:Description="Secret place"';
    private const FFMETA = '-metadata title=Secret -metadata artist="Mario Rossi" -metadata comment="Home" '
        . '-metadata location="+45.4642+009.1900/" -metadata date=2026';

    private static ?string $variantDir = null;

    /** Decoder messages of the last ffmpeg run, without memory addresses. */
    private array $decoderMessages = [];

    public static function fixtureFiles(): array
    {
        $cases = [];
        foreach ([
            'meta-plain.jpg' => self::CHECK_IMAGE, 'meta-progressive.jpg' => self::CHECK_IMAGE,
            'trailer.jpg' => self::CHECK_IMAGE, 'motion.jpg' => self::CHECK_IMAGE,
            'meta.png' => self::CHECK_IMAGE, 'meta.webp' => self::CHECK_IMAGE, 'meta.gif' => self::CHECK_IMAGE,
            'meta.heic' => self::CHECK_IMAGE, 'motion.heic' => self::CHECK_IMAGE,
            'meta-plain.tif' => self::CHECK_IMAGE, 'meta-multipage.tif' => self::CHECK_IMAGE,
            'meta.dng' => self::CHECK_IMAGE, 'meta.nef' => self::CHECK_IMAGE,
            'meta.jp2' => self::CHECK_IMAGE,
            'meta.mp4' => self::CHECK_AV, 'meta-faststart.mp4' => self::CHECK_AV, 'meta.mov' => self::CHECK_AV,
            'meta.m4a' => self::CHECK_AV, 'meta.mkv' => self::CHECK_AV, 'meta.webm' => self::CHECK_AV,
            'meta.avi' => self::CHECK_AV, 'meta.wmv' => self::CHECK_AV, 'meta.mp3' => self::CHECK_AV,
            'meta-ape.mp3' => self::CHECK_AV, 'meta.aac' => self::CHECK_AV, 'meta.flac' => self::CHECK_AV,
            'meta-flac.oga' => self::CHECK_AV, 'meta.ogg' => self::CHECK_AV, 'meta.opus' => self::CHECK_AV,
            'meta.wav' => self::CHECK_AV, 'meta.aiff' => self::CHECK_AV,
            'meta.pdf' => self::CHECK_PDF, 'meta-objstm.pdf' => self::CHECK_PDF,
            'meta.docx' => self::CHECK_OFFICE, 'meta.xlsx' => self::CHECK_OFFICE, 'meta.odt' => self::CHECK_OFFICE,
            'meta.doc' => self::CHECK_OFFICE, 'meta.xls' => self::CHECK_OFFICE, 'meta.ppt' => self::CHECK_OFFICE,
            'meta.svg' => self::CHECK_SVG,
        ] as $name => $check) {
            $cases['fixture ' . $name] = [$name, $check, null];
        }

        return $cases;
    }

    /**
     * Variants made on the fly: name => [check, shell command]. In the
     * command {out} is the file to write and {fx} the fixture folder.
     */
    public static function generatedFiles(): array
    {
        $img = 'convert -size 640x480 plasma:fractal -seed 7';
        $exif = 'exiftool -q -q -overwrite_original ' . self::EXIF . ' {out}';
        $exifNoXmp = 'exiftool -q -q -overwrite_original -Artist="Mario Rossi" -Make=TestCam -GPSLatitude=45.46 -GPSLatitudeRef=N {out}';
        $src = '-f lavfi -i testsrc2=size=320x240:rate=25:duration=2 -f lavfi -i sine=frequency=440:sample_rate=44100:duration=2';
        $tone = '-f lavfi -i sine=frequency=440:sample_rate=44100:duration=2';
        $cover = '{dir}/cover.png';
        $makeCover = "ffmpeg -v error -y -f lavfi -i testsrc2=size=64x64 -frames:v 1 $cover";
        $ff = 'ffmpeg -v error -y';
        $soffice = 'soffice --headless --norestore --convert-to %s --outdir {dir} {fx}/%s >/dev/null 2>&1 && mv {dir}/%s {out}';

        $variants = [
            // Images
            'jpeg-exif-gps-xmp.jpg' => [self::CHECK_IMAGE, "$img -quality 90 {out} && $exif && exiftool -q -q -overwrite_original -IPTC:Keywords=secret -IPTC:City=Milano {out}"],
            'jpeg-progressive.jpg' => [self::CHECK_IMAGE, "$img -interlace JPEG {out} && $exif"],
            'jpeg-orientation-6.jpg' => [self::CHECK_IMAGE, "$img {out} && $exif && exiftool -q -q -overwrite_original -n -Orientation=6 {out}"],
            'jpeg-icc.jpg' => [self::CHECK_IMAGE, "$img -profile /usr/share/color/icc/colord/sRGB.icc {out} 2>/dev/null || $img {out}; $exif"],
            'jpeg-cmyk.jpg' => [self::CHECK_IMAGE, "$img -colorspace CMYK {out} && $exif"],
            'jpeg-grey.jpg' => [self::CHECK_IMAGE, "$img -colorspace Gray {out} && $exif"],
            'png-rgba16-text.png' => [self::CHECK_IMAGE, "$img -alpha set -channel A -evaluate set 60% -depth 16 -set comment Secret {out} && $exif"],
            'png-palette-interlaced.png' => [self::CHECK_IMAGE, "$img -colors 64 -interlace PNG -type Palette {out} && $exif"],
            'webp-lossy.webp' => [self::CHECK_IMAGE, "$img -quality 80 {out} && $exif"],
            'webp-lossless-alpha.webp' => [self::CHECK_IMAGE, "$img -alpha set -channel A -evaluate set 50% -define webp:lossless=true {out} && $exif"],
            'webp-animated.webp' => [self::CHECK_IMAGE, "convert -delay 20 -size 120x90 plasma:red-blue plasma:green-yellow plasma:fractal -loop 0 {out} && $exif"],
            'gif-animated.gif' => [self::CHECK_IMAGE, "convert -delay 20 -size 120x90 plasma:red-blue plasma:green-yellow -loop 0 -comment Secret {out} && exiftool -q -q -overwrite_original -XMP-dc:Creator=\"Mario Rossi\" {out}"],
            'tiff-lzw.tif' => [self::CHECK_IMAGE, "$img -compress LZW {out} && $exif"],
            'tiff-bigendian.tif' => [self::CHECK_IMAGE, "$img -endian MSB {out} && $exif"],
            'tiff-tiled.tif' => [self::CHECK_IMAGE, "$img -define tiff:tile-geometry=64x64 {out} && $exifNoXmp"],
            'tiff-multipage.tif' => [self::CHECK_IMAGE, "convert -size 200x150 plasma:red-blue plasma:green-yellow plasma:fractal {out} && $exif"],
            // JPEG XL is decoded with ffmpeg (ImageMagick here has no JXL support).
            'jxl.jxl' => [self::CHECK_AV, "$ff -f lavfi -i testsrc2=size=320x240 -frames:v 1 -c:v libjxl {out} && exiftool -m -q -q -overwrite_original -XMP-dc:Creator=\"Mario Rossi\" -Artist=\"Mario Rossi\" {out}"],
            'jp2.jp2' => [self::CHECK_IMAGE, "$img {out} && exiftool -q -q -overwrite_original -XMP-dc:Creator=\"Mario Rossi\" {out}"],
            // Video
            'mp4-h264-aac.mp4' => [self::CHECK_AV, "$ff $src -c:v libx264 -c:a aac " . self::FFMETA . ' {out} && ' . $exifNoXmp],
            'mp4-hevc-faststart.mp4' => [self::CHECK_AV, "$ff $src -c:v libx265 -x265-params log-level=none -tag:v hvc1 -c:a aac -movflags +faststart " . self::FFMETA . ' {out}'],
            'mov-h264-pcm.mov' => [self::CHECK_AV, "$ff $src -c:v libx264 -c:a pcm_s16le " . self::FFMETA . ' {out} && exiftool -q -q -overwrite_original -Keys:GPSCoordinates="45.46 9.19" -Keys:Make=TestCam {out}'],
            'mp4-fragmented.mp4' => [self::CHECK_AV, "$ff $src -c:v libx264 -c:a aac -movflags frag_keyframe+empty_moov " . self::FFMETA . ' {out}'],
            'mkv-h264-vorbis-chapters.mkv' => [self::CHECK_AV, "$ff $src -c:v libx264 -c:a libvorbis " . self::FFMETA . ' -metadata:s:a:0 title=Voice {out}'],
            'webm-vp9-opus.webm' => [self::CHECK_AV, "$ff $src -c:v libvpx-vp9 -deadline realtime -c:a libopus " . self::FFMETA . ' {out}'],
            'avi-mjpeg-pcm.avi' => [self::CHECK_AV, "$ff $src -c:v mjpeg -c:a pcm_s16le " . self::FFMETA . ' {out}'],
            'wmv-wmv2-wma.wmv' => [self::CHECK_AV, "$ff $src -c:v wmv2 -c:a wmav2 " . self::FFMETA . ' {out}'],
            // Audio
            'mp3-id3v23-v1-cover.mp3' => [self::CHECK_AV, "$makeCover && $ff $tone -c:a libmp3lame {dir}/a.mp3 && $ff -i {dir}/a.mp3 -i $cover -map 0 -map 1 -c:a copy -c:v mjpeg -id3v2_version 3 -write_id3v1 1 " . self::FFMETA . ' {out}'],
            'mp3-id3v24.mp3' => [self::CHECK_AV, "$ff $tone -c:a libmp3lame -id3v2_version 4 " . self::FFMETA . ' {out}'],
            'm4a-alac.m4a' => [self::CHECK_AV, "$ff $tone -c:a alac " . self::FFMETA . ' {out}'],
            'm4a-aac.m4a' => [self::CHECK_AV, "$ff $tone -c:a aac " . self::FFMETA . ' {out}'],
            'flac-cover.flac' => [self::CHECK_AV, "$makeCover && $ff $tone -c:a flac {dir}/a.flac && $ff -i {dir}/a.flac -i $cover -map 0 -map 1 -c copy -disposition:v attached_pic " . self::FFMETA . ' {out}'],
            'ogg-vorbis.ogg' => [self::CHECK_AV, "$ff $tone -c:a libvorbis " . self::FFMETA . ' {out}'],
            'opus.opus' => [self::CHECK_AV, "$ff $tone -c:a libopus " . self::FFMETA . ' {out}'],
            'wav-info.wav' => [self::CHECK_AV, "$ff $tone -c:a pcm_s16le " . self::FFMETA . ' {out}'],
            'wav-24bit.wav' => [self::CHECK_AV, "$ff $tone -c:a pcm_s24le " . self::FFMETA . ' {out}'],
            'aiff-pcm.aiff' => [self::CHECK_AV, "$ff $tone -c:a pcm_s16be -write_id3v2 1 " . self::FFMETA . ' {out}'],
            // Documents
            'odt-to-pdf.pdf' => [self::CHECK_PDF, sprintf($soffice, 'pdf', 'meta.odt', 'meta.pdf')],
            'docx-to-odt.odt' => [self::CHECK_OFFICE, sprintf($soffice, 'odt', 'meta.docx', 'meta.odt')],
            'odt-to-docx.docx' => [self::CHECK_OFFICE, sprintf($soffice, 'docx', 'meta.odt', 'meta.docx')],
            'xlsx-to-ods.ods' => [self::CHECK_OFFICE, sprintf($soffice, 'ods', 'meta.xlsx', 'meta.ods')],
        ];

        $cases = [];
        foreach ($variants as $name => [$check, $command]) {
            $cases['generated ' . $name] = [$name, $check, $command];
        }

        return $cases;
    }

    /**
     * @dataProvider fixtureFiles
     * @dataProvider generatedFiles
     */
    public function testCleanedFileStillOpensWithTheSameContent(string $name, string $check, ?string $command): void
    {
        $path = $command === null ? $this->copyFixture($name) : $this->generate($name, $command);
        try {
            $before = $this->content($path, $check);
            $messagesBefore = $this->decoderMessages;
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            // Some fixtures are made by hand to test the file structure
            // only and cannot be decoded; generated variants always can.
            if ($command === null) {
                $this->markTestSkipped("The original $name cannot be opened either: " . $e->getMessage());
            }
            throw $e;
        }

        $result = (new MetadataCleanerService())->cleanPath($path);
        $this->assertNotNull($result->format, 'handled');
        clearstatcache(true, $path);

        $this->assertSame($before, $this->content($path, $check), 'same content after cleaning');
        // Cleaning may silence a decoder complaint (a tag read as audio
        // data) but must never add one.
        $this->assertSame([], array_values(array_diff($this->decoderMessages, $messagesBefore)), 'new decoder messages');
        $this->assertNotNull(FormatDetector::detect($path));
    }

    /**
     * What a program shows of the file. Fails when the program reports an
     * error.
     */
    private function content(string $path, string $check): string
    {
        $this->decoderMessages = [];
        return match ($check) {
            self::CHECK_IMAGE => $this->imageContent($path),
            self::CHECK_AV => $this->avContent($path),
            self::CHECK_PDF => $this->pdfContent($path),
            self::CHECK_OFFICE => $this->officeContent($path),
            self::CHECK_SVG => $this->svgContent($path),
        };
    }

    /** ImageMagick pixel signature of every frame or page. */
    private function imageContent(string $path): string
    {
        $this->requireTool('identify -version', 'ImageMagick');
        [$code, $out] = $this->sh('identify -regard-warnings -format "%m %wx%h %#\n" ' . escapeshellarg($path));
        $this->assertSame(0, $code, "identify fails on $path:\n$out");

        return $out;
    }

    /**
     * MD5 of every decoded audio and video stream. Cover pictures are
     * metadata and are removed on purpose, so they are not compared.
     */
    private function avContent(string $path): string
    {
        $this->requireTool('ffmpeg -version', 'ffmpeg');
        [$code, $out] = $this->sh('timeout -s KILL 120 ffmpeg -v error -nostdin -i ' . escapeshellarg($path) . ' -map 0:V? -map 0:a? -f streamhash -hash md5 -');
        $this->assertSame(0, $code, "ffmpeg fails on $path:\n$out");
        $this->assertMatchesRegularExpression('/MD5=/', $out, "nothing decoded from $path");
        $lines = explode("\n", $out);
        $this->decoderMessages = array_values(array_unique(array_map(
            static fn($line) => preg_replace('/0x[0-9a-f]+/', '', $line),
            array_filter($lines, static fn($line) => !str_contains($line, 'MD5=')),
        )));

        return implode("\n", array_filter($lines, static fn($line) => str_contains($line, 'MD5=')));
    }

    /** qpdf structure check, page count and text. */
    private function pdfContent(string $path): string
    {
        $this->requireTool('pdftotext -v', 'poppler');
        if ($this->sh('qpdf --version')[0] === 0) {
            [$code, $out] = $this->sh('qpdf --check ' . escapeshellarg($path));
            $this->assertContains($code, [0, 3], "qpdf finds errors in $path:\n$out");
        }
        [$code, $info] = $this->sh('pdfinfo ' . escapeshellarg($path));
        $this->assertSame(0, $code, "pdfinfo fails on $path:\n$info");
        preg_match('/^Pages:\s+(\d+)/m', $info, $pages);
        [$code, $text] = $this->sh('pdftotext -q ' . escapeshellarg($path) . ' -');
        $this->assertSame(0, $code, "pdftotext fails on $path");

        return ($pages[1] ?? '?') . "\n" . $text;
    }

    /** ZIP integrity and the document text as converted by LibreOffice. */
    private function officeContent(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['doc', 'xls', 'ppt'], true)) {
            [$code, $out] = $this->sh('unzip -tq ' . escapeshellarg($path));
            $this->assertSame(0, $code, "unzip -t fails on $path:\n$out");
        }
        $this->requireTool('soffice --version', 'LibreOffice');

        $target = in_array($ext, ['xlsx', 'ods', 'xls'], true) ? 'csv' : (in_array($ext, ['pptx', 'odp', 'ppt'], true) ? 'pdf' : 'txt');
        $dir = sys_get_temp_dir() . '/mdc-office-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $this->sh(sprintf('soffice --headless --norestore -env:UserInstallation=file://%s/profile --convert-to %s --outdir %s %s', $dir, $target, escapeshellarg($dir), escapeshellarg($path)));
            $converted = $dir . '/' . pathinfo($path, PATHINFO_FILENAME) . '.' . $target;
            $this->assertFileExists($converted, "LibreOffice cannot open $path");
            if ($target === 'pdf') {
                return $this->sh('pdftotext -q ' . escapeshellarg($converted) . ' -')[1];
            }

            return (string)file_get_contents($converted);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** XML well-formedness and the rendered pixels. */
    private function svgContent(string $path): string
    {
        [$code, $out] = $this->sh('xmllint --noout ' . escapeshellarg($path));
        $this->assertSame(0, $code, "xmllint fails on $path:\n$out");
        $this->requireTool('rsvg-convert --version', 'rsvg-convert');
        [$code, $png] = $this->sh('rsvg-convert ' . escapeshellarg($path) . ' | md5sum');
        $this->assertSame(0, $code);

        return $png;
    }

    private function generate(string $name, string $command): string
    {
        $dir = self::$variantDir ??= sys_get_temp_dir() . '/mdc-variants-' . getmypid();
        if (!is_dir($dir)) {
            mkdir($dir);
        }
        $cached = $dir . '/' . $name;
        if (!is_file($cached)) {
            $work = $dir . '/work-' . bin2hex(random_bytes(4));
            mkdir($work);
            $command = strtr($command, [
                '{out}' => escapeshellarg($cached),
                '{fx}' => escapeshellarg(codecept_data_dir('fixtures')),
                '{dir}' => escapeshellarg($work),
            ]);
            [$code, $out] = $this->sh($command);
            exec('rm -rf ' . escapeshellarg($work));
            if ($code !== 0 || !is_file($cached) || filesize($cached) === 0) {
                @unlink($cached);
                $this->markTestSkipped("Cannot make $name (tool missing?): $out");
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'mdct') . '.' . pathinfo($name, PATHINFO_EXTENSION);
        copy($cached, $path);
        $this->registerTmp($path);

        return $path;
    }

    /**
     * @return array{0: int, 1: string} exit code and output (stdout and stderr)
     */
    private function sh(string $command): array
    {
        // Output is capped: a broken file can make a decoder print errors
        // without end.
        exec('bash -o pipefail -c ' . escapeshellarg('timeout -s KILL 300 bash -c ' . escapeshellarg($command) . ' 2>&1 | head -c 65536'), $out, $code);

        return [$code, implode("\n", $out)];
    }
}
