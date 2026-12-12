<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\functional;

use humhub\modules\file\models\File;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\services\LogService;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use metadataCleaner\FunctionalTester;
use Yii;

/**
 * MG-SEC-10: the log must not show data of files in private spaces or
 * profiles to administrators who cannot see them in HumHub, and the values
 * of the removed metadata are never shown at all.
 *
 * Fixtures: "Space 5" is private; Admin (id 1) and User1 (id 2) are members,
 * AdminNotMember (id 8) is a system administrator who is not a member.
 */
class LogPrivacyCest
{
    private const PRIVATE_FILE = 'holiday-in-private-space.jpg';
    private const GONE_FILE = 'rejected-upload.jpg';
    private const FIELD = 'EXIF:GPS:GPSLatitude';
    private const VALUE = '45.4641943 N';
    private const SERIAL = 'SN-0042-SECRET';

    private int $privateLogId;
    private int $goneLogId;

    public function _before(FunctionalTester $I): void
    {
        // A post with a file, written by User1 in the private Space 5.
        Yii::$app->user->switchIdentity(User::findOne(['id' => 2]));
        $post = new Post(Space::findOne(['id' => 5]));
        $post->message = 'Private post';
        $post->save();

        $file = new File();
        $file->file_name = self::PRIVATE_FILE;
        $file->mime_type = 'image/jpeg';
        $file->size = 1000;
        $file->save();
        $post->fileManager->attach($file);
        Yii::$app->user->logout();

        $this->privateLogId = $this->logRow($file->id, $file->guid, self::PRIVATE_FILE, 2);
        // Rejected upload: no file record was ever stored.
        $this->goneLogId = $this->logRow(null, null, self::GONE_FILE, 2);
    }

    public function testAdminNotMemberSeesNeutralRow(FunctionalTester $I): void
    {
        $I->amUser('AdminNotMember');
        $I->amOnRoute('/metadata-cleaner/admin', ['tab' => 'activity']);
        $I->seeResponseCodeIs(200);
        $I->see('File in a private space or profile');
        $I->see('File no longer available');
        $I->dontSee(self::PRIVATE_FILE);
        $I->dontSee(self::GONE_FILE);
        $I->dontSee(User::findOne(['id' => 2])->displayName);

        $I->amOnRoute('/metadata-cleaner/admin/view', ['id' => $this->privateLogId]);
        $I->seeResponseCodeIs(200);
        $I->see('File in a private space or profile');
        $I->see('image/jpeg');
        $I->dontSee(self::PRIVATE_FILE);
        $I->dontSee(User::findOne(['id' => 2])->displayName);
        $I->dontSee(self::FIELD);
        $I->dontSee(self::VALUE);
        $I->dontSee(self::SERIAL);
    }

    public function testSearchByNameDoesNotRevealPrivateFiles(FunctionalTester $I): void
    {
        $I->amUser('AdminNotMember');
        $I->amOnRoute('/metadata-cleaner/admin', ['MetadataLogSearch' => ['file_name' => 'holiday']]);
        $I->seeResponseCodeIs(200);
        $I->dontSee('File in a private space or profile');
        $I->dontSee(self::PRIVATE_FILE);
    }

    public function testMemberAdminSeesNameAndUploaderButNoValues(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/metadata-cleaner/admin', ['tab' => 'activity']);
        $I->seeResponseCodeIs(200);
        $I->see(self::PRIVATE_FILE);
        $I->dontSee(self::GONE_FILE);
        $I->see('File no longer available');

        $I->amOnRoute('/metadata-cleaner/admin', ['MetadataLogSearch' => ['file_name' => 'holiday']]);
        $I->see(self::PRIVATE_FILE);

        $I->amOnRoute('/metadata-cleaner/admin/view', ['id' => $this->privateLogId]);
        $I->seeResponseCodeIs(200);
        $I->see(self::PRIVATE_FILE);
        $I->see(User::findOne(['id' => 2])->displayName);
        $I->see(self::FIELD);
        $I->dontSee(self::VALUE);
        $I->dontSee(self::SERIAL);
    }

    public function testRowOfMissingFileIsAlwaysNeutral(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/metadata-cleaner/admin/view', ['id' => $this->goneLogId]);
        $I->seeResponseCodeIs(200);
        $I->see('File no longer available');
        $I->dontSee(self::GONE_FILE);
        $I->dontSee(self::FIELD);
        $I->dontSee(self::VALUE);
    }

    private function logRow(?int $fileId, ?string $guid, string $name, int $userId): int
    {
        $log = new MetadataLog();
        $log->file_id = $fileId;
        $log->file_guid = $guid;
        $log->file_name = $name;
        $log->mime_type = 'image/jpeg';
        $log->status = MetadataLog::STATUS_CLEANED;
        $log->format = 'jpeg';
        $log->source = LogService::SOURCE_UPLOAD;
        // As stored in "Field names and values" mode.
        $log->metadata = LogService::encode([self::FIELD => self::VALUE, 'EXIF:ExifIFD:BodySerialNumber' => self::SERIAL]);
        $log->size_before = 2000;
        $log->size_after = 1000;
        $log->created_by = $userId;
        $log->created_at = date('Y-m-d H:i:s');
        $log->save(false);

        return (int)$log->id;
    }
}
