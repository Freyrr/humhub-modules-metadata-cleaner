<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\unit;

use humhub\modules\file\models\File;
use humhub\modules\file\models\FileHistory;
use humhub\modules\metadataCleaner\Events;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataLogSearch;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\BulkCleanService;
use humhub\modules\metadataCleaner\services\LogService;
use humhub\modules\post\models\Post;
use humhub\modules\user\models\User;
use metadataCleaner\ModuleErrorLog;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Runs every database query of the module against the HumHub version under
 * test: writing and linking log entries, statistics, the activity list with
 * each filter and sort order, the permission check of the entries, the
 * existing files job with older versions of files, and the daily clean-up.
 *
 * The module catches database errors so that uploads keep working, so each
 * test also checks that nothing was written to the error log: a query
 * broken by a schema change of HumHub would otherwise go unnoticed.
 */
class DatabaseQueriesTest extends HumHubDbTestCase
{
    private ModuleErrorLog $errors;

    protected function _before()
    {
        parent::_before();
        (new \ReflectionProperty(Events::class, 'handledUploads'))->setValue(null, []);
        MetadataLog::deleteAll();
        MetadataStats::deleteAll();
        $this->module()->settings->set('logMode', Module::LOG_FIELDS_AND_VALUES);
        $this->errors = ModuleErrorLog::start();
    }

    protected function _after()
    {
        $this->errors->stop();
        (new BulkCleanService($this->module()))->stop();
        foreach (['logMode', 'logRetentionDays', 'statsRetentionMonths'] as $key) {
            $this->module()->settings->delete($key);
        }
        parent::_after();
    }

    public function testStoredFileIsLoggedAndCounted(): void
    {
        $file = $this->storedFile('photo.jpg', 'meta-plain.jpg');

        $log = MetadataLog::findOne(['file_id' => $file->id]);
        $this->assertNotNull($log, 'the cleaned file is logged');
        $this->assertSame(MetadataLog::STATUS_CLEANED, $log->status);
        $this->assertNotSame([], $log->getMetadataMap());
        $this->assertSame((int)$file->size, (int)$log->size_after);
        $this->assertSame((string)$file->guid, (string)$log->file_guid);
        $this->assertSame(sha1($file->getStore()->getContent()), File::findOne($file->id)->hash_sha1, 'HumHub hash updated');
        $this->assertSame(1, (int)MetadataStats::find()->where(['year_month' => date('Y-m'), 'status' => MetadataStats::STATUS_CLEANED])->sum('total'));

        // A second file goes into the same monthly bucket.
        $this->storedFile('photo2.jpg', 'meta-plain.jpg');
        $this->assertSame(2, (int)MetadataStats::find()->where(['year_month' => date('Y-m'), 'status' => MetadataStats::STATUS_CLEANED])->sum('total'));
        $this->assertNoErrors();
    }

    public function testFailureAndUploadRowsAreWrittenAndLinked(): void
    {
        $service = new LogService($this->module());
        $id = $service->recordFailure(null, 'broken.jpg', 'jpeg', new \RuntimeException('Damaged'), MetadataLog::STATUS_REJECTED, LogService::SOURCE_UPLOAD, 123, str_repeat('c', 40));
        $this->assertNotNull($id);
        $row = MetadataLog::findOne($id);
        $this->assertSame('Damaged', $row->error);
        $this->assertSame(1, (int)MetadataStats::find()->where(['status' => MetadataStats::STATUS_REJECTED])->sum('total'));

        $file = new File();
        $file->file_name = 'linked.jpg';
        $file->save();
        $file->updateAttributes(['hash_sha1' => str_repeat('d', 40), 'created_by' => 1]);
        $upload = new MetadataLog();
        $upload->file_name = 'linked.jpg';
        $upload->status = MetadataLog::STATUS_CLEANED;
        $upload->source = LogService::SOURCE_UPLOAD;
        $upload->content_hash = str_repeat('d', 40);
        $upload->created_by = 1;
        $upload->created_at = date('Y-m-d H:i:s');
        $this->assertTrue($upload->save(false));
        $this->assertTrue($service->claimUpload($file));
        $upload->refresh();
        $this->assertSame((int)$file->id, (int)$upload->file_id);
        $this->assertNoErrors();
    }

