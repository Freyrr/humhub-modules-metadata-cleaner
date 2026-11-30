<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\unit;

use humhub\modules\file\models\File;
use humhub\modules\metadataCleaner\jobs\BulkCleanJob;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\BulkCleanService;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * The "Existing files" job in the background queue: batches belong to one
 * run, and pausing, resuming or stopping ends the jobs of earlier runs.
 */
class BulkCleanJobTest extends HumHubDbTestCase
{
    protected function _before()
    {
        parent::_before();
        // Something to process.
        $file = new File();
        $file->file_name = 'photo.jpg';
        $file->save();
        $file->setStoredFileContent(file_get_contents(codecept_data_dir('fixtures/plain.jpg')));
    }

    protected function _after()
    {
        $this->service()->stop();
        parent::_after();
    }

    public function testJobOfAnotherRunDoesNothing(): void
    {
        $this->service()->start(true);

        (new BulkCleanJob(['token' => 'not-this-run']))->run();

        $this->assertSame(0, $this->service()->state()['processed']);
    }

    public function testJobProcessesABatch(): void
    {
        $state = $this->service()->start(true);

        (new BulkCleanJob(['token' => $state['token']]))->run();

        $this->assertGreaterThan(0, $this->service()->state()['processed']);
    }

    public function testPausedJobDoesNothingAndResumeStartsANewChain(): void
    {
        $service = $this->service();
        $state = $service->start(true);
        $service->pause();

        (new BulkCleanJob(['token' => $state['token']]))->run();
        $this->assertSame(0, $service->state()['processed'], 'paused');

        $resumed = $service->resume();
        $this->assertNotSame($state['token'], $resumed['token']);
        (new BulkCleanJob(['token' => $state['token']]))->run();
        $this->assertSame(0, $service->state()['processed'], 'job of the paused run');

        (new BulkCleanJob(['token' => $resumed['token']]))->run();
        $this->assertGreaterThan(0, $service->state()['processed']);
    }

    public function testStoppedJobDoesNothing(): void
    {
        $service = $this->service();
        $state = $service->start(true);
        $service->stop();

        (new BulkCleanJob(['token' => $state['token']]))->run();

        $this->assertSame(BulkCleanService::STATUS_IDLE, $service->state()['status']);
        $this->assertSame(0, $service->state()['processed']);
    }

    private function service(): BulkCleanService
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('metadata-cleaner');

        return new BulkCleanService($module);
    }
}
