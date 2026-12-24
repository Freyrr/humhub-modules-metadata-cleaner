<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\upgrade;

use humhub\modules\file\models\File;
use humhub\modules\metadataCleaner\cleaners\FormatDetector;
use humhub\modules\metadataCleaner\Events;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataLogSearch;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\BulkCleanService;
use humhub\modules\post\models\Post;
use humhub\modules\user\models\User;
use metadataCleaner\ModuleErrorLog;
use metadataCleaner\SchemaContract;
use metadataCleaner\UpgradeSnapshot;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Second step of the update test, run with the CURRENT code after the
 * migrations of the update: the schema is the one of a fresh install,
 * nothing written by the earlier version was lost or changed, and the
 * module works on that data.
 *
 * No fixtures are loaded: the database is the one left by
 * SeedBeforeUpgradeTest and the update.
 */
class AfterUpgradeTest extends HumHubDbTestCase
{
    /**
     * No fixtures: they would replace the data of the earlier version.
     */
    public function _fixtures(): array
    {
        return [];
    }

    private array $snapshot;
    private ModuleErrorLog $errors;

    protected function _before()
    {
        $skip = UpgradeSnapshot::skipReason('check');
        if ($skip !== null) {
            $this->markTestSkipped($skip);
        }
        parent::_before();
        $this->snapshot = UpgradeSnapshot::load();
        codecept_debug('Updated from ' . $this->snapshot['version'] . ' (HumHub ' . $this->snapshot['humhub'] . ') to ' . $this->module()->getVersion() . ' (HumHub ' . Yii::$app->version . ')');
        (new \ReflectionProperty(Events::class, 'handledUploads'))->setValue(null, []);
        $this->errors = ModuleErrorLog::start();
    }

    protected function _after()
    {
        if (!isset($this->errors)) {
            return;
        }
        $this->errors->stop();
        Yii::$app->user->logout();
        parent::_after();
    }

    public function testSchemaIsTheOneOfAFreshInstall(): void
    {
        $this->assertSame([], SchemaContract::moduleTableProblems());
        $this->assertSame([], SchemaContract::coreColumnProblems());
        $expected = array_map(static fn($f) => basename($f, '.php'), glob(dirname(__DIR__, 3) . '/migrations/m*.php'));
        $applied = Yii::$app->db->createCommand('SELECT version FROM {{%migration}}')->queryColumn();
        $this->assertSame([], array_values(array_diff($expected, $applied)), 'migrations not applied by the update');
    }

    public function testLogAndStatisticsAreKept(): void
    {
        $this->assertRowsKept($this->snapshot['log'], UpgradeSnapshot::rows('metadata_cleaner_log'), 'log');
        $this->assertRowsKept($this->snapshot['stats'], UpgradeSnapshot::rows('metadata_cleaner_stats'), 'statistics');
    }

    public function testSettingsAreKeptAndReadTheSame(): void
    {
        $settings = UpgradeSnapshot::settings();
        foreach ($this->snapshot['settings'] as $name => $value) {
            // The state of the existing files job is checked by its own test.
            if ($name === 'bulkCleanJob') {
                continue;
            }
            $this->assertArrayHasKey($name, $settings, "setting $name kept");
            $this->assertSame($value, $settings[$name], "setting $name unchanged");
        }

        $module = $this->module();
        foreach ($this->snapshot['getters'] as $getter => $before) {
            $now = $module->$getter();
            if ($getter === 'getEnabledFormats') {
                // Formats added by the new version are on; the ones the
                // administrator switched off stay off.
                $this->assertSame([], array_values(array_diff($before, $now)), 'formats that were on stay on');
                $offered = $this->snapshot['allFormats'] ?? FormatDetector::ALL_FORMATS;
                $this->assertSame([], array_values(array_intersect(array_diff($offered, $before), $now)), 'formats that were off stay off');
                continue;
            }
            $this->assertSame($before, $now, "$getter() returns the same value");
        }
    }

    public function testStoredFilesAreUnchanged(): void
    {
        foreach ($this->snapshot['files'] as $id => $before) {
            $file = File::findOne(['id' => $id]);
            $this->assertNotNull($file, "file $id kept");
            $this->assertSame($before['hash_sha1'], $file->hash_sha1, "file $id hash");
            $this->assertSame($before['content'], sha1($file->getStore()->getContent()), "file $id content");
        }
    }

