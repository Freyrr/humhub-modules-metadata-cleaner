<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\services;

use humhub\modules\file\models\File;
use humhub\modules\file\models\FileHistory;
use humhub\modules\metadataCleaner\cleaners\CleanResult;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\cleaners\SignedDocumentException;
use humhub\modules\metadataCleaner\Events;
use humhub\modules\metadataCleaner\jobs\BulkCleanJob;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\queue\driver\Instant;
use Throwable;
use Yii;
use yii\mutex\Mutex;
use yii\queue\sync\Queue as SyncQueue;

/**
 * Retroactive cleaning of files stored before the module was enabled.
 *
 * The job state lives in the module settings so it survives across
 * requests. The batches run in the HumHub background queue
 * ({@see BulkCleanJob}), so the work goes on when the settings page is
 * closed and large files do not hit web request time limits. When the
 * queue runs jobs inside the web request (synchronous drivers), the admin
 * page drives the job batch by batch through {@see process()} instead.
 */
class BulkCleanService
{
    public const STATUS_IDLE = 'idle';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_DONE = 'done';

    /** Files cleaned per process() call. */
    public const CHUNK_SIZE = 15;

    private const SETTING_KEY = 'bulkCleanJob';

    /** Lock held while a batch runs, so that two batches never run at once. */
    private const MUTEX_NAME = 'metadata-cleaner-bulk-clean';

    /** Seconds before a queued batch that found the lock taken tries again. */
    private const BUSY_RETRY_DELAY = 10;

    /** Whether the last process() call found another batch running. */
    private bool $busy = false;

    /** Seconds without progress after which a queued job counts as stalled. */
    public const STALLED_AFTER = 900;

    public function __construct(private readonly Module $module)
    {
    }

    /**
     * Current job state. Missing or malformed settings yield an idle state.
     *
     * runId changes on every start, token on every start and resume.
     *
     * currentId is the file being cleaned, 0 between files: when a batch
     * finds it set, the process that cleaned it ended unexpectedly.
     *
     * @return array{status:string,runId:string,token:string,dryRun:bool,lastId:int,currentId:int,total:int,processed:int,cleaned:int,unchanged:int,skipped:int,failed:int,startedAt:string|null,updatedAt:string|null}
     */
    public function state(): array
    {
        $state = [
            'status' => self::STATUS_IDLE,
            'runId' => '',
            'token' => '',
            'dryRun' => false,
            'lastId' => 0,
            'currentId' => 0,
            'total' => 0,
            'processed' => 0,
            'cleaned' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'failed' => 0,
            'startedAt' => null,
            'updatedAt' => null,
        ];

        try {
            // Read from the database: the queue worker and the web requests
            // are separate processes and must see each other's changes.
            $saved = json_decode((string)$this->module->settings->getUncached(self::SETTING_KEY, ''), true);
            if (is_array($saved)) {
                foreach ($state as $key => $default) {
                    if (array_key_exists($key, $saved)) {
                        $state[$key] = $saved[$key];
                    }
                }
            }
        } catch (Throwable) {
        }

        $state['dryRun'] = (bool)$state['dryRun'];
        $state['runId'] = (string)$state['runId'];
        $state['token'] = (string)$state['token'];
        foreach (['lastId', 'currentId', 'total', 'processed', 'cleaned', 'unchanged', 'skipped', 'failed'] as $key) {
            $state[$key] = max(0, (int)$state[$key]);
        }
        $state['status'] = in_array($state['status'], [self::STATUS_RUNNING, self::STATUS_PAUSED, self::STATUS_DONE], true)
            ? $state['status'] : self::STATUS_IDLE;

        return $state;
    }

    /**
     * Starts a new run from the first file. An already active job must be
     * stopped first.
     */
    public function start(bool $dryRun): array
    {
        $state = $this->state();
        if (in_array($state['status'], [self::STATUS_RUNNING, self::STATUS_PAUSED], true)) {
            return $state;
        }

        try {
            $total = (int)File::find()->count();
        } catch (Throwable) {
            $total = 0;
        }

        $now = date('Y-m-d H:i:s');
        $state = array_merge($state, [
            'status' => self::STATUS_RUNNING,
            'runId' => self::newToken(),
            'token' => self::newToken(),
            'dryRun' => $dryRun,
            'lastId' => 0,
            'currentId' => 0,
            'total' => $total,
            'processed' => 0,
            'cleaned' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'failed' => 0,
            'startedAt' => $now,
            'updatedAt' => $now,
        ]);
        $this->save($state);
        $this->dispatch($state);

        return $state;
    }

