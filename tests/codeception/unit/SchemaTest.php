<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\unit;

use metadataCleaner\SchemaContract;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * The database schema on the HumHub version under test: the tables of the
 * module as its migrations create them, and the HumHub columns the module
 * uses. Run on every new HumHub version (see "Regression tests" in
 * README.md) to find schema changes that break the module.
 */
class SchemaTest extends HumHubDbTestCase
{
    public function testModuleTablesMatchTheContract(): void
    {
        $this->assertSame([], SchemaContract::moduleTableProblems());
    }

    public function testHumHubColumnsUsedByTheModuleExist(): void
    {
        $this->assertSame([], SchemaContract::coreColumnProblems());
    }

    public function testEveryMigrationOfTheModuleIsApplied(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/migrations/m*.php');
        $this->assertNotEmpty($files);
        $expected = array_map(static fn($f) => basename($f, '.php'), $files);
        $applied = Yii::$app->db->createCommand('SELECT version FROM {{%migration}} WHERE version LIKE :p', [':p' => 'm%'])->queryColumn();
        $this->assertSame([], array_values(array_diff($expected, $applied)), 'migrations not applied');
    }

    public function testModelsMatchTheirTables(): void
    {
        foreach ([\humhub\modules\metadataCleaner\models\MetadataLog::class, \humhub\modules\metadataCleaner\models\MetadataStats::class] as $class) {
            $table = Yii::$app->db->getTableSchema($class::tableName(), true);
            $this->assertNotNull($table, $class);
            $contract = SchemaContract::MODULE_TABLES[preg_replace('/^\{\{%|\}\}$/', '', $class::tableName())]['columns'];
            $this->assertEqualsCanonicalizing(array_keys($contract), $table->getColumnNames(), $class);
            // Every attribute the model declares in its rules is a column.
            $model = new $class();
            foreach ($model->activeAttributes() as $attribute) {
                $this->assertContains($attribute, $table->getColumnNames(), "$class::$attribute");
            }
        }
    }
}
