<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CleanerException;
use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\FileIo;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * Fixes of the code review of December 26, 2026 (version 1.0.12) that need
 * no HumHub.
 */
class CodeReview1012Test extends CleanerTestCase
{
    private const XMP_UUID = "\xBE\x7A\xCF\xCB\x97\xA9\x42\xE8\x9C\x71\x99\x94\x91\xE3\xAF\xAC";
    private const C2PA_UUID = "\xD8\xFE\xC3\xD6\x1B\x0E\x48\x3C\x92\x97\x58\x28\x87\x7E\xC4\x81";

    public static function topLevelBoxes(): array
    {
        $xmp = "<x:xmpmeta xmlns:x='adobe:ns:meta/'><rdf:RDF xmlns:rdf='http://www.w3.org/1999/02/22-rdf-syntax-ns#'>"
            . "<rdf:Description xmlns:xmp='http://ns.adobe.com/xap/1.0/' xmp:CreatorTool='Mario Secret'/></rdf:RDF></x:xmpmeta>";

        return [
            'XMP uuid box' => [pack('N', 24 + strlen($xmp)) . 'uuid' . self::XMP_UUID . $xmp],
            'C2PA uuid box' => [pack('N', 24 + strlen($xmp)) . 'uuid' . self::C2PA_UUID . $xmp],
            'JUMBF box' => [pack('N', 8 + strlen($xmp)) . 'jumb' . $xmp],
        ];
    }

    /**
     * A removed top-level box becomes a "free" box: the next run must not
     * find it again and "clean" the file once more.
     *
     * @dataProvider topLevelBoxes
     */
    public function testHeifTopLevelBoxIsRemovedOnce(string $box): void
    {
        $path = $this->copyFixture('plain.heic');
        $size = filesize($path);
        file_put_contents($path, $box, FILE_APPEND);
        $service = new MetadataCleanerService();

        $first = $service->cleanPath($path);
        $once = file_get_contents($path);
        $second = $service->cleanPath($path);

        $this->assertTrue($first->changed);
        $this->assertFalse($second->changed, 'second run');
        $this->assertSame($once, file_get_contents($path));
        $tail = substr($once, $size);
        $this->assertSame(strlen($box), strlen($tail), 'same size');
        $this->assertSame('free', substr($tail, 4, 4));
        $this->assertSame(str_repeat("\x00", strlen($box) - 8), substr($tail, 8), 'zero-filled, UUID included');
    }

    public function testCopyThatCannotBeWrittenIsAnErrorOfTheServer(): void
    {
        if (!is_writable('/dev/full')) {
            $this->markTestSkipped('/dev/full is not available.');
        }
        $in = fopen($this->fixture('meta-plain.jpg'), 'rb');
        $full = fopen('/dev/full', 'wb');
        try {
            FileIo::copyRange($in, $full, 0, 1000);
            $this->fail('No exception for a full disk.');
        } catch (InternalErrorException) {
        } finally {
            fclose($full);
        }

        // Data missing in the file stays a problem of the file.
        $out = fopen('php://memory', 'w+b');
        try {
            FileIo::copyRange($in, $out, filesize($this->fixture('meta-plain.jpg')) - 10, 1000);
            $this->fail('No exception for a range beyond the end of the file.');
        } catch (InternalErrorException) {
            $this->fail('A range beyond the end of the file is not an error of the server.');
        } catch (CleanerException) {
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    public function testNoCleaningWithoutACopyOfTheOriginal(): void
    {
        $dir = sys_get_temp_dir() . '/mdct-ro-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $path = $dir . '/photo.jpg';
        copy($this->fixture('meta-plain.jpg'), $path);
        chmod($dir, 0555);
        try {
            if (is_writable($dir)) {
                $this->markTestSkipped('The directory stays writable (tests run as root).');
            }
            $before = file_get_contents($path);
            try {
                (new MetadataCleanerService())->cleanPath($path);
                $this->fail('No exception without a copy of the original.');
            } catch (InternalErrorException) {
            }
            $this->assertSame($before, file_get_contents($path));
        } finally {
            chmod($dir, 0755);
            @unlink($path);
            @rmdir($dir);
        }
    }

    public function testPdfStreamWithAnUnknownFilterIsNotTakenAsPlain(): void
    {
        $path = $this->copyFixture('meta-objstm.pdf');
        $data = file_get_contents($path);
        // A damaged filter name on the XMP stream.
        $at = strpos($data, '/Type /Metadata');
        $filter = strpos($data, '/FlateDecode', $at);
        $this->assertNotFalse($filter);
        $data = substr_replace($data, "/\xEDlateDecode", $filter, 12);
        file_put_contents($path, $data);

        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('No exception for an unknown filter.');
        } catch (CleanerException) {
        }
        $this->assertSame($data, file_get_contents($path));
    }

    public function testPdfStreamEndIsLookedForInTheSameObject(): void
    {
        $path = $this->copyFixture('meta-objstm.pdf');
        $data = file_get_contents($path);
        // The object stream loses its length and its "endstream" keyword: the
        // next "endstream" belongs to another object.
        $objStm = strpos($data, '/Type /ObjStm');
        $this->assertNotFalse($objStm);
        $length = strpos($data, '/Length', $objStm);
        $data = substr_replace($data, '/Lxngth', $length, 7);
        $end = strpos($data, 'endstream', $objStm);
        $data = substr_replace($data, 'endsfream', $end, 9);
        file_put_contents($path, $data);

        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('No exception for a stream without end.');
        } catch (CleanerException) {
        }
        $this->assertSame($data, file_get_contents($path));
    }

