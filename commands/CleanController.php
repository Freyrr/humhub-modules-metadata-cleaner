<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\commands;

use humhub\modules\file\models\File;
use humhub\modules\file\models\FileHistory;
use humhub\modules\metadataCleaner\cleaners\CleanResult;
use humhub\modules\metadataCleaner\cleaners\SignedDocumentException;
use humhub\modules\metadataCleaner\Events;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\LogService;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;
use Throwable;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Console commands of the module.
 *
 * Usage:
 *   php yii metadata-cleaner/clean [--dryRun] [--batch=100] [--fromId=0]
 *   php yii metadata-cleaner/purge-log
 *   php yii metadata-cleaner/purge-stats
 */
class CleanController extends Controller
{
    /** Only report what would change, write nothing. */
    public bool $dryRun = false;

    /** Files loaded per query. */
    public int $batch = 100;

    /** Start after this file id, to resume an interrupted run. */
    public int $fromId = 0;

    public $defaultAction = 'purge-log';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'clean' ? ['dryRun', 'batch', 'fromId'] : []);
    }

    public function optionAliases()
    {
        return ['n' => 'dryRun'];
    }

    /**
     * Removes metadata from all stored files and their older versions
     * (version history). Without --dryRun the files are
     * rewritten and this cannot be undone: make a backup of the file storage
     * first. Asks for confirmation unless --interactive=0 is given.
     */
    public function actionClean(): int
    {
        if (!$this->dryRun && !$this->confirm('This rewrites every stored file of the enabled types and cannot be undone. Did you make a backup of the file storage? Continue?')) {
            return ExitCode::OK;
        }
        $module = $this->getModule();
        $service = $module->getCleanerService();
        $log = new LogService($module);
        $counts = ['cleaned' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];
        $lastId = max(0, $this->fromId);

        do {
            $files = File::find()->where(['>', 'id', $lastId])->orderBy(['id' => SORT_ASC])->limit(max(1, $this->batch))->all();
            foreach ($files as $file) {
                $lastId = $file->id;
                $this->cleanVersions($file, $module, $log, $counts);
                try {
                    if (!$file->getStore()->has()) {
                        $counts['skipped']++;
                        continue;
                    }
                    if ($this->dryRun) {
                        $result = $this->dryRunFile($file, $service);
                    } else {
                        $sizeBefore = $file->size !== null ? (int)$file->size : null;
                        $result = Events::cleanStoredFile($file, $module);
                        if ($result->changed) {
                            // Previews were made from the old content.
                            $file->getStore()->delete(null, ['file', FileHistory::VARIANT_PREFIX . '*']);
                        }
                        $log->record($file, $result, LogService::SOURCE_CONSOLE, $sizeBefore);
                    }
                    if ($result->format === null) {
                        $counts['skipped']++;
                    } elseif ($result->changed || ($this->dryRun && $result->hadMetadata())) {
                        $counts['cleaned']++;
                        $this->stdout(sprintf("%s #%d %s\n", $this->dryRun ? 'would clean' : 'cleaned', $file->id, $file->file_name));
                    } else {
                        $counts['unchanged']++;
                    }
                } catch (SignedDocumentException $e) {
                    // Left unchanged on purpose, so that the signature stays valid.
                    $counts['unchanged']++;
                    $this->stdout(sprintf("signed, not modified #%d %s\n", $file->id, $file->file_name));
                    if (!$this->dryRun) {
                        $log->recordFailure($file, (string)$file->file_name, null, $e, MetadataLog::STATUS_PASSED, LogService::SOURCE_CONSOLE);
                    }
                } catch (Throwable $e) {
                    $counts['failed']++;
                    $this->stderr(sprintf("failed #%d %s: %s\n", $file->id, $file->file_name, $e->getMessage()), Console::FG_RED);
                    if (!$this->dryRun) {
                        $log->recordFailure($file, (string)$file->file_name, null, $e, MetadataLog::STATUS_PASSED, LogService::SOURCE_CONSOLE);
                    }
                }
            }
        } while (count($files) > 0);

        $this->stdout(sprintf(
            "\n%s: %d, unchanged: %d, not images or videos: %d, failed: %d. Last file id: %d\n",
            $this->dryRun ? 'Would clean' : 'Cleaned',
            $counts['cleaned'],
            $counts['unchanged'],
            $counts['skipped'],
            $counts['failed'],
            $lastId,
        ), Console::BOLD);

        return $counts['failed'] > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * Deletes log entries older than the retention period.
     */
    public function actionPurgeLog(): int
    {
        $count = (new LogService($this->getModule()))->purgeExpired();
        $this->stdout("Deleted $count log entries.\n");

        return ExitCode::OK;
    }

    /**
     * Deletes monthly statistics buckets older than the retention period.
     */
    public function actionPurgeStats(): int
    {
        $count = MetadataStats::purgeOlderThan($this->getModule()->getStatsRetentionMonths());
        $this->stdout("Deleted $count stats buckets.\n");

        return ExitCode::OK;
    }

    /**
     * Cleans the older versions of a file kept by the version history.
     * Each cleaned version is counted on its own, like a file.
     *
     * @param array<string, int> $counts
     */
    private function cleanVersions(File $file, Module $module, LogService $log, array &$counts): void
    {
        Events::cleanHistoryVersions(
            $file,
            $module,
            function (FileHistory $version, CleanResult $result, ?int $sizeBefore) use ($file, $log, &$counts): void {
                if ($result->format === null) {
                    return;
                }
                if ($result->changed || ($this->dryRun && $result->hadMetadata())) {
                    $counts['cleaned']++;
                    $this->stdout(sprintf("%s #%d %s (older version %d)\n", $this->dryRun ? 'would clean' : 'cleaned', $file->id, $file->file_name, $version->id));
                } else {
                    $counts['unchanged']++;
                }
                if (!$this->dryRun) {
                    $log->record($file, $result, LogService::SOURCE_CONSOLE, $sizeBefore, (int)$version->size);
                }
            },
            function (FileHistory $version, Throwable $e) use ($file, $log, &$counts): void {
                if ($e instanceof SignedDocumentException) {
                    $counts['unchanged']++;
                    $this->stdout(sprintf("signed, not modified #%d %s (older version %d)\n", $file->id, $file->file_name, $version->id));
                } else {
                    $counts['failed']++;
                    $this->stderr(sprintf("failed #%d %s (older version %d): %s\n", $file->id, $file->file_name, $version->id, $e->getMessage()), Console::FG_RED);
                }
                if (!$this->dryRun) {
                    $log->recordFailure($file, (string)$file->file_name, null, $e, MetadataLog::STATUS_PASSED, LogService::SOURCE_CONSOLE, $version->size !== null ? (int)$version->size : null);
                }
            },
            $this->dryRun,
        );
    }

    private function dryRunFile(File $file, MetadataCleanerService $service): CleanResult
    {
        $tmp = Events::copyToTemp($file, $this->getModule());
        if ($tmp === null) {
            return CleanResult::notHandled();
        }
        try {
            return $service->cleanPath($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private function getModule(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('metadata-cleaner');

        return $module;
    }
}
