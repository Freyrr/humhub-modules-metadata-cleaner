<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\jobs;

use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\BulkCleanService;
use humhub\modules\queue\LongRunningActiveJob;
use Throwable;
use Yii;

/**
 * Cleans one batch of existing files in the background queue, then queues
 * the next batch while the "Existing files" job is still running.
 *
 * Each job carries the token of the run it belongs to: once the job is
 * paused, resumed, stopped or restarted, jobs of the earlier run end
 * without doing anything.
 */
class BulkCleanJob extends LongRunningActiveJob
{
    /** Token of the run this job belongs to. */
    public string $token = '';

    /**
     * @inheritdoc
     */
    public function run()
    {
        try {
            $module = Yii::$app->getModule('metadata-cleaner');
            if (!$module instanceof Module) {
                return;
            }
            (new BulkCleanService($module))->processQueued($this->token);
        } catch (Throwable $e) {
            Yii::error($e, 'metadata-cleaner');
        }
    }
}