    /**
     * Damaged copies of every fixture: whatever the damage, a cleaner only
     * throws a CleanerException and leaves the file untouched, or cleans it
     * so that a second run finds nothing more to remove. The mutations are
     * the same on every run (fixed seed).
     */
    public function testDamagedFilesAreHandledSafely(): void
    {
        $service = new MetadataCleanerService(new CleanOptions(collectPayloads: true));
        $files = glob(codecept_data_dir('fixtures/*')) ?: [];
        $this->assertNotEmpty($files);
        $tmp = tempnam(sys_get_temp_dir(), 'mdcf');
        $this->registerTmp($tmp);
        $problems = [];
        foreach ($files as $file) {
            if (filesize($file) > 2 * 1024 * 1024 || str_ends_with($file, '.json')) {
                continue;
            }
            $original = file_get_contents($file);
            mt_srand(crc32(basename($file)));
            for ($i = 0; $i < 25; $i++) {
                [$data, $how] = self::mutate($original, $i);
                file_put_contents($tmp, $data);
                $case = basename($file) . " #$i ($how)";
                try {
                    $result = $service->cleanPath($tmp);
                    if ($result->changed) {
                        $once = file_get_contents($tmp);
                        if ($service->cleanPath($tmp)->changed || file_get_contents($tmp) !== $once) {
                            $problems[] = "$case: a second run changed the file again";
                        }
                    } elseif (file_get_contents($tmp) !== $data) {
                        $problems[] = "$case: changed although reported unchanged";
                    }
                } catch (CleanerException) {
                    if (file_get_contents($tmp) !== $data) {
                        $problems[] = "$case: changed although cleaning failed";
                    }
                } catch (\Throwable $e) {
                    $problems[] = "$case: " . get_class($e) . ': ' . $e->getMessage();
                }
            }
        }

        $this->assertSame([], $problems);
    }

    /**
     * @return array{0: string, 1: string} damaged copy and what was done
     */
    private static function mutate(string $data, int $i): array
    {
        $length = strlen($data);
        if ($length < 2) {
            return [$data, 'as is'];
        }
        $headerEnd = min($length - 1, 4096);
        switch ($i % 5) {
            case 0:
                return [substr($data, 0, mt_rand(1, $length - 1)), 'cut'];
            case 1:
                for ($k = mt_rand(1, 8); $k > 0; $k--) {
                    $data[mt_rand(0, $headerEnd)] = chr(mt_rand(0, 255));
                }

                return [$data, 'random bytes'];
            case 2:
                for ($k = mt_rand(1, 4); $k > 0; $k--) {
                    $at = mt_rand(0, $headerEnd);
                    $data = substr_replace($data, str_repeat(["\x00", "\xFF", "\x7F", "\x80"][mt_rand(0, 3)], 4), $at, 4);
                }

                return [substr($data, 0, $length), 'extreme values'];
            case 3:
                $at = mt_rand(0, $headerEnd);

                return [substr($data, 0, $at) . str_repeat(chr(mt_rand(0, 255)), mt_rand(1, 64)) . substr($data, $at), 'inserted bytes'];
            default:
                $at = mt_rand(0, $length - 1);

                return [substr($data, 0, $at) . substr($data, $at + mt_rand(1, 256)), 'removed bytes'];
        }
    }
}
