<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\unit;

use humhub\modules\file\components\StorageManager;
use humhub\modules\file\models\File;
use humhub\modules\file\models\FileHistory;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\Events;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\BulkCleanService;
use humhub\modules\metadataCleaner\services\LogService;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Fixes of the code review of December 26, 2026 (version 1.0.12) that need
 * HumHub: an incomplete copy of stored content, log rows of deleted files,
 * the format of files that could not be cleaned.
 */
class CodeReview1012Test extends HumHubDbTestCase
{
    private string $storageClass = '';

    protected function _before()
    {
        parent::_before();
        $this->storageClass = Yii::$app->getModule('file')->storageManagerClass;
    }

    protected function _after()
    {
        Yii::$app->getModule('file')->storageManagerClass = $this->storageClass;
        TruncatingStorageManager::$truncate = false;
        (new BulkCleanService($this->module()))->stop();
        $this->module()->settings->delete('formats');
        parent::_after();
    }

    public function testIncompleteCopyIsNeverWrittenBack(): void
    {
        $file = $this->storedFile('photo.jpg', 'meta-plain.jpg');
        $original = $file->getStore()->getContent();
        Yii::$app->getModule('file')->storageManagerClass = TruncatingStorageManager::class;
        TruncatingStorageManager::$truncate = true;

        try {
            Events::cleanStoredFile(File::findOne($file->id), $this->module());
            $this->fail('No exception for an incomplete copy.');
        } catch (InternalErrorException $e) {
            $this->assertStringContainsString('Incomplete copy', $e->getMessage());
        }

        TruncatingStorageManager::$truncate = false;
        $this->assertSame($original, File::findOne($file->id)->getStore()->getContent());
    }

    public function testIncompleteCopyOfAnOlderVersionIsNeverWrittenBack(): void
    {
        $file = $this->storedFile('photo.jpg', 'plain.jpg');
        $original = file_get_contents(codecept_data_dir('fixtures/meta-plain.jpg'));
        $version = new FileHistory();
        $version->file_id = $file->id;
        $version->hash_sha1 = sha1($original);
        $version->size = strlen($original);
        $this->assertTrue($version->save());
        $file->getStore()->setContent($original, $version->getFileVariantId());
        Yii::$app->getModule('file')->storageManagerClass = TruncatingStorageManager::class;
        TruncatingStorageManager::$truncate = true;

        $errors = [];
        Events::cleanHistoryVersions(
            File::findOne($file->id),
            $this->module(),
            static function () {
            },
            static function ($version, \Throwable $e) use (&$errors) {
                $errors[] = $e;
            },
        );

        TruncatingStorageManager::$truncate = false;
        $this->assertCount(1, $errors);
        $this->assertInstanceOf(InternalErrorException::class, $errors[0]);
        $this->assertSame($original, File::findOne($file->id)->getStore()->getContent($version->getFileVariantId()));
        $version->refresh();
        $this->assertSame(sha1($original), $version->hash_sha1);
    }

    public function testRowOfADeletedFileIsNotLinkedAgain(): void
    {
        $this->module()->settings->set('logMode', Module::LOG_FIELDS);
        $first = new File();
        $first->file_name = 'first.jpg';
        $first->save();
        $first->updateAttributes(['created_by' => 1, 'hash_sha1' => str_repeat('c', 40)]);
        $row = new MetadataLog();
        $row->file_name = 'first.jpg';
        $row->status = MetadataLog::STATUS_CLEANED;
        $row->source = LogService::SOURCE_UPLOAD;
        $row->content_hash = str_repeat('c', 40);
        $row->created_by = 1;
        $row->created_at = date('Y-m-d H:i:s');
        $row->save(false);
        $log = new LogService($this->module());
        $this->assertTrue($log->claimUpload($first));
        $row->refresh();
        $this->assertNull($row->content_hash, 'the hash is cleared once linked');

        // The file is deleted: the foreign key sets file_id back to null.
        $first->delete();
        $row->refresh();
        $this->assertNull($row->file_id);

        // The same content stored again by the same user.
        $second = new File();
        $second->file_name = 'second.jpg';
        $second->save();
        $second->updateAttributes(['created_by' => 1, 'hash_sha1' => str_repeat('c', 40)]);
        $this->assertFalse($log->claimUpload($second), 'the row of the deleted file is not taken');
        $row->refresh();
        $this->assertNull($row->file_id);
        $this->module()->settings->delete('logMode');
    }

    public function testFailureOfTheJobIsCountedWithItsFormat(): void
    {
        $file = $this->storedFile('broken.jpg', 'broken.jpg');
        MetadataStats::deleteAll();
        $service = new BulkCleanService($this->module());
        $service->start(false);
        for ($i = 0; $i < 100 && $service->state()['status'] === BulkCleanService::STATUS_RUNNING; $i++) {
            $service->process();
        }

        $row = MetadataLog::find()->where(['file_id' => $file->id, 'status' => MetadataLog::STATUS_PASSED])->one();
        $this->assertNotNull($row);
        $this->assertSame(FormatDetector::FORMAT_JPEG, $row->format);
        $this->assertTrue(MetadataStats::find()->where(['format' => FormatDetector::FORMAT_JPEG, 'status' => MetadataStats::STATUS_PASSED])->exists());
    }

    public function testLegacyOfficeFileIsCleanedWhenStored(): void
    {
        $file = new File();
        $file->file_name = 'report.doc';
        $file->save();
        $file->setStoredFileContent(file_get_contents(codecept_data_dir('fixtures/meta.doc')));

        $stored = File::findOne($file->id);
        $content = $stored->getStore()->getContent();
        $this->assertStringNotContainsString('Mario Rossi', $content);
        $this->assertSame(sha1($content), $stored->hash_sha1);
        $this->assertSame(strlen($content), (int)$stored->size);
    }

    /**
     * A stored file that keeps its metadata: the module does not clean it
     * when it is stored, like a file stored before the module was enabled.
     */
    private function storedFile(string $name, string $fixture): File
    {
        $settings = $this->module()->settings;
        $settings->set('formats', '');
        try {
            $file = new File();
            $file->file_name = $name;
            $file->save();
            $file->setStoredFileContent(file_get_contents(codecept_data_dir('fixtures/' . $fixture)));
        } finally {
            $settings->delete('formats');
        }

        return $file;
    }

    private function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('metadata-cleaner');

        return $module;
    }
}

/**
 * A storage whose content stream stops half way, as when the disk of the
 * temporary copy is full or a remote storage drops the connection.
 */
class TruncatingStorageManager extends StorageManager
{
    public static bool $truncate = false;

    public function getContentStream(?string $variant = null)
    {
        $stream = parent::getContentStream($variant);
        if (!self::$truncate || !is_resource($stream)) {
            return $stream;
        }
        $content = (string)stream_get_contents($stream);
        fclose($stream);
        $half = fopen('php://temp', 'w+b');
        fwrite($half, substr($content, 0, intdiv(strlen($content), 2)));
        rewind($half);

        return $half;
    }
}