    public function testLogOfTheEarlierVersionIsShown(): void
    {
        $admin = User::findOne(['id' => 1]);
        $provider = (new MetadataLogSearch())->search([], $admin);
        $this->assertCount(min(count($this->snapshot['log']), MetadataLogSearch::PAGE_SIZE), $provider->getModels());
        foreach ($provider->getModels() as $log) {
            /** @var MetadataLog $log */
            $log->accessFor($admin);
            $log->getMetadataFieldNames();
            $log->getMetadataMap();
        }
        $byName = (new MetadataLogSearch())->search(['MetadataLogSearch' => ['file_name' => 'trip']], $admin)->getModels();
        $this->assertNotEmpty($byName, 'the file of the earlier version is found by name');

        $summary = MetadataStats::summary();
        $this->assertSame(array_sum(array_column($this->snapshot['stats'], 'total')), $summary['total']);
        $this->assertSame([], $this->errors->stop());
    }

    public function testNewUploadsAreCleanedLoggedAndCounted(): void
    {
        $bucket = static fn() => (int)MetadataStats::find()->where(['year_month' => date('Y-m'), 'format' => 'jpeg', 'status' => MetadataStats::STATUS_CLEANED])->sum('total');
        $before = $bucket();
        Yii::$app->user->switchIdentity(User::findOne(['id' => 2]));
        $file = new File();
        $file->file_name = 'after-update.jpg';
        $file->save();
        $file->setStoredFileContent(file_get_contents(codecept_data_dir('fixtures/meta-plain.jpg')));
        Post::findOne(['message' => 'Photos of the trip'])?->fileManager->attach($file);

        $this->assertNotSame(sha1_file(codecept_data_dir('fixtures/meta-plain.jpg')), sha1($file->getStore()->getContent()), 'cleaned');
        $log = MetadataLog::findOne(['file_id' => $file->id]);
        $this->assertNotNull($log, 'logged');
        $this->assertNotSame([], $log->getMetadataMap(), 'with values, as set before the update');
        $this->assertSame($before + 1, $bucket(), 'counted in the bucket of this month');
        $this->assertSame([], $this->errors->stop());
    }

    public function testDailyCleanUpKeepsEntriesWithinRetention(): void
    {
        $log = count(UpgradeSnapshot::rows('metadata_cleaner_log'));
        $stats = count(UpgradeSnapshot::rows('metadata_cleaner_stats'));
        Events::onCronDailyRun(new \yii\base\Event());
        $this->assertSame($log, count(UpgradeSnapshot::rows('metadata_cleaner_log')));
        $this->assertSame($stats, count(UpgradeSnapshot::rows('metadata_cleaner_stats')));
        $this->assertSame([], $this->errors->stop());
    }

    public function testExistingFilesJobRuns(): void
    {
        $service = new BulkCleanService($this->module());
        // The job left by the earlier version is read, and goes on or ends.
        $state = $service->resumeLegacyJob();
        $this->assertArrayHasKey('status', $state);
        $service->stop();

        $state = $service->start(true);
        for ($i = 0; $i < 100 && $state['status'] === BulkCleanService::STATUS_RUNNING; $i++) {
            $state = $service->process();
        }
        $this->assertSame(BulkCleanService::STATUS_DONE, $state['status']);
        $this->assertGreaterThan(0, $state['processed']);
        $service->stop();
        $this->assertSame([], $this->errors->stop());
    }

    /**
     * Every row and every value written before the update is still there.
     * Columns added by a later migration may be new, not missing.
     */
    private function assertRowsKept(array $before, array $after, string $what): void
    {
        $after = array_column($after, null, 'id');
        foreach ($before as $row) {
            $this->assertArrayHasKey($row['id'], $after, "$what row {$row['id']} kept");
            foreach ($row as $column => $value) {
                $this->assertArrayHasKey($column, $after[$row['id']], "$what column $column kept");
                $this->assertSame($value === null ? null : (string)$value, $after[$row['id']][$column] === null ? null : (string)$after[$row['id']][$column], "$what row {$row['id']} column $column");
            }
        }
    }

    private function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('metadata-cleaner');

        return $module;
    }
}
