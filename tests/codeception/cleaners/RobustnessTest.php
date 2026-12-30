<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\cleaners;

use humhub\modules\metadataCleaner\cleaners\CleanerException;
use humhub\modules\metadataCleaner\cleaners\CleanerInterface;
use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\CleanResult;
use humhub\modules\metadataCleaner\cleaners\FileIo;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\cleaners\Jp2Cleaner;
use humhub\modules\metadataCleaner\cleaners\RiffCleaner;
use humhub\modules\metadataCleaner\cleaners\VideoCleaner;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;

/**
 * Whatever goes wrong while cleaning, the file is left exactly as it was.
 */
class RobustnessTest extends CleanerTestCase
{
    public function testFileBrokenByACleanerIsRestored(): void
    {
        $path = $this->copyFixture('meta-plain.jpg');
        $before = file_get_contents($path);
        $service = $this->serviceWith(static function (string $path): CleanResult {
            FileIo::replace($path, 'not a jpeg any more');

            return new CleanResult(FormatDetector::FORMAT_JPEG, true);
        });

        try {
            $service->cleanPath($path);
            $this->fail('An InternalErrorException was expected.');
        } catch (InternalErrorException) {
        }
        clearstatcache(true, $path);
        $this->assertSame($before, file_get_contents($path));
    }

    public function testEmptiedFileIsRestored(): void
    {
        $path = $this->copyFixture('meta.png');
        $before = file_get_contents($path);
        $service = $this->serviceWith(static function (string $path): CleanResult {
            FileIo::replace($path, '');

            return new CleanResult(FormatDetector::FORMAT_PNG, true);
        });

        $this->expectException(InternalErrorException::class);
        try {
            $service->cleanPath($path);
        } finally {
            clearstatcache(true, $path);
            $this->assertSame($before, file_get_contents($path));
        }
    }

    public function testUnexpectedErrorAfterReplacingRestoresTheFile(): void
    {
        $path = $this->copyFixture('meta-plain.jpg');
        $before = file_get_contents($path);
        $service = $this->serviceWith(static function (string $path): CleanResult {
            FileIo::replace($path, "\xFF\xD8\xFF half written");
            throw new \TypeError('A bug in a cleaner.');
        });

        try {
            $service->cleanPath($path);
            $this->fail('The TypeError was expected.');
        } catch (\TypeError) {
        }
        clearstatcache(true, $path);
        $this->assertSame($before, file_get_contents($path));
    }

    public function testNoBackupIsLeftBehind(): void
    {
        $dir = sys_get_temp_dir() . '/mdc-robust-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $path = $dir . '/photo.jpg';
            copy($this->fixture('meta-plain.jpg'), $path);
            (new MetadataCleanerService())->cleanPath($path);
            copy($this->fixture('broken.jpg'), $path);
            try {
                (new MetadataCleanerService())->cleanPath($path);
            } catch (CleanerException) {
            }
            $this->assertSame(['photo.jpg'], array_values(array_diff(scandir($dir), ['.', '..'])));
        } finally {
            array_map('unlink', array_filter(glob($dir . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
            @rmdir($dir);
        }
    }

    public function testBrokenFileIsNotAnInternalError(): void
    {
        $path = $this->copyFixture('broken.jpg');
        try {
            (new MetadataCleanerService())->cleanPath($path);
            $this->fail('A CleanerException was expected.');
        } catch (CleanerException $e) {
            $this->assertNotInstanceOf(InternalErrorException::class, $e);
        }
    }

    /**
     * A crafted file nesting thousands of containers must be refused with
     * a CleanerException, not end the request with a fatal "memory
     * exhausted" error in the recursion.
     *
     * @dataProvider nestedFiles
     */
    public function testDeeplyNestedContainersAreRefused(string $cleanerClass, string $content): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mdcn');
        $this->registerTmp($path);
        file_put_contents($path, $content);

        $this->expectException(CleanerException::class);
        $this->expectExceptionMessage('nested too deeply');
        (new $cleanerClass())->clean($path, new CleanOptions());
    }

    public static function nestedFiles(): array
    {
        $depth = 20000;

        $boxes = '';
        for ($i = 0; $i < $depth; $i++) {
            $boxes .= pack('N', 8 * ($depth - $i)) . 'trak';
        }
        $mp4 = pack('N', 20) . 'ftypisom' . pack('N', 0) . 'isom'
            . pack('N', 16) . 'mdat' . str_repeat("\0", 8)
            . pack('N', 8 + strlen($boxes)) . 'moov' . $boxes;

        $list = '';
        for ($i = 0; $i < $depth; $i++) {
            $list = 'LIST' . pack('V', 4 + strlen($list)) . 'hdrl' . $list;
        }
        $avi = 'RIFF' . pack('V', 4 + strlen($list)) . 'AVI ' . $list;

        $jp2h = '';
        for ($i = 0; $i < $depth; $i++) {
            $jp2h = pack('N', 8 + strlen($jp2h)) . 'jp2h' . $jp2h;
        }
        $jp2 = pack('N', 12) . "jP  \x0d\x0a\x87\x0a" . pack('N', 20) . 'ftypjp2 ' . pack('N', 0) . 'jp2 '
            . $jp2h . pack('N', 16) . 'jp2c' . str_repeat("\0", 8);

        return [
            'mp4' => [VideoCleaner::class, $mp4],
            'avi' => [RiffCleaner::class, $avi],
            'jp2' => [Jp2Cleaner::class, $jp2],
        ];
    }

    public function testMemoryBudgetFollowsTheMemoryLimit(): void
    {
        $old = ini_get('memory_limit');
        try {
            ini_set('memory_limit', '-1');
            $this->assertSame(PHP_INT_MAX, MetadataCleanerService::memoryBudget());

            // Memory freed by earlier tests goes back to the system first:
            // PHP refuses a limit below the memory it holds.
            gc_mem_caches();
            $limit = memory_get_usage() + 40 * 1024 * 1024;
            ini_set('memory_limit', (string)$limit);
            $budget = MetadataCleanerService::memoryBudget();
            $this->assertGreaterThan(5 * 1024 * 1024, $budget);
            $this->assertLessThanOrEqual(10 * 1024 * 1024, $budget);
        } finally {
            ini_set('memory_limit', $old);
        }
    }

    public function testFileOverTheMemoryBudgetIsNotLoaded(): void
    {
        $old = ini_get('memory_limit');
        $path = $this->copyFixture('meta-plain.jpg');
        $handle = fopen($path, 'ab');
        fwrite($handle, str_repeat("\0", 12 * 1024 * 1024));
        fclose($handle);
        try {
            gc_mem_caches();
            ini_set('memory_limit', (string)(memory_get_usage() + 40 * 1024 * 1024));
            $this->expectException(CleanerException::class);
            $this->expectExceptionMessage('too large');
            (new MetadataCleanerService())->cleanPath($path);
        } finally {
            ini_set('memory_limit', $old);
        }
    }

    private function serviceWith(callable $clean): MetadataCleanerService
    {
        $cleaner = new class ($clean) implements CleanerInterface {
            public function __construct(private $clean)
            {
            }

            public function clean(string $path, CleanOptions $options): CleanResult
            {
                return ($this->clean)($path);
            }
        };

        return new class ($cleaner) extends MetadataCleanerService {
            public function __construct(private readonly CleanerInterface $cleaner)
            {
                parent::__construct();
            }

            public function getCleaner(string $type): CleanerInterface
            {
                return $this->cleaner;
            }
        };
    }
}
