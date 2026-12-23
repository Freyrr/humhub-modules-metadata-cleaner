<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\unit;

use humhub\modules\file\models\File;
use humhub\modules\file\models\FileHistory;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\jobs\BulkCleanJob;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\BulkCleanService;
use humhub\modules\metadataCleaner\services\LogService;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Updates from earlier versions (settings and job state they saved) and the
 * fixes of the 1.0.11 code review that need HumHub: older versions of files,
 * interrupted files of the existing files job, new versions uploaded by
 * another user.
 */
class UpdateAndReviewFixesTest extends HumHubDbTestCase
{
    private const JOB_SETTING = 'bulkCleanJob';

    protected function _after()
    {
        $this->service()->stop();
        foreach (['formats', 'formatsKnown', 'logMode', 'keepCopyright', 'keepOrientation', 'onError', 'logRetentionDays', 'statsRetentionMonths'] as $key) {
            $this->module()->settings->delete($key);
        }
        parent::_after();
    }

    public function testSettingsSavedByVersion1010AreReadTheSame(): void
    {
        $settings = $this->module()->settings;
        // As ConfigureForm::save() of 1.0.10 wrote them.
        $settings->set('logMode', Module::LOG_FIELDS_AND_VALUES);
        $settings->set('logRetentionDays', 12);
        $settings->set('statsRetentionMonths', 7);
        $settings->set('keepOrientation', 0);
        $settings->set('keepCopyright', 0);
        $settings->set('onError', Module::ON_ERROR_REJECT);
        $settings->set('formats', 'jpeg,png,pdf');
        $module = $this->module();

        $this->assertSame(Module::LOG_FIELDS_AND_VALUES, $module->getLogMode());
        $this->assertSame(12, $module->getLogRetentionDays());
        $this->assertSame(7, $module->getStatsRetentionMonths());
        $this->assertFalse($module->getKeepOrientation());
        $this->assertFalse($module->getKeepCopyright());
        $this->assertSame(Module::ON_ERROR_REJECT, $module->getOnError());
        $this->assertSame(['jpeg', 'png', 'pdf'], $module->getEnabledFormats(), 'no format of 1.0.10 is switched back on');
    }

    public function testFormatsAddedByALaterVersionAreOn(): void
    {
        $module = $this->module();
        // Saved by a version that offered only these formats.
        $module->settings->set('formats', 'jpeg');
        $module->settings->set('formatsKnown', 'jpeg,png');
        $this->assertSame(array_values(array_diff(FormatDetector::ALL_FORMATS, ['png'])), $module->getEnabledFormats());

        $module->setEnabledFormats(['png']);
        $this->assertSame(implode(',', FormatDetector::ALL_FORMATS), $module->settings->get('formatsKnown'));
        $this->assertSame(['png'], $module->getEnabledFormats());
    }

    public function testJobStartedByVersion101GoesOn(): void
    {
        $this->storedFile('photo.jpg', 'meta-plain.jpg');
        // State as saved by 1.0.1: page driven, no token, run id or current file.
        $this->module()->settings->set(self::JOB_SETTING, json_encode([
            'status' => 'running', 'dryRun' => true, 'lastId' => 0, 'total' => 1,
            'processed' => 0, 'cleaned' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0,
            'startedAt' => date('Y-m-d H:i:s'), 'updatedAt' => date('Y-m-d H:i:s'),
        ]));

        $queue = new RecordingQueue();
        $previous = Yii::$app->get('queue', false);
        Yii::$app->set('queue', $queue);
        try {
            $state = $this->service()->resumeLegacyJob();
            $this->assertNotSame('', $state['token']);
            $this->assertCount(1, $queue->jobs, 'the next batch is queued');
            $this->assertSame($state['token'], $queue->jobs[0]->token);
            $this->assertSame($state, $this->service()->resumeLegacyJob(), 'queued once');
            $this->assertCount(1, $queue->jobs);
        } finally {
            Yii::$app->set('queue', $previous);
        }

        (new BulkCleanJob(['token' => $state['token']]))->run();
        $this->assertGreaterThan(0, $this->service()->state()['processed']);
    }

    public function testOlderVersionsAreCleanedByTheJob(): void
    {
        $file = $this->storedFile('photo.jpg', 'plain.jpg');
        $original = file_get_contents(codecept_data_dir('fixtures/meta-plain.jpg'));
        $version = new FileHistory();
        $version->file_id = $file->id;
        $version->hash_sha1 = sha1($original);
        $version->size = strlen($original);
        $this->assertTrue($version->save(), json_encode($version->getErrors()));
        $file->getStore()->setContent($original, $version->getFileVariantId());

        $this->runJob(false);

        $cleaned = $file->getStore()->getContent($version->getFileVariantId());
        $this->assertNotSame($original, $cleaned);
        $version->refresh();
        $this->assertSame(sha1($cleaned), $version->hash_sha1);
        $this->assertSame(strlen($cleaned), (int)$version->size);
        $tmp = tempnam(sys_get_temp_dir(), 'mdct');
        file_put_contents($tmp, $cleaned);
        try {
            $this->assertFalse($this->module()->getCleanerService()->cleanPath($tmp)->hadMetadata(), 'the older version is clean');
        } finally {
            @unlink($tmp);
        }
        $this->assertTrue(MetadataLog::find()->where(['file_id' => $file->id, 'source' => LogService::SOURCE_ADMIN, 'status' => MetadataLog::STATUS_CLEANED])->exists());
    }