    public function testActivityListRunsWithEveryFilterAndSortOrder(): void
    {
        // Searching by name only finds files the viewer may see: attach them to a post.
        self::becomeUser('Admin');
        $post = Post::findOne(['id' => 1]);
        $post->fileManager->attach($this->storedFile('holiday.jpg', 'meta-plain.jpg'));
        $post->fileManager->attach($this->storedFile('scan.png', 'meta.png'));
        $admin = User::findOne(['id' => 1]);

        foreach (['', 'id', '-id', 'created_at', '-created_at', 'status', '-status', 'format', '-format', 'size_before', '-size_before'] as $sort) {
            foreach ([[], ['status' => 'cleaned'], ['format' => 'jpeg'], ['source' => LogService::SOURCE_STORED], ['file_name' => 'holiday']] as $filter) {
                $params = ['MetadataLogSearch' => $filter];
                if ($sort !== '') {
                    $params['sort'] = $sort;
                }
                Yii::$app->request->setQueryParams($params);
                $search = new MetadataLogSearch();
                $provider = $search->search($params, $admin);
                $models = $provider->getModels();
                $label = json_encode($params);
                if (isset($filter['file_name'])) {
                    $this->assertCount(1, $models, $label);
                } elseif (isset($filter['format'])) {
                    $this->assertCount(1, $models, $label);
                } else {
                    $this->assertCount(2, $models, $label);
                }
                foreach ($models as $log) {
                    $log->accessFor($admin);
                    $log->getMetadataFieldNames();
                }
            }
        }
        Yii::$app->request->setQueryParams([]);
        $this->assertNoErrors();
    }

    public function testOwnersOfFilesAreLoadedForThePermissionCheck(): void
    {
        self::becomeUser('Admin');
        $file = $this->storedFile('attached.jpg', 'meta-plain.jpg');
        $post = Post::findOne(['id' => 1]);
        $post->fileManager->attach($file);
        $logs = MetadataLog::find()->with(['createdBy', 'file'])->all();

        MetadataLog::preloadOwners($logs);
        foreach ($logs as $log) {
            $this->assertTrue($log->isVisibleTo(User::findOne(['id' => 1])), 'admin sees the file of the post');
        }
        $this->assertNoErrors();
    }

    public function testStatisticsSummaryAndCleanUp(): void
    {
        MetadataStats::record('jpeg', MetadataStats::STATUS_CLEANED, 100);
        MetadataStats::record('jpeg', MetadataStats::STATUS_CLEANED, 50);
        MetadataStats::record(null, MetadataStats::STATUS_PASSED);
        $old = new MetadataStats();
        $old->year_month = '2001-01';
        $old->format = 'png';
        $old->status = MetadataStats::STATUS_CLEAN;
        $old->total = 4;
        $old->bytes_saved = 0;
        $this->assertTrue($old->save(false));

        $summary = MetadataStats::summary();
        $this->assertSame(7, $summary['total']);
        $this->assertSame(150, $summary['bytesSaved']);
        $this->assertSame(2, $summary['byFormat']['jpeg']['cleaned']);

        $oldLog = new MetadataLog();
        $oldLog->file_name = 'old.jpg';
        $oldLog->status = MetadataLog::STATUS_CLEANED;
        $oldLog->source = LogService::SOURCE_STORED;
        $oldLog->created_at = '2001-01-01 00:00:00';
        $this->assertTrue($oldLog->save(false));

        // The daily cron job purges both.
        Events::onCronDailyRun(new \yii\base\Event());
        $this->assertNull(MetadataLog::findOne($oldLog->id));
        $this->assertNull(MetadataStats::findOne($old->id));
        $this->assertSame(3, MetadataStats::summary()['total']);
        $this->assertNoErrors();
    }

    public function testExistingFilesJobWithOlderVersions(): void
    {
        $this->module()->settings->set('formats', '');
        try {
            $file = new File();
            $file->file_name = 'versioned.jpg';
            $file->save();
            $file->setStoredFileContent(file_get_contents(codecept_data_dir('fixtures/meta-plain.jpg')));
        } finally {
            $this->module()->settings->delete('formats');
        }
        $original = file_get_contents(codecept_data_dir('fixtures/meta-plain.jpg'));
        $version = new FileHistory();
        $version->file_id = $file->id;
        $version->hash_sha1 = sha1($original);
        $version->size = strlen($original);
        $this->assertTrue($version->save(), json_encode($version->getErrors()));
        $file->getStore()->setContent($original, $version->getFileVariantId());

        $service = new BulkCleanService($this->module());
        $state = $service->start(false);
        for ($i = 0; $i < 100 && $state['status'] === BulkCleanService::STATUS_RUNNING; $i++) {
            $state = $service->process();
        }
        $this->assertSame(BulkCleanService::STATUS_DONE, $state['status']);
        $this->assertSame(0, $state['failed']);
        $this->assertGreaterThanOrEqual(1, $state['cleaned']);
        $version->refresh();
        $this->assertNotSame(sha1($original), $version->hash_sha1);
        $this->assertSame(sha1($file->getStore()->getContent()), File::findOne($file->id)->hash_sha1);
        $this->assertTrue(MetadataLog::find()->where(['file_id' => $file->id, 'source' => LogService::SOURCE_ADMIN])->exists());
        $this->assertNoErrors();
    }

    private function assertNoErrors(): void
    {
        $this->assertSame([], $this->errors->stop(), 'errors logged by the module');
        $this->errors = ModuleErrorLog::start();
    }

    private function storedFile(string $name, string $fixture): File
    {
        $file = new File();
        $file->file_name = $name;
        $file->save();
        $file->setStoredFileContent(file_get_contents(codecept_data_dir('fixtures/' . $fixture)));

        return File::findOne($file->id);
    }

    private function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('metadata-cleaner');

        return $module;
    }
}
