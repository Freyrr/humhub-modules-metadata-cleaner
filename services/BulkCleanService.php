<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\services;

use humhub\modules\file\models\File;
use humhub\modules\file\models\FileHistory;
use humhub\modules\metadataCleaner\cleaners\CleanResult;
use humhub\modules\metadataCleaner\cleaners\SignedDocumentException;
use humhub\modules\metadataCleaner\Events;
use humhub\modules\metadataCleaner\jobs\BulkCleanJob;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\queue\driver\Instant;
use Throwable;
use Yii;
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
     * @return array{status:string,runId:string,token:string,dryRun:bool,lastId:int,total:int,processed:int,cleaned:int,unchanged:int,skipped:int,failed:int,currentFile:string|null,startedAt:string|null,updatedAt:string|null}
     */
    public function state(): array
    {
        $state = [
            'status' => self::STATUS_IDLE,
            'runId' => '',
            'token' => '',
            'dryRun' => false,
            'lastId' => 0,
            'total' => 0,
            'processed' => 0,
            'cleaned' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'failed' => 0,
            'currentFile' => null,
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
        foreach (['lastId', 'total', 'processed', 'cleaned', 'unchanged', 'skipped', 'failed'] as $key) {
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
            'total' => $total,
            'processed' => 0,
            'cleaned' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'failed' => 0,
            'currentFile' => null,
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
            $state['currentFile'] = null;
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
            $this->dispatch($state);
        }

        return $state;
    }

    /**
     * Processes up to $limit files when the job is running.
     * Safe to call repeatedly; does nothing when paused/idle/done, or when
     * $token is given and does not match the current run.
     *
     * @return array the updated state
     */
    public function process(int $limit = self::CHUNK_SIZE, ?string $token = null): array
    {
        $state = $this->state();
        if ($state['status'] !== self::STATUS_RUNNING || ($token !== null && $state['token'] !== $token)) {
            return $state;
        }

        $files = File::find()
            ->where(['>', 'id', $state['lastId']])
            ->orderBy(['id' => SORT_ASC])
            ->limit(max(1, $limit))
            ->all();

        foreach ($files as $file) {
            $state['lastId'] = (int)$file->id;
            $state['processed']++;
            $state['currentFile'] = (string)$file->file_name;

            try {
                $outcome = $this->processFile($file, (bool)$state['dryRun']);
            } catch (Throwable $e) {
                // A signed document is left unchanged on purpose.
                $outcome = $e instanceof SignedDocumentException ? 'unchanged' : 'failed';
                if (!$state['dryRun']) {
                    (new LogService($this->module))->recordFailure(
                        $file,
                        (string)$file->file_name,
                        null,
                        $e,
                        MetadataLog::STATUS_PASSED,
                        LogService::SOURCE_ADMIN,
                    );
                }
                Events::logFailure(
                    (string)$file->file_name,
                    $e,
                    $state['dryRun'] ? 'existing files job, dry run' : 'existing files job, file kept unchanged',
                );
            }

            $state[$outcome] = ($state[$outcome] ?? 0) + 1;
        }

        if (count($files) < max(1, $limit)) {
            $state['status'] = self::STATUS_DONE;
            $state['currentFile'] = null;
        }

        // The admin may have paused, resumed, stopped or restarted the job
        // while this batch ran: keep that decision.
        $latest = $this->state();
        if ($latest['runId'] !== $state['runId'] || $latest['status'] === self::STATUS_IDLE) {
            return $latest;
        }
        if ($latest['status'] !== self::STATUS_RUNNING || $latest['token'] !== $state['token']) {
            if ($state['status'] !== self::STATUS_DONE) {
                $state['status'] = $latest['status'];
            }
            $state['token'] = $latest['token'];
        }

        $state['updatedAt'] = date('Y-m-d H:i:s');
        $this->save($state);

        return $state;
    }

    /**
     * Cleans (or dry-runs) a single file and returns the outcome bucket:
     * cleaned, unchanged, skipped or failed.
     */
    private function processFile(File $file, bool $dryRun): string
    {
        if (!$file->getStore()->has()) {
            return 'skipped';
        }

        if ($dryRun) {
            $result = $this->dryRunFile($file);
            if ($result->format === null) {
                return 'skipped';
            }

            return $result->hadMetadata() ? 'cleaned' : 'unchanged';
        }

        $sizeBefore = $file->size !== null ? (int)$file->size : null;
        $result = Events::cleanStoredFile($file, $this->module);
        if ($result->changed) {
            // Previews were made from the old content.
            $file->getStore()->delete(null, ['file', FileHistory::VARIANT_PREFIX . '*']);
        }
        (new LogService($this->module))->record($file, $result, LogService::SOURCE_ADMIN, $sizeBefore);

        if ($result->format === null) {
            return 'skipped';
        }

        return $result->changed ? 'cleaned' : 'unchanged';
    }

    private function dryRunFile(File $file): CleanResult
    {
        $tmp = Events::copyToTemp($file, $this->module);
        if ($tmp === null) {
            return CleanResult::notHandled();
        }
        try {
            return $this->module->getCleanerService()->cleanPath($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Queues the next batch, unless the admin page drives the job.
     */
    private function dispatch(array $state): void
    {
        if (self::isPageDriven()) {
            return;
        }
        try {
            Yii::$app->queue->push(new BulkCleanJob(['token' => $state['token']]));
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
