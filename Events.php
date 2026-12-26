<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner;

use humhub\helpers\Html;
use humhub\modules\file\models\File;
use humhub\modules\file\models\FileHistory;
use humhub\modules\file\models\FileUpload;
use humhub\modules\metadataCleaner\cleaners\CleanerException;
use humhub\modules\metadataCleaner\cleaners\CleanResult;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\cleaners\SignedDocumentException;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\modules\metadataCleaner\services\LogService;
use Throwable;
use Yii;
use yii\base\Event;
use yii\web\UploadedFile;

/**
 * Event handlers.
 *
 * Files are cleaned in two places:
 * 1. after a FileUpload is validated, on the uploaded temporary file;
 * 2. after any new file content is stored (API, imports, other modules...),
 *    as a safety net.
 *
 * Cleaning errors are caught. On upload, depending on the "onError" setting,
 * the file is then either passed to HumHub unchanged (default) or rejected
 * with a validation error. Stored files are never rejected or deleted: when
 * their content cannot be cleaned it is kept unchanged and the error logged.
 * Files are only ever replaced atomically, so a failure never leaves a
 * half-written file behind.
 */
class Events
{
    /** Seconds an upload request gets for cleaning, at least. */
    private const MIN_TIME_LIMIT = 300;

    /**
     * SHA1 of upload contents already handled by onFileUploadAfterValidate
     * in this request, so the stored-file event does not clean them again.
     * The log rows are written at validate time and linked to the File by
     * LogService::claimUpload().
     *
     * @var array<string, true>
     */
    private static array $handledUploads = [];

    /**
     * Objects already handled, so that a handler registered twice for the
     * same event (as happens in some test setups) does not count or log a
     * file twice. Uploads map to true, stored files to the content hash
     * that was handled.
     */
    private static ?\WeakMap $handled = null;

    /**
     * Uploads left uncleaned by a technical error, by content hash. The
     * user is warned only once HumHub has stored the file: when HumHub
     * fails the upload itself, its own error message is enough.
     *
     * @var array<string, string> hash => file name
     */
    private static array $pendingWarnings = [];

    private static function handledMap(): \WeakMap
    {
        return self::$handled ??= new \WeakMap();
    }

    public static function onFileUploadAfterValidate(Event $event): void
    {
        // No error of this module may ever break an upload or the caller:
        // whatever escapes the handler is logged and the file stays as it is.
        try {
            self::fileUploadAfterValidate($event);
        } catch (Throwable $e) {
            try {
                Yii::error($e, 'metadata-cleaner');
            } catch (Throwable) {
            }
            $file = $event->sender;
            if ($file instanceof FileUpload) {
                self::queueWarning($file);
            }
        }
    }