    /**
     * Pauses a running job. The next process() call does nothing until resumed.
     */
    public function pause(): array
    {
        $state = $this->state();
        if ($state['status'] === self::STATUS_RUNNING) {
            $state['status'] = self::STATUS_PAUSED;
            $state['updatedAt'] = date('Y-m-d H:i:s');
            $this->save($state);
        }

        return $state;
    }

    /**
     * Resumes a paused job.
     */
    public function resume(): array
    {
        $state = $this->state();
        if ($state['status'] === self::STATUS_PAUSED) {
            $state['status'] = self::STATUS_RUNNING;
            // Jobs of the paused run still in the queue end without work.
            $state['token'] = self::newToken();
            $state['updatedAt'] = date('Y-m-d H:i:s');
            $this->save($state);
            $this->dispatch($state);
        }

        return $state;
    }

    /**
     * Aborts the job and resets it to idle. Already cleaned files stay cleaned.
     */
    public function stop(): array
    {
        $state = $this->state();
        if (in_array($state['status'], [self::STATUS_RUNNING, self::STATUS_PAUSED, self::STATUS_DONE], true)) {
            $state['status'] = self::STATUS_IDLE;
            $state['updatedAt'] = date('Y-m-d H:i:s');
            $this->save($state);
        }

        return $state;
    }

    /**
     * True when the queue runs jobs inside the current request: the admin
     * page then drives the job batch by batch, as a queued chain would run
     * every batch in a single web request.
     */
    public static function isPageDriven(): bool
    {
        try {
            $queue = Yii::$app->get('queue', false);
        } catch (Throwable) {
            return true;
        }

        return $queue === null || $queue instanceof SyncQueue || $queue instanceof Instant;
    }

    /**
     * True when a queued job has made no progress for a long time, which
     * usually means the HumHub cron jobs (queue worker) are not running.
     */
    public static function isStalled(array $state): bool
    {
        if ($state['status'] !== self::STATUS_RUNNING || self::isPageDriven()) {
            return false;
        }
        $updated = strtotime((string)$state['updatedAt']);

        return $updated !== false && time() - $updated > self::STALLED_AFTER;
    }

    /**
     * Runs one batch for the queued job with the given token and queues
     * the next batch while the job is still running.
     */
    public function processQueued(string $token): array
    {
        $state = $this->process(self::CHUNK_SIZE, $token);
        if ($state['status'] === self::STATUS_RUNNING && $state['token'] === $token) {
            // When another batch still held the lock, try again a bit later.
            $this->dispatch($state, $this->busy ? self::BUSY_RETRY_DELAY : 0);
        }

        return $state;
    }

    /**
     * A job started by version 1.0.1 or earlier, when the admin page drove
     * every batch, has no token and no batch in the queue: after an update
     * made while it was running it would never go on. Queues its next batch.
     * Called by the admin page.
     */
    public function resumeLegacyJob(): array
    {
        $state = $this->state();
        if ($state['status'] === self::STATUS_RUNNING && $state['token'] === '' && !self::isPageDriven()) {
            $state['token'] = self::newToken();
            if ($state['runId'] === '') {
                $state['runId'] = self::newToken();
            }
            $state['updatedAt'] = date('Y-m-d H:i:s');
            $this->save($state);
            $this->dispatch($state);
        }

        return $state;
    }

