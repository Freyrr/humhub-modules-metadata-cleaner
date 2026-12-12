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
use PHPUnit\Framework\Assert;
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
    private const ORPHAN_FILE = 'file-of-deleted-post.jpg';
    private const UNKNOWN_FILE = 'file-of-uninstalled-module.jpg';
    private const FIELD = 'EXIF:GPS:GPSLatitude';
    private const VALUE = '45.4641943 N';
    private const SERIAL = 'SN-0042-SECRET';

    private int $privateLogId;
    private int $goneLogId;
    private int $orphanLogId;
    private int $unknownLogId;

    public function _before(FunctionalTester $I): void
    {
        // A post with a file, written by User1 in the private Space 5.
        Yii::$app->user->switchIdentity(User::findOne(['id' => 2]));
        $post = new Post(Space::findOne(['id' => 5]));
        $post->message = 'Private post';
        Assert::assertTrue($post->save(), 'the private post is saved');

        $file = $this->newFile(self::PRIVATE_FILE);
        $post->fileManager->attach($file);
        $file = File::findOne(['id' => $file->id]);
        Assert::assertSame(Post::class, $file->object_model, 'the file is attached to the post');
        Assert::assertSame((int)$post->id, (int)$file->object_id);
        Assert::assertFalse($post->content->isPublic(), 'the post is private');

        // A file of a post that was deleted afterwards, and one attached to
        // a class that no longer exists (module uninstalled).
        $orphan = $this->newFile(self::ORPHAN_FILE);
        $orphan->updateAttributes(['object_model' => Post::class, 'object_id' => 999999]);
        Assert::assertNull(Post::findOne(['id' => 999999]), 'the owner post does not exist');
        $unknown = $this->newFile(self::UNKNOWN_FILE);
        $unknown->updateAttributes(['object_model' => 'humhub\\modules\\uninstalled\\models\\Thing', 'object_id' => 1]);
        Yii::$app->user->logout();

        $this->privateLogId = $this->logRow($file->id, $file->guid, self::PRIVATE_FILE, 2);
        // Rejected upload: no file record was ever stored.
        $this->goneLogId = $this->logRow(null, null, self::GONE_FILE, 2);
        $this->orphanLogId = $this->logRow($orphan->id, $orphan->guid, self::ORPHAN_FILE, 2);
        $this->unknownLogId = $this->logRow($unknown->id, $unknown->guid, self::UNKNOWN_FILE, 2);
    }

    /**
     * File::canView() treats a file whose owner is missing as public: the
     * log shows it as a neutral entry instead.
     */
    public function testFilesWithoutOwnerAreNeutral(FunctionalTester $I): void
    {
        $I->amAdmin();
        foreach ([$this->orphanLogId, $this->unknownLogId] as $id) {
            $I->amOnRoute('/metadata-cleaner/admin/view', ['id' => $id]);
            $I->seeResponseCodeIs(200);
            $I->see('File no longer available');
            $I->dontSee(self::ORPHAN_FILE);
            $I->dontSee(self::UNKNOWN_FILE);
            $I->dontSee(self::FIELD);
        }
    }

    public function testFilteringKeepsTheActivityTabOpen(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/metadata-cleaner/admin', ['tab' => 'activity', 'MetadataLogSearch' => ['format' => 'jpeg']]);
        $I->see('Activity', 'a.nav-link.active[data-bs-toggle="tab"]');
        $I->amOnRoute('/metadata-cleaner/admin', ['MetadataLogSearch' => ['format' => 'jpeg']]);
        $I->see('Activity', 'a.nav-link.active[data-bs-toggle="tab"]');
    }

    private function newFile(string $name): File
    {
        $file = new File();
        $file->file_name = $name;
        $file->mime_type = 'image/jpeg';
        $file->size = 1000;
        Assert::assertTrue($file->save(), 'the file is saved');

        return $file;
    }

    public function testAdminNotMemberSeesNeutralRow(FunctionalTester $I): void
    {
        $I->amUser('AdminNotMember');
        Assert::assertSame(8, (int)Yii::$app->user->id, 'logged in as AdminNotMember');
        Assert::assertTrue(Yii::$app->user->isAdmin(), 'AdminNotMember is a system administrator');
        Assert::assertFalse(Space::findOne(['id' => 5])->isMember(8), 'AdminNotMember is not a member of Space 5');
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