    private static function fileUploadAfterValidate(Event $event): void
    {
        $file = $event->sender;
        if (!$file instanceof FileUpload || $file->hasErrors() || !$file->uploadedFile instanceof UploadedFile) {
            return;
        }
        if (isset(self::handledMap()[$file])) {
            return;
        }
        self::handledMap()[$file] = true;
        try {
            $module = self::getModule();
        } catch (Throwable $e) {
            Yii::error($e, 'metadata-cleaner');
            return;
        }
        if ($module === null) {
            return;
        }

        try {
            // Cleaning a large video can take a while: give the request
            // time for it rather than letting it end with a fatal timeout.
            $timeLimit = (int)ini_get('max_execution_time');
            if ($timeLimit > 0) {
                @set_time_limit(max($timeLimit, self::MIN_TIME_LIMIT));
            }
            $path = $file->uploadedFile->tempName;
            $sizeBefore = (int)@filesize($path);
            $result = $module->getCleanerService()->cleanPath($path);
            if ($result->format === null) {
                return;
            }
            clearstatcache(true, $path);
            $size = (int)filesize($path);
            $file->uploadedFile->size = $size;
            $file->size = $size;
            $hash = (string)sha1_file($path);
            self::$handledUploads[$hash] = true;
            (new LogService($module))->recordUpload($file, $result, $sizeBefore, $size, $hash);
        } catch (Throwable $e) {
            // Only a file the cleaners cannot handle is rejected. A signed
            // document is a valid file that must stay unchanged, and an
            // error of the module or the server is never the user's fault:
            // in both cases the file is stored as it was uploaded.
            $reject = $module->getOnError() === Module::ON_ERROR_REJECT && self::isUncleanableFile($e);
            if ($reject) {
                $file->addError('uploadedFile', self::rejectMessage((string)$file->file_name));
            }
            if (!$reject && !$e instanceof SignedDocumentException && !self::isUncleanableFile($e)) {
                self::queueWarning($file);
            }
            $logId = null;
            try {
                $format = self::detectFormat($file->uploadedFile->tempName);
                if ($reject) {
                    $logId = (new LogService($module))->recordFailure(null, (string)$file->file_name, $format, $e, MetadataLog::STATUS_REJECTED, LogService::SOURCE_UPLOAD, (int)@filesize($file->uploadedFile->tempName));
                } else {
                    $hash = (string)sha1_file($file->uploadedFile->tempName);
                    self::$handledUploads[$hash] = true;
                    $logId = (new LogService($module))->recordFailure(null, (string)$file->file_name, $format, $e, MetadataLog::STATUS_PASSED, LogService::SOURCE_UPLOAD, (int)@filesize($file->uploadedFile->tempName), $hash);
                }
            } catch (Throwable $logError) {
                Yii::error($logError, 'metadata-cleaner');
            }
            self::logFailure($e, $reject ? 'upload rejected' : 'upload kept unchanged', $logId, null);
        }
    }

    public static function onAfterNewStoredFile(Event $event): void
    {
        // No error of this module may ever break an upload or the caller:
        // whatever escapes the handler is logged and the file stays as it is.
        try {
            self::afterNewStoredFile($event);
        } catch (Throwable $e) {
            try {
                Yii::error($e, 'metadata-cleaner');
            } catch (Throwable) {
            }
        }
    }

    private static function afterNewStoredFile(Event $event): void
    {
        $file = $event->sender;
        if (!$file instanceof File) {
            return;
        }
        try {
            $module = self::getModule();
        } catch (Throwable $e) {
            Yii::error($e, 'metadata-cleaner');
            return;
        }
        if ($module === null) {
            return;
        }

        $hash = (string)$file->hash_sha1;
        if (isset(self::$pendingWarnings[$hash])) {
            self::warnTechnicalError(self::$pendingWarnings[$hash]);
            unset(self::$pendingWarnings[$hash]);
        }
        if ((self::handledMap()[$file] ?? null) === $hash) {
            return;
        }
        $seen = isset(self::$handledUploads[$hash]);
        unset(self::$handledUploads[$hash]);
        self::handledMap()[$file] = $hash;
        $log = new LogService($module);
        if ($seen) {
            // The upload was cleaned in this request: link its log row.
            $log->claimUpload($file);
            return;
        }
        if ($log->claimUpload($file)) {
            // The upload was cleaned in an earlier request and is already clean.
            return;
        }

        $sizeBefore = $file->size !== null ? (int)$file->size : null;
        try {
            $result = self::cleanStoredFile($file, $module);
        } catch (Throwable $e) {
            // Never reject or delete here: this event also runs when another
            // module (file versions, online editors, the REST API) replaces
            // the content of an existing file, and deleting it would destroy
            // the user's file with all its versions. The content is kept as
            // stored and the failure is logged.
            $logId = (new LogService($module))->recordFailure(
                $file,
                (string)$file->file_name,
                self::detectStoredFormat($file),
                $e,
                MetadataLog::STATUS_PASSED,
                LogService::SOURCE_STORED,
            );
            self::logFailure($e, 'stored file kept unchanged', $logId, $file->id !== null ? (int)$file->id : null);
            self::handledMap()[$file] = (string)$file->hash_sha1;
            return;
        }

        (new LogService($module))->record($file, $result, LogService::SOURCE_STORED, $sizeBefore);
        self::handledMap()[$file] = (string)$file->hash_sha1;
    }