    /**
     * Processes up to $limit files when the job is running.
     * Safe to call repeatedly; does nothing when paused/idle/done, or when
     * $token is given and does not match the current run, or while another
     * request or worker is processing a batch.
     *
     * The progress is saved before and after each file, so that a file that
     * ends the process (a fatal error) is skipped and counted as failed when
     * the job goes on, instead of stopping it on the same batch for good.
     *
     * @return array the updated state
     */
    public function process(int $limit = self::CHUNK_SIZE, ?string $token = null): array
    {
        $this->busy = false;
        $state = $this->state();
        if ($state['status'] !== self::STATUS_RUNNING || ($token !== null && $state['token'] !== $token)) {
            return $state;
        }
        $mutex = $this->mutex();
        if ($mutex !== null && !$mutex->acquire(self::MUTEX_NAME)) {
            // Another request or worker is processing a batch.
            $this->busy = true;

            return $state;
        }
        try {
            return $this->processLocked($limit, $state);
        } finally {
            $mutex?->release(self::MUTEX_NAME);
        }
    }

    private function processLocked(int $limit, array $state): array
    {
        // Read again: the state may have changed while waiting for the lock.
        $fresh = $this->state();
        if ($fresh['runId'] !== $state['runId'] || $fresh['status'] !== self::STATUS_RUNNING || $fresh['token'] !== $state['token']) {
            return $fresh;
        }
        $state = $fresh;

        if ($state['currentId'] > $state['lastId']) {
            // The process cleaning this file ended before finishing it.
            $state = $this->skipInterruptedFile($state);
        }

        $files = File::find()
            ->where(['>', 'id', $state['lastId']])
            ->orderBy(['id' => SORT_ASC])
            ->limit(max(1, $limit))
            ->all();

        foreach ($files as $file) {
            $state['currentId'] = (int)$file->id;
            if (!$this->saveProgress($state)) {
                return $this->state();
            }

            try {
                $outcome = $this->processFile($file, (bool)$state['dryRun']);
            } catch (Throwable $e) {
                // A signed document is left unchanged on purpose.
                $outcome = $e instanceof SignedDocumentException ? 'unchanged' : 'failed';
                $logId = null;
                if (!$state['dryRun']) {
                    $logId = (new LogService($this->module))->recordFailure(
                        $file,
                        (string)$file->file_name,
                        Events::detectStoredFormat($file),
                        $e,
                        MetadataLog::STATUS_PASSED,
                        LogService::SOURCE_ADMIN,
                    );
                }
                Events::logFailure(
                    $e,
                    $state['dryRun'] ? 'existing files job, dry run' : 'existing files job, file kept unchanged',
                    $logId,
                    (int)$file->id,
                );
            }

            $state['lastId'] = (int)$file->id;
            $state['currentId'] = 0;
            $state['processed']++;
            $state[$outcome] = ($state[$outcome] ?? 0) + 1;
        }

        if (count($files) < max(1, $limit)) {
            $state['status'] = self::STATUS_DONE;
        }
        $this->saveProgress($state);

        return $this->state();
    }

    /**
     * Saves the progress of the current run, keeping what the admin decided
     * meanwhile (pause, resume, stop, restart).
     *
     * @return bool false when the run was stopped or replaced: stop working
     */
    private function saveProgress(array $state): bool
    {
        $latest = $this->state();
        if ($latest['runId'] !== $state['runId'] || $latest['status'] === self::STATUS_IDLE) {
            return false;
        }
        if ($latest['status'] !== self::STATUS_RUNNING || $latest['token'] !== $state['token']) {
            if ($state['status'] !== self::STATUS_DONE) {
                $state['status'] = $latest['status'];
            }
            $state['token'] = $latest['token'];
        }
        $state['updatedAt'] = date('Y-m-d H:i:s');
        $this->save($state);

        return true;
    }

    /**
     * Counts the file whose cleaning never ended as failed and moves past it.
     * Its content was not changed: the cleaned copy only replaces it once
     * complete.
     */
    private function skipInterruptedFile(array $state): array
    {
        $id = $state['currentId'];
        $error = new InternalErrorException('The cleaning of this file ended unexpectedly (for example a fatal error or a time limit); the file was skipped.');
        $file = File::findOne(['id' => $id]);
        $logId = null;
        if ($file !== null && !$state['dryRun']) {
            $logId = (new LogService($this->module))->recordFailure(
                $file,
                (string)$file->file_name,
                Events::detectStoredFormat($file),
                $error,
                MetadataLog::STATUS_PASSED,
                LogService::SOURCE_ADMIN,
            );
        }
        Events::logFailure($error, 'existing files job, file skipped', $logId, $id);

        $state['lastId'] = $id;
        $state['currentId'] = 0;
        $state['processed']++;
        $state['failed']++;
        $this->saveProgress($state);

        return $state;
    }

