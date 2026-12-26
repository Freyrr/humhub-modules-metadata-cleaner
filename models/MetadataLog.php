<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\models;

use humhub\components\ActiveRecord;
use yii\db\ActiveRecord as DbActiveRecord;
use humhub\interfaces\ViewableInterface;
use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\components\ContentAddonActiveRecord;
use humhub\modules\file\models\File;
use humhub\modules\user\models\User;
use Throwable;
use Yii;

/**
 * One row per file that had metadata removed.
 *
 * @property int $id
 * @property int|null $file_id
 * @property string|null $file_guid
 * @property string|null $file_name
 * @property string|null $mime_type
 * @property int|null $size_before size of the file before cleaning, in bytes
 * @property int|null $size_after size of the file after cleaning, in bytes
 * @property string $status one of the STATUS_* constants
 * @property string|null $error why cleaning failed
 * @property string|null $format
 * @property string $source
 * @property string|null $metadata JSON object, field name => value (values empty in "fields only" mode)
 * @property string|null $content_hash SHA1 of the file content after cleaning, used to link the row to the stored file; null once linked
 * @property int|null $created_by user who uploaded the file
 * @property string $created_at upload date
 *
 * @property-read File|null $file
 * @property-read User|null $createdBy
 */
class MetadataLog extends ActiveRecord
{
    /** Metadata removed. */
    public const STATUS_CLEANED = 'cleaned';
    /** Cleaning failed, the file was passed to HumHub unchanged. */
    public const STATUS_PASSED = 'passed';
    /** Cleaning failed, the file was rejected. */
    public const STATUS_REJECTED = 'rejected';
    /** Digitally signed document, left unchanged so that the signature stays valid. */
    public const STATUS_SIGNED = 'signed';

    /** The viewing user may see the file in HumHub: its details are shown. */
    public const ACCESS_VISIBLE = 'visible';
    /** The file exists but the viewing user may not see it (private space or profile). */
    public const ACCESS_PRIVATE = 'private';
    /** The file no longer exists (rejected or deleted upload), or the row was never linked to it. */
    public const ACCESS_GONE = 'gone';

    /** @var array<int, string> access per user id, computed once per request */
    private array $accessCache = [];

    /**
     * @var array<string, string> access per user and file owner (the
     *     content the file is attached to), shared by all rows of a
     *     request: files of the same post are checked once.
     */
    private static array $ownerAccess = [];

    /** @var array<string, array<int, DbActiveRecord|null>> owners by class and id, null when missing */
    private static array $owners = [];