    /**
     * Cleans the stored original of a file and updates its hash and size.
     * Works on any HumHub storage: the content is copied to a local temporary
     * file, cleaned there, and written back only when it changed.
     *
     * @throws CleanerException
     */
    public static function cleanStoredFile(File $file, Module $module): CleanResult
    {
        $hashBefore = self::storedHash($file);
        $tmp = self::copyToTemp($file, $module);
        if ($tmp === null) {
            return CleanResult::notHandled();
        }
        // The original content, to write back when storing the cleaned
        // content fails half way (the storage does not replace atomically).
        $original = $tmp . '.orig';
        if (!@link($tmp, $original) && !@copy($tmp, $original)) {
            @unlink($tmp);
            throw new InternalErrorException('Cannot keep a copy of the original file.');
        }
        try {
            $result = $module->getCleanerService()->cleanPath($tmp);
            if ($result->changed && self::replacedMeanwhile($file, $hashBefore, (int)filesize($original))) {
                // Another request (a new version, an online editor, the REST
                // API) stored new content while this one was being cleaned,
                // which can take a while for large videos. Writing now would
                // put the old content back: leave the new one, whose own
                // "new stored file" event cleans it.
                Yii::info(sprintf('File id %d was replaced while it was being cleaned; the new content is left as it is.', (int)$file->id), 'metadata-cleaner');

                return CleanResult::notHandled();
            }
            if ($result->changed) {
                try {
                    $file->getStore()->setByPath($tmp);
                    $file->updateAttributes([
                        'hash_sha1' => sha1_file($tmp),
                        'size' => filesize($tmp),
                    ]);
                } catch (Throwable $e) {
                    try {
                        $file->getStore()->setByPath($original);
                    } catch (Throwable $restoreError) {
                        Yii::error($restoreError, 'metadata-cleaner');
                    }
                    throw new InternalErrorException('Cannot store the cleaned file; the original was written back: ' . $e->getMessage(), 0, $e);
                }
            }

            return $result;
        } finally {
            @unlink($tmp);
            @unlink($original);
        }
    }

    /**
     * Cleans the older versions of a file kept by the HumHub version history
     * (FileHistory, for example the versions of the Files module) and
     * updates their hash and size. They are only cleaned by the existing
     * files job and the console command: a new version is cleaned when it
     * is stored, before it can become an older one.
     *
     * Each version is handled on its own: an error leaves that version
     * unchanged and is passed to $onError, the other versions are cleaned.
     *
     * @param callable(FileHistory, CleanResult, int|null): void $onResult called for each version handled
     * @param callable(FileHistory, Throwable): void $onError called for each version that could not be cleaned
     * @param bool $dryRun only report what would change
     */
    public static function cleanHistoryVersions(File $file, Module $module, callable $onResult, callable $onError, bool $dryRun = false): void
    {
        if ($file->id === null) {
            return;
        }
        /** @var FileHistory[] $versions */
        $versions = FileHistory::find()->where(['file_id' => $file->id])->orderBy(['id' => SORT_ASC])->all();
        foreach ($versions as $version) {
            try {
                $variant = $version->getFileVariantId();
                if (!$file->getStore()->has($variant)) {
                    continue;
                }
                $sizeBefore = $version->size !== null ? (int)$version->size : null;
                $result = $dryRun
                    ? self::dryRunStored($file, $module, $variant)
                    : self::cleanStoredVariant($file, $module, $variant, $version);
                $onResult($version, $result, $sizeBefore);
            } catch (Throwable $e) {
                $onError($version, $e);
            }
        }
    }

