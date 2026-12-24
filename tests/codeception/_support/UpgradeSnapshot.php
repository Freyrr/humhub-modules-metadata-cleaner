<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner;

use humhub\modules\file\models\File;
use Yii;

/**
 * What the update must keep: the rows of the module tables, the settings
 * of the module, what the getters of the module returned, and the stored
 * files. Written before the update, read after it.
 */
final class UpgradeSnapshot
{
    public const GETTERS = ['getLogMode', 'getLogRetentionDays', 'getStatsRetentionMonths', 'getKeepOrientation', 'getKeepCopyright', 'getOnError', 'getEnabledFormats'];

    /** Set by tests/humhub-tests/upgrade.sh to the step it runs: seed or check. */
    public const STEP_VARIABLE = 'METADATA_CLEANER_UPGRADE_STEP';

    /**
     * Reason to skip a step of the update test, or null to run it. Both
     * steps only run when tests/humhub-tests/upgrade.sh starts them: in a
     * normal test run (codecept run) the seed step would empty the tables
     * of the module and the check step has no earlier version to compare
     * with (MG-QUAL-06).
     */
    public static function skipReason(string $step): ?string
    {
        if (getenv(self::STEP_VARIABLE) !== $step) {
            return 'Step of the update test, run by tests/humhub-tests/upgrade.sh only.';
        }
        if ($step === 'check' && !is_file(self::path())) {
            return 'No snapshot: run SeedBeforeUpgradeTest with the earlier version first (tests/humhub-tests/upgrade.sh).';
        }

        return null;
    }

    public static function path(): string
    {
        return codecept_output_dir('upgrade-snapshot.json');
    }

    public static function take(array $fileIds): array
    {
        $module = Yii::$app->getModule('metadata-cleaner');
        $getters = [];
        foreach (self::GETTERS as $getter) {
            if (method_exists($module, $getter)) {
                $getters[$getter] = $module->$getter();
            }
        }
        $detector = 'humhub\\modules\\metadataCleaner\\cleaners\\FormatDetector';
        $files = [];
        foreach ($fileIds as $id) {
            $file = File::findOne(['id' => $id]);
            $files[$id] = [
                'file_name' => $file->file_name,
                'hash_sha1' => $file->hash_sha1,
                'size' => (string)$file->size,
                'content' => sha1($file->getStore()->getContent()),
            ];
        }

        return [
            'version' => $module->getVersion(),
            'humhub' => Yii::$app->version,
            'log' => self::rows('metadata_cleaner_log'),
            'stats' => self::rows('metadata_cleaner_stats'),
            'settings' => self::settings(),
            'getters' => $getters,
            'allFormats' => defined($detector . '::ALL_FORMATS') ? constant($detector . '::ALL_FORMATS') : null,
            'files' => $files,
        ];
    }

    public static function save(array $snapshot): void
    {
        file_put_contents(self::path(), json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function load(): array
    {
        $json = @file_get_contents(self::path());
        if ($json === false) {
            throw new \RuntimeException('No snapshot: run SeedBeforeUpgradeTest with the earlier version first (tests/humhub-tests/upgrade.sh).');
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function rows(string $table): array
    {
        return Yii::$app->db->createCommand("SELECT * FROM {{%$table}} ORDER BY id")->queryAll();
    }

    /**
     * @return array<string, string|null>
     */
    public static function settings(): array
    {
        return Yii::$app->db->createCommand(
            'SELECT name, value FROM {{%setting}} WHERE module_id = :m ORDER BY name',
            [':m' => 'metadata-cleaner'],
        )->queryAll(\PDO::FETCH_KEY_PAIR);
    }
}