    /** Whether a failed permission check was already logged in this request. */
    private static bool $accessErrorLogged = false;

    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'metadata_cleaner_log';
    }

    /**
     * @inheritdoc
     */
    public function beforeSave($insert)
    {
        // created_at/created_by are set explicitly by LogService.
        return \yii\db\ActiveRecord::beforeSave($insert);
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'file_name' => Yii::t('MetadataCleanerModule.base', 'File'),
            'mime_type' => Yii::t('MetadataCleanerModule.base', 'MIME type'),
            'size_before' => Yii::t('MetadataCleanerModule.base', 'Size before'),
            'size_after' => Yii::t('MetadataCleanerModule.base', 'Size after'),
            'status' => Yii::t('MetadataCleanerModule.base', 'Result'),
            'error' => Yii::t('MetadataCleanerModule.base', 'Error'),
            'format' => Yii::t('MetadataCleanerModule.base', 'Format'),
            'source' => Yii::t('MetadataCleanerModule.base', 'Source'),
            'metadata' => Yii::t('MetadataCleanerModule.base', 'Removed metadata'),
            'created_by' => Yii::t('MetadataCleanerModule.base', 'Uploaded by'),
            'created_at' => Yii::t('MetadataCleanerModule.base', 'Uploaded at'),
        ];
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_CLEANED => Yii::t('MetadataCleanerModule.base', 'Cleaned'),
            self::STATUS_PASSED => Yii::t('MetadataCleanerModule.base', 'Error, passed unchanged'),
            self::STATUS_REJECTED => Yii::t('MetadataCleanerModule.base', 'Error, rejected'),
            self::STATUS_SIGNED => Yii::t('MetadataCleanerModule.base', 'Signed, not modified'),
        ];
    }

    public function getFile()
    {
        return $this->hasOne(File::class, ['id' => 'file_id']);
    }

    public function getCreatedBy()
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    /**
     * Whether the file name, the uploader and the names of the removed
     * fields of this row may be shown to the given user.
     *
     * Data of files in private spaces or profiles must never reach a user
     * who cannot see them in HumHub, system administrators included. Rows
     * whose file no longer exists fall back to a neutral entry as well:
     * there is nothing left to check the permission against.
     *
     * @param User|int|string|null $user null for the current user
     * @return string one of the ACCESS_* constants
     */
    public function accessFor($user = null): string
    {
        $userModel = $user instanceof User ? $user : null;
        if ($userModel === null) {
            try {
                $userModel = $user === null
                    ? (Yii::$app->user->isGuest ? null : Yii::$app->user->getIdentity())
                    : User::findOne(['id' => (int)$user]);
            } catch (Throwable) {
                $userModel = null;
            }
        }
        $key = $userModel !== null ? (int)$userModel->id : 0;
        if (isset($this->accessCache[$key])) {
            return $this->accessCache[$key];
        }

        $access = self::ACCESS_GONE;
        try {
            $file = $this->file_id !== null ? $this->file : null;
            if ($file !== null) {
                $access = $userModel !== null ? self::fileAccess($file, $userModel) : self::ACCESS_PRIVATE;
            }
        } catch (Throwable $e) {
            // Fail closed.
            self::logAccessError($e);
            $access = self::ACCESS_PRIVATE;
        }

        return $this->accessCache[$key] = $access;
    }

    /**
     * Same rules as File::canView(), with two differences:
     *
     * - a file whose owner (the post, comment or other record it is attached
     *   to) no longer exists, or whose owner class is unknown (module
     *   uninstalled) or not a content, is never visible: File::canView()
     *   would treat it as public;
     * - owners and their content are loaded once per request, in batches
     *   by preloadOwners(), and the result is reused for every file of the
     *   same owner.
     *
     * @return string one of the ACCESS_* constants
     */
    private static function fileAccess(File $file, User $user): string
    {
        if ($file->public) {
            // Explicitly public (HumHub 1.18.4+): everyone may download it.
            return self::ACCESS_VISIBLE;
        }
        if (empty($file->object_model)) {
            // Not attached (yet): HumHub lets only its creator see it.
            return $file->canView($user) ? self::ACCESS_VISIBLE : self::ACCESS_PRIVATE;
        }
        $key = $user->id . '|' . $file->object_model . '|' . $file->object_id;
        if (isset(self::$ownerAccess[$key])) {
            return self::$ownerAccess[$key];
        }

        $owner = self::owner((string)$file->object_model, (int)$file->object_id);
        if ($owner === null) {
            $access = self::ACCESS_GONE;
        } elseif ($owner instanceof ViewableInterface) {
            $access = $owner->canView($user) ? self::ACCESS_VISIBLE : self::ACCESS_PRIVATE;
        } elseif ($owner instanceof ContentActiveRecord || $owner instanceof ContentAddonActiveRecord) {
            $content = $owner->content;
            $access = $content !== null && $content->canView($user) ? self::ACCESS_VISIBLE : self::ACCESS_PRIVATE;
        } else {
            // Not a content: no permission to check against, fail closed.
            $access = self::ACCESS_PRIVATE;
        }

        return self::$ownerAccess[$key] = $access;
    }

    /**
     * Loads the owners of the files of the given rows, with their content
     * and its space or profile, in one query per owner class instead of
     * several per row.
     *
     * @param MetadataLog[] $logs rows with the file relation loaded
     */
    public static function preloadOwners(array $logs): void
    {
        try {
            $ids = [];
            foreach ($logs as $log) {
                $file = $log->file_id !== null ? $log->file : null;
                if ($file !== null && !empty($file->object_model) && !array_key_exists((int)$file->object_id, self::$owners[$file->object_model] ?? [])) {
                    $ids[(string)$file->object_model][(int)$file->object_id] = true;
                }
            }
            foreach ($ids as $class => $classIds) {
                $classIds = array_keys($classIds);
                foreach ($classIds as $id) {
                    self::$owners[$class][$id] = null;
                }
                if (!self::isOwnerClass($class)) {
                    continue;
                }
                $query = $class::find()->where([$class::tableName() . '.id' => $classIds]);
                if (is_subclass_of($class, ContentActiveRecord::class) || is_subclass_of($class, ContentAddonActiveRecord::class)) {
                    $query->with('content.contentContainer');
                }
                foreach ($query->all() as $owner) {
                    self::$owners[$class][(int)$owner->id] = $owner;
                }
            }
        } catch (Throwable $e) {
            // The owners are then loaded one by one by fileAccess().
            self::logAccessError($e);
        }
    }

    private static function owner(string $class, int $id): ?DbActiveRecord
    {
        if (!array_key_exists($id, self::$owners[$class] ?? [])) {
            self::$owners[$class][$id] = self::isOwnerClass($class) ? $class::findOne(['id' => $id]) : null;
        }

        return self::$owners[$class][$id];
    }

    private static function isOwnerClass(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, DbActiveRecord::class);
    }

    private static function logAccessError(Throwable $e): void
    {
        // Logged once per request, not once per row.
        if (!self::$accessErrorLogged) {
            self::$accessErrorLogged = true;
            Yii::warning('Permission check of a log entry failed, entries are shown as private: ' . $e->getMessage(), 'metadata-cleaner');
        }
    }

    /**
     * @param User|int|string|null $user null for the current user
     */
    public function isVisibleTo($user = null): bool
    {
        return $this->accessFor($user) === self::ACCESS_VISIBLE;
    }

    /**
     * Label shown instead of the file name when its details are hidden.
     */
    public static function neutralLabel(string $access): string
    {
        return $access === self::ACCESS_GONE
            ? Yii::t('MetadataCleanerModule.base', 'File no longer available')
            : Yii::t('MetadataCleanerModule.base', 'File in a private space or profile');
    }

    /**
     * Names of the removed metadata fields. The stored values are never
     * returned: they are kept in the database only.
     *
     * @return string[]
     */
    public function getMetadataFieldNames(): array
    {
        return array_map('strval', array_keys($this->getMetadataMap()));
    }

    /**
     * @return array<string, string> field name => value
     */
    public function getMetadataMap(): array
    {
        $map = json_decode((string)$this->metadata, true);

        return is_array($map) ? $map : [];
    }
}