    /**
     * Cleans a copy of stored content without writing anything back.
     *
     * @param string|null $variant null for the current content
     */
    public static function dryRunStored(File $file, Module $module, ?string $variant = null): CleanResult
    {
        $tmp = self::copyToTemp($file, $module, $variant);
        if ($tmp === null) {
            return CleanResult::notHandled();
        }
        try {
            return $module->getCleanerService()->cleanPath($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Cleans one stored older version of a file and updates its history entry.
     */
    private static function cleanStoredVariant(File $file, Module $module, string $variant, FileHistory $version): CleanResult
    {
        $tmp = self::copyToTemp($file, $module, $variant);
        if ($tmp === null) {
            return CleanResult::notHandled();
        }
        $original = $tmp . '.orig';
        if (!@link($tmp, $original) && !@copy($tmp, $original)) {
            @unlink($tmp);
            throw new InternalErrorException('Cannot keep a copy of the original file.');
        }
        try {
            $result = $module->getCleanerService()->cleanPath($tmp);
            if ($result->changed) {
                try {
                    $file->getStore()->setByPath($tmp, $variant);
                    $version->updateAttributes([
                        'hash_sha1' => sha1_file($tmp),
                        'size' => filesize($tmp),
                    ]);
                } catch (Throwable $e) {
                    try {
                        $file->getStore()->setByPath($original, $variant);
                    } catch (Throwable $restoreError) {
                        Yii::error($restoreError, 'metadata-cleaner');
                    }
                    throw new InternalErrorException('Cannot store the cleaned version; the original was written back: ' . $e->getMessage(), 0, $e);
                }
            }

            return $result;
        } finally {
            @unlink($tmp);
            @unlink($original);
        }
    }

    /**
     * Hash of the stored content as recorded in the database now, not the
     * one of the (possibly old) model in memory.
     */
    private static function storedHash(File $file): ?string
    {
        if ($file->id === null) {
            return null;
        }
        $hash = File::find()->select('hash_sha1')->where(['id' => $file->id])->scalar();

        return $hash === false || $hash === null ? null : (string)$hash;
    }

    /**
     * Whether the stored content changed since it was copied for cleaning:
     * the hash in the database (updated by HumHub after storing new
     * content) or the size of the stored file differ. The size is only
     * compared when the storage manager offers fileSize(), which is not part
     * of StorageManagerInterface; otherwise the hash check alone decides.
     */
    private static function replacedMeanwhile(File $file, ?string $hashBefore, int $sizeBefore): bool
    {
        if ($file->id === null) {
            return false;
        }
        if (self::storedHash($file) !== $hashBefore) {
            return true;
        }
        $store = $file->getStore();
        clearstatcache();

        if (!$store->has()) {
            return true;
        }

        return method_exists($store, 'fileSize') && (int)$store->fileSize() !== $sizeBefore;
    }

    /**
     * Copies the stored content of a file to a local temporary file.
     *
     * The first bytes of the stream are enough to tell the format of every
     * file the module cleans: when they can be read and the format is not a
     * handled one, the copy is skipped and null is returned. When they
     * cannot be read, the whole content is copied and the detection runs on
     * the temporary file as before.
     *
     * @param string|null $variant stored variant to copy, null for the current content
     * @return string|null path of the temporary file, or null when the copy was skipped
     * @throws CleanerException
     */
    public static function copyToTemp(File $file, Module $module, ?string $variant = null): ?string
    {
        $in = $file->getStore()->getContentStream($variant);
        if (!is_resource($in)) {
            throw new InternalErrorException('Cannot read file.');
        }
        $head = @stream_get_contents($in, 64);
        if (is_string($head)) {
            $format = FormatDetector::detectFromBytes($head);
            $enabled = $module->getEnabledFormats();
            if ($format === FormatDetector::FORMAT_TIFF) {
                // A TIFF header can also begin a DNG (the raw group) or an
                // unhandled camera RAW: the full detection reads the tags.
                $enabled = in_array(FormatDetector::FORMAT_TIFF, $enabled, true)
                    || in_array(FormatDetector::FORMAT_RAW, $enabled, true);
            } else {
                $enabled = $format !== null && in_array($format, $enabled, true);
            }
            // An XML file needs more bytes to tell an SVG apart; the others
            // are decided for good on these 64 bytes.
            $maybeSvg = $format === null && FormatDetector::looksLikeXml($head);
            if (!$enabled && !$maybeSvg) {
                fclose($in);

                return null;
            }
        } else {
            @fseek($in, 0);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'mdc');
        if ($tmp === false) {
            fclose($in);
            throw new InternalErrorException('Cannot create temporary file.');
        }
        $out = fopen($tmp, 'wb');
        if ($out === false) {
            fclose($in);
            @unlink($tmp);
            throw new InternalErrorException('Cannot open temporary file.');
        }
        $complete = true;
        $copied = 0;
        if (is_string($head) && $head !== '') {
            $written = @fwrite($out, $head);
            $complete = $written === strlen($head);
            $copied = (int)$written;
        }
        if ($complete) {
            $count = @stream_copy_to_stream($in, $out);
            $copied += (int)$count;
            $complete = $count !== false && feof($in);
        }
        $complete = @fflush($out) && $complete;
        $complete = @fclose($out) && $complete;
        fclose($in);
        $expected = self::storedSize($file, $variant);
        clearstatcache(true, $tmp);
        if (!$complete || ($expected !== null && ($copied !== $expected || (int)@filesize($tmp) !== $expected))) {
            // A copy cut short (temporary disk full, storage interrupted)
            // could look like a valid file and be "cleaned": writing it back
            // would store a truncated file. The stored content is left as it is.
            @unlink($tmp);
            throw new InternalErrorException(sprintf(
                'Incomplete copy of the stored file (%d of %s bytes); the file was left unchanged.',
                $copied,
                $expected !== null ? (string)$expected : 'unknown',
            ));
        }

        return $tmp;
    }

    /**
     * Size of the stored content according to the storage, or null when the
     * storage manager cannot tell it (fileSize() is not part of
     * StorageManagerInterface).
     *
     * @param string|null $variant null for the current content
     */
    private static function storedSize(File $file, ?string $variant): ?int
    {
        try {
            $store = $file->getStore();
            if (!method_exists($store, 'fileSize')) {
                return null;
            }
            clearstatcache();
            $size = $store->fileSize($variant);

            return is_numeric($size) ? (int)$size : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function onCronDailyRun(Event $event): void
    {
        // No error of this module may ever break an upload or the caller:
        // whatever escapes the handler is logged and the file stays as it is.
        try {
            self::cronDailyRun($event);
        } catch (Throwable $e) {
            try {
                Yii::error($e, 'metadata-cleaner');
            } catch (Throwable) {
            }
        }
    }

    private static function cronDailyRun(Event $event): void
    {
        $module = self::getModule();
        if ($module === null) {
            return;
        }
        try {
            (new LogService($module))->purgeExpired();
            MetadataStats::purgeOlderThan($module->getStatsRetentionMonths());
        } catch (Throwable $e) {
            Yii::error($e, 'metadata-cleaner');
        }
    }

    /**
     * Format group of stored content, from its first bytes, for the log and
     * the statistics of a file that could not be cleaned. Null when unknown.
     *
     * @param string|null $variant null for the current content
     */
    public static function detectStoredFormat(File $file, ?string $variant = null): ?string
    {
        try {
            $in = $file->getStore()->getContentStream($variant);
            if (!is_resource($in)) {
                return null;
            }
            try {
                $head = @stream_get_contents($in, 4096);
            } finally {
                fclose($in);
            }
            if (!is_string($head) || $head === '') {
                return null;
            }
            $format = FormatDetector::detectFromBytes($head);
            if ($format === null && FormatDetector::looksLikeXml($head)) {
                $format = FormatDetector::group(FormatDetector::svgType($head));
            }

            return $format;
        } catch (Throwable) {
            return null;
        }
    }

    private static function detectFormat(string $path): ?string
    {
        try {
            return FormatDetector::detect($path);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * True when the cleaners recognised the file but cannot clean it
     * (damaged, unsupported structure, too large): the only case that
     * follows the "When a file cannot be cleaned" setting.
     */
    public static function isUncleanableFile(Throwable $e): bool
    {
        return $e instanceof CleanerException
            && !$e instanceof SignedDocumentException
            && !$e instanceof InternalErrorException;
    }

    private static function queueWarning(FileUpload $file): void
    {
        try {
            $hash = sha1_file($file->uploadedFile->tempName);
            if (is_string($hash)) {
                self::$pendingWarnings[$hash] = (string)$file->file_name;
            }
        } catch (Throwable) {
        }
    }

    /**
     * Tells the uploading user that the file was stored with its metadata
     * because of a technical error. The upload response of HumHub has no
     * place for a warning, so it is shown as a status message on the next
     * page or content HumHub renders. It is only given for files HumHub
     * stored: when HumHub fails the upload, its own error is enough. The error itself is in the HumHub
     * log (Administration > Information > Logging).
     */
    private static function warnTechnicalError(string $fileName): void
    {
        try {
            if (!Yii::$app instanceof \yii\web\Application || !Yii::$app->has('session')) {
                return;
            }
            Yii::$app->getView()->warn(Yii::t('MetadataCleanerModule.base', 'The metadata of {fileName} could not be removed because of a technical error of the module or the server. The file was uploaded unchanged; the administrator can find the error in the log.', [
                'fileName' => $fileName,
            ]));
        } catch (Throwable) {
        }
    }

    /**
     * Writes a file that could not be cleaned to the HumHub log, with the
     * same level wherever it happens (upload, stored file, existing files
     * job): a signed document is expected (info), a file the cleaners
     * cannot handle is a problem of the file (warning), anything else is an
     * error of the module or the server (error, with the stack trace).
     *
     * The message never contains the file name: the HumHub log is visible
     * to every system administrator, also to those who may not see the
     * file (private spaces and profiles). It refers to the entry of the
     * module log, which applies the permission checks, and to the file id.
     *
     * @param string $outcome what happened to the file, e.g. "upload kept unchanged"
     * @param int|null $logId id of the module log entry, if one was written
     * @param int|null $fileId id of the stored file, if there is one
     */
    public static function logFailure(Throwable $e, string $outcome, ?int $logId, ?int $fileId): void
    {
        $refs = [];
        if ($logId !== null) {
            $refs[] = 'log entry #' . $logId;
        }
        if ($fileId !== null) {
            $refs[] = 'file id ' . $fileId;
        }
        $message = sprintf(
            'Metadata not removed (%s%s): %s',
            $outcome,
            $refs !== [] ? ', ' . implode(', ', $refs) : '',
            $e->getMessage(),
        );
        if ($e instanceof SignedDocumentException) {
            // Expected: signed documents are left unchanged on purpose.
            Yii::info($message, 'metadata-cleaner');
        } elseif (self::isUncleanableFile($e)) {
            Yii::warning($message, 'metadata-cleaner');
        } else {
            Yii::error($message . "\n" . $e, 'metadata-cleaner');
        }
    }

    private static function rejectMessage(string $fileName): string
    {
        // The upload widget shows this message as HTML.
        return Yii::t('MetadataCleanerModule.base', 'The file {fileName} was rejected because the metadata it contains could not be removed. Remove the metadata manually, then upload the file again.', [
            'fileName' => Html::encode($fileName),
        ]);
    }

    private static function getModule(): ?Module
    {
        $module = Yii::$app->getModule('metadata-cleaner');

        return $module instanceof Module ? $module : null;
    }
}