    private function mutex(): ?Mutex
    {
        try {
            $mutex = Yii::$app->get('mutex', false);
        } catch (Throwable) {
            return null;
        }

        return $mutex instanceof Mutex ? $mutex : null;
    }

    /**
     * Cleans (or dry-runs) a single file and its older versions, and returns
     * the outcome bucket: cleaned, unchanged, skipped or failed.
     */
    private function processFile(File $file, bool $dryRun): string
    {
        $versions = $this->processVersions($file, $dryRun);

        if (!$file->getStore()->has()) {
            return $versions ?? 'skipped';
        }

        if ($dryRun) {
            $result = Events::dryRunStored($file, $this->module);
            if ($result->format === null) {
                return $versions ?? 'skipped';
            }

            return $result->hadMetadata() || $versions === 'cleaned' ? 'cleaned' : 'unchanged';
        }

        $sizeBefore = $file->size !== null ? (int)$file->size : null;
        $result = Events::cleanStoredFile($file, $this->module);
        if ($result->changed) {
            // Previews were made from the old content.
            $file->getStore()->delete(null, ['file', FileHistory::VARIANT_PREFIX . '*']);
        }
        (new LogService($this->module))->record($file, $result, LogService::SOURCE_ADMIN, $sizeBefore);

        if ($result->format === null) {
            return $versions ?? 'skipped';
        }

        return $result->changed || $versions === 'cleaned' ? 'cleaned' : 'unchanged';
    }

    /**
     * Cleans the older versions of a file (version history). A version that
     * cannot be cleaned is logged and kept unchanged; it does not stop the
     * file itself from being cleaned.
     *
     * @return string|null cleaned or unchanged, null when the file has no version of a handled format
     */
    private function processVersions(File $file, bool $dryRun): ?string
    {
        $outcome = null;
        $log = new LogService($this->module);
        Events::cleanHistoryVersions(
            $file,
            $this->module,
            function (FileHistory $version, CleanResult $result, ?int $sizeBefore) use ($file, $dryRun, $log, &$outcome): void {
                if ($result->format === null) {
                    return;
                }
                if ($dryRun ? $result->hadMetadata() : $result->changed) {
                    $outcome = 'cleaned';
                } else {
                    $outcome ??= 'unchanged';
                }
                if (!$dryRun) {
                    $log->record($file, $result, LogService::SOURCE_ADMIN, $sizeBefore, (int)$version->size);
                }
            },
            function (FileHistory $version, Throwable $e) use ($file, $dryRun, $log): void {
                $logId = null;
                if (!$dryRun) {
                    $logId = $log->recordFailure($file, (string)$file->file_name, Events::detectStoredFormat($file, $version->getFileVariantId()), $e, MetadataLog::STATUS_PASSED, LogService::SOURCE_ADMIN, $version->size !== null ? (int)$version->size : null);
                }
                Events::logFailure($e, $dryRun ? 'existing files job, older version, dry run' : 'existing files job, older version kept unchanged', $logId, (int)$file->id);
            },
            $dryRun,
        );

        return $outcome;
    }

    /**
     * Queues the next batch, unless the admin page drives the job.
     */
    private function dispatch(array $state, int $delay = 0): void
    {
        if (self::isPageDriven()) {
            return;
        }
        try {
            $queue = Yii::$app->queue;
            if ($delay > 0 && $queue instanceof \yii\queue\Queue) {
                $queue = $queue->delay($delay);
            }
            $queue->push(new BulkCleanJob(['token' => $state['token']]));
        } catch (Throwable $e) {
            Yii::error($e, 'metadata-cleaner');
        }
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(8));
    }

    private function save(array $state): void
    {
        try {
            $this->module->settings->set(self::SETTING_KEY, json_encode($state));
        } catch (Throwable $e) {
            Yii::error($e, 'metadata-cleaner');
        }
    }
}