    public function testDryRunDoesNotChangeOlderVersions(): void
    {
        $file = $this->storedFile('photo.jpg', 'plain.jpg');
        $original = file_get_contents(codecept_data_dir('fixtures/meta-plain.jpg'));
        $version = new FileHistory();
        $version->file_id = $file->id;
        $version->hash_sha1 = sha1($original);
        $version->size = strlen($original);
        $this->assertTrue($version->save());
        $file->getStore()->setContent($original, $version->getFileVariantId());

        $state = $this->runJob(true);

        $this->assertGreaterThan(0, $state['cleaned'], 'the older version would be cleaned');
        $this->assertSame($original, $file->getStore()->getContent($version->getFileVariantId()));
    }

    public function testInterruptedFileIsSkipped(): void
    {
        $first = $this->storedFile('first.jpg', 'meta-plain.jpg');
        $second = $this->storedFile('second.jpg', 'meta-plain.jpg');
        $firstContent = $first->getStore()->getContent();
        $state = $this->service()->start(false);
        // A process stopped while cleaning the first file.
        $state['lastId'] = (int)$first->id - 1;
        $state['currentId'] = (int)$first->id;
        $this->module()->settings->set(self::JOB_SETTING, json_encode($state));

        $after = $this->runJob(null);

        $this->assertSame(1, $after['failed']);
        $this->assertSame($firstContent, File::findOne($first->id)->getStore()->getContent(), 'the interrupted file is left as it is');
        $this->assertNotSame(file_get_contents(codecept_data_dir('fixtures/meta-plain.jpg')), File::findOne($second->id)->getStore()->getContent(), 'the next file is cleaned');
        $this->assertSame(0, $after['currentId']);
    }

    public function testNewVersionUploadedByAnotherUserIsLinked(): void
    {
        $file = new File();
        $file->file_name = 'shared.jpg';
        $file->save();
        $file->updateAttributes(['created_by' => 1, 'updated_by' => 2, 'hash_sha1' => str_repeat('a', 40)]);
        $row = new MetadataLog();
        $row->file_name = 'shared.jpg';
        $row->status = MetadataLog::STATUS_CLEANED;
        $row->source = LogService::SOURCE_UPLOAD;
        $row->content_hash = str_repeat('a', 40);
        $row->created_by = 2;
        $row->created_at = date('Y-m-d H:i:s');
        $row->save(false);

        $this->assertTrue((new LogService($this->module()))->claimUpload($file));
        $row->refresh();
        $this->assertSame((int)$file->id, (int)$row->file_id);
    }

    public function testUploadOfAnotherUserIsNotLinked(): void
    {
        $file = new File();
        $file->file_name = 'own.jpg';
        $file->save();
        $file->updateAttributes(['created_by' => 1, 'updated_by' => 1, 'hash_sha1' => str_repeat('b', 40)]);
        $row = new MetadataLog();
        $row->file_name = 'other.jpg';
        $row->status = MetadataLog::STATUS_CLEANED;
        $row->source = LogService::SOURCE_UPLOAD;
        $row->content_hash = str_repeat('b', 40);
        $row->created_by = 3;
        $row->created_at = date('Y-m-d H:i:s');
        $row->save(false);

        $this->assertFalse((new LogService($this->module()))->claimUpload($file));
    }

    /**
     * Runs the job (started when $dryRun is not null) until it is done.
     */
    private function runJob(?bool $dryRun): array
    {
        $service = $this->service();
        if ($dryRun !== null) {
            $service->start($dryRun);
        }
        for ($i = 0; $i < 1000; $i++) {
            $state = $service->process();
            if ($state['status'] !== BulkCleanService::STATUS_RUNNING) {
                return $state;
            }
        }
        $this->fail('The job did not end.');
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

    private function service(): BulkCleanService
    {
        return new BulkCleanService($this->module());
    }
}

/**
 * A queue that only records the pushed jobs.
 */
class RecordingQueue extends \yii\queue\Queue
{
    /** @var BulkCleanJob[] */
    public array $jobs = [];

    public function push($job)
    {
        $this->jobs[] = $job;

        return (string)count($this->jobs);
    }

    protected function pushMessage($message, $ttr, $delay, $priority)
    {
        return '0';
    }

    public function status($id)
    {
        return self::STATUS_WAITING;
    }
}
