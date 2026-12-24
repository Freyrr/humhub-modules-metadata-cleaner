<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\upgrade;

use humhub\modules\file\models\File;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use metadataCleaner\UpgradeSnapshot;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * First step of the update test, run with the code of the EARLIER version
 * of the module (tests/humhub-tests/upgrade.sh puts it in place): uses the
 * module as an installation in production would, then saves a snapshot of
 * what the update must keep.
 *
 * Only uses what every published version offers (1.0.1 and later): the
 * settings form, files stored through HumHub, the existing files job when
 * the version has one. Classes of later versions are checked before use.
 */
class SeedBeforeUpgradeTest extends HumHubDbTestCase
{
    private const NS = 'humhub\\modules\\metadataCleaner\\';

    protected function _before()
    {
        $skip = UpgradeSnapshot::skipReason('seed');
        if ($skip !== null) {
            $this->markTestSkipped($skip);
        }
        parent::_before();
    }

    public function testUseTheEarlierVersion(): void
    {
        $module = Yii::$app->getModule('metadata-cleaner');
        $this->assertNotNull($module, 'the earlier version is enabled');
        codecept_debug('Module version before the update: ' . $module->getVersion());
        Yii::$app->db->createCommand()->delete('metadata_cleaner_log')->execute();
        Yii::$app->db->createCommand()->delete('metadata_cleaner_stats')->execute();
        if (@unlink(UpgradeSnapshot::path())) {
            codecept_debug('Old snapshot removed.');
        }

        // Settings that differ from the defaults, saved by the settings form
        // of that version (as an administrator would).
        $formClass = self::NS . 'models\\ConfigureForm';
        $form = new $formClass($module);
        $values = [
            'logMode' => 'values',
            'logRetentionDays' => 400,
            'statsRetentionMonths' => 36,
            'keepOrientation' => 0,
            'keepCopyright' => 0,
            'onError' => 'reject',
            // Every format of that version except PNG.
            'formats' => array_values(array_diff((array)$form->formats, ['png'])),
        ];
        foreach ($values as $name => $value) {
            if ($form->hasProperty($name)) {
                $form->$name = $value;
            }
        }
        $this->assertTrue($form->save(), json_encode($form->getErrors()));

        // Files posted in a space, as User1 would.
        Yii::$app->user->switchIdentity(User::findOne(['id' => 2]));
        $post = new Post(Space::findOne(['id' => 1]));
        $post->message = 'Photos of the trip';
        $this->assertTrue($post->save(), json_encode($post->getErrors()));
        $ids = [];
        foreach ([
            'trip.jpg' => 'meta-plain.jpg',   // cleaned and logged
            'map.png' => 'meta.png',          // PNG switched off: unchanged
            'plain.jpg' => 'plain.jpg',       // no metadata: counted only
            'damaged.jpg' => 'broken.jpg',    // cannot be cleaned
        ] as $name => $fixture) {
            $file = new File();
            $file->file_name = $name;
            $file->save();
            $file->setStoredFileContent(file_get_contents(codecept_data_dir('fixtures/' . $fixture)));
            $post->fileManager->attach($file);
            $ids[] = (int)$file->id;
        }
        Yii::$app->user->logout();

        // Entries of earlier months, within the retention periods above.
        Yii::$app->db->createCommand()->insert('metadata_cleaner_log', [
            'file_name' => 'last-winter.jpg', 'mime_type' => 'image/jpeg', 'status' => 'cleaned',
            'format' => 'jpeg', 'source' => 'console', 'metadata' => '{"EXIF:Make":"Canon"}',
            'size_before' => 2000, 'size_after' => 1500, 'created_at' => date('Y-m-d H:i:s', strtotime('-200 days')),
        ])->execute();
        Yii::$app->db->createCommand()->insert('metadata_cleaner_stats', [
            'year_month' => date('Y-m', strtotime('first day of -14 months')), 'format' => 'jpeg', 'status' => 'cleaned', 'total' => 12, 'bytes_saved' => 34567,
        ])->execute();

        // The existing files job (1.0.1 and later): a dry run, started and left as it is.
        $serviceClass = self::NS . 'services\\BulkCleanService';
        if (class_exists($serviceClass)) {
            (new $serviceClass($module))->start(true);
        }

        $snapshot = UpgradeSnapshot::take($ids);
        $this->assertNotEmpty($snapshot['log'], 'the earlier version logged the cleaned file');
        $this->assertNotEmpty($snapshot['stats']);
        $this->assertNotEmpty($snapshot['settings']);
        UpgradeSnapshot::save($snapshot);
    }
}
