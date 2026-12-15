<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\unit;

use humhub\modules\file\models\File;
use humhub\modules\file\models\FileUpload;
use humhub\modules\metadataCleaner\cleaners\CleanOptions;
use humhub\modules\metadataCleaner\cleaners\InternalErrorException;
use humhub\modules\metadataCleaner\Events;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\readers\FieldExtractor;
use humhub\modules\metadataCleaner\services\MetadataCleanerService;
use humhub\modules\post\models\Post;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;
use yii\web\UploadedFile;

/**
 * The HumHub integration: the upload validation event and the stored-file
 * event.
 */
class EventsTest extends HumHubDbTestCase
{
    /** @var string[] */
    private array $tmpFiles = [];

    protected function _before()
    {
        parent::_before();
        // Each test is one request: forget uploads handled by earlier tests.
        (new \ReflectionProperty(Events::class, 'handledUploads'))->setValue(null, []);
        (new \ReflectionProperty(Events::class, 'pendingWarnings'))->setValue(null, []);
    }

    protected function _after()
    {
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->tmpFiles = [];
        $this->module()->settings->delete('onError');
        $this->module()->settings->delete('keepCopyright');
        Yii::$container->clear(MetadataCleanerService::class);
        parent::_after();
    }

    public function testUploadIsCleanedOnValidation(): void
    {
        $upload = $this->upload('meta-plain.jpg', 'image/jpeg');
        $before = file_get_contents($upload->uploadedFile->tempName);

        $this->assertTrue($upload->validate());

        $after = file_get_contents($upload->uploadedFile->tempName);
        $this->assertNotSame($before, $after);
        $this->assertFalse($this->module()->getCleanerService()->cleanPath($upload->uploadedFile->tempName)->hadMetadata());
        $this->assertSame(strlen($after), (int)$upload->size);
    }

    /**
     * DMCA §1202: by default the copyright information of an upload is kept
     * and everything else is removed.
     */
    public function testCopyrightIsKeptByDefault(): void
    {
        $this->assertTrue($this->module()->getKeepCopyright());
        $upload = $this->upload('meta-plain.jpg', 'image/jpeg');
        $this->assertTrue($upload->validate());

        $fields = $this->remainingFields($upload->uploadedFile->tempName);
        $this->assertArrayHasKey('IPTC:By-line', $fields);
        $this->assertArrayHasKey('XMP:dc:creator', $fields);
        $this->assertSame([], array_filter(array_keys($fields), static fn($name) => preg_match('/GPS|Make|Model|City|SerialNumber|CreatorTool/', $name)));
    }

    public function testCopyrightIsRemovedWhenTheSettingIsOff(): void
    {
        $this->module()->settings->set('keepCopyright', 0);
        $upload = $this->upload('meta-plain.jpg', 'image/jpeg');
        $this->assertTrue($upload->validate());

        $this->assertSame([], $this->remainingFields($upload->uploadedFile->tempName));
    }

    /**
     * Names of the metadata fields still in a file: what a full cleaning
     * (copyright not kept) would remove. The file itself is not changed.
     *
     * @return array<string, string>
     */
    private function remainingFields(string $path): array
    {
        $copy = tempnam(sys_get_temp_dir(), 'mdc');
        $this->tmpFiles[] = $copy;
        copy($path, $copy);
        $result = (new MetadataCleanerService(new CleanOptions(keepOrientation: false, collectPayloads: true)))->cleanPath($copy);

        return array_diff_key((new FieldExtractor())->extract($result->removed), ['EXIF:IFD0:Orientation' => '']);
    }

    public function testUploadThatCannotBeCleanedIsAcceptedByDefault(): void
    {
        $upload = $this->upload('broken.jpg', 'image/jpeg');
        $before = file_get_contents($upload->uploadedFile->tempName);

        $this->assertTrue($upload->validate());
        $this->assertSame($before, file_get_contents($upload->uploadedFile->tempName));
    }

    public function testUploadThatCannotBeCleanedIsRejectedInRejectMode(): void
    {
        $this->module()->settings->set('onError', Module::ON_ERROR_REJECT);
        $upload = $this->upload('broken.jpg', 'image/jpeg');

        $this->assertFalse($upload->validate());
        $this->assertTrue($upload->hasErrors('uploadedFile'));
    }

    public function testRejectMessageEncodesTheFileName(): void
    {
        $this->module()->settings->set('onError', Module::ON_ERROR_REJECT);
        // HumHub replaces "<" and ">" in file names unless configured otherwise.
        $fileModule = Yii::$app->getModule('file');
        $pattern = $fileModule->fileNameValidationPattern;
        $fileModule->fileNameValidationPattern = '';
        try {
            $upload = $this->upload('broken.jpg', 'image/jpeg', '<img src=x onerror=alert(1)>.jpg');
            $this->assertFalse($upload->validate());
        } finally {
            $fileModule->fileNameValidationPattern = $pattern;
        }
        $error = $upload->getFirstError('uploadedFile');
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;.jpg', $error);
        $this->assertStringNotContainsString('<img', $error);
    }

    public function testSignedDocumentIsNeverRejected(): void
    {
        $this->module()->settings->set('onError', Module::ON_ERROR_REJECT);
        $upload = $this->upload('meta.pdf', 'application/pdf');
        file_put_contents($upload->uploadedFile->tempName, "\n99 0 obj\n<< /Type /Sig /ByteRange [0 10 20 30] /Contents <00> >>\nendobj\n", FILE_APPEND);
        $before = file_get_contents($upload->uploadedFile->tempName);

        $this->assertTrue($upload->validate());
        $this->assertSame($before, file_get_contents($upload->uploadedFile->tempName));
        $this->assertTrue(MetadataLog::find()->where(['status' => MetadataLog::STATUS_SIGNED])->exists(), 'logged as signed');
        $this->assertSame(1, (int)MetadataStats::find()->where(['status' => MetadataStats::STATUS_SIGNED])->sum('total'), 'counted as signed');
        $this->assertSame(1, MetadataStats::summary()['byFormat']['pdf']['signed'] ?? null);
    }

    /**
     * An error of the module or the server is never a reason to reject:
     * the file is stored as uploaded, also in reject mode.
     */
    public function testModuleErrorNeverRejectsTheUpload(): void
    {
        $this->module()->settings->set('onError', Module::ON_ERROR_REJECT);
        foreach ([new \TypeError('A bug.'), new InternalErrorException('Disk full.'), new \ErrorException('Undefined array key 3')] as $error) {
            $this->failCleaningWith($error);
            $upload = $this->upload('meta-plain.jpg', 'image/jpeg');
            $before = file_get_contents($upload->uploadedFile->tempName);

            $this->assertTrue($upload->validate(), get_class($error) . ' must not reject the upload');
            $this->assertSame($before, file_get_contents($upload->uploadedFile->tempName));
        }
    }

    /**
     * Even an error raised while handling a cleaning error (here: reading
     * the settings) leaves the upload accepted and unchanged.
     */
    public function testErrorWhileHandlingAnErrorDoesNotBreakTheUpload(): void
    {
        Yii::$container->set(MetadataCleanerService::class, static function () {
            throw new \RuntimeException('Cannot even build the service.');
        });
        $upload = $this->upload('meta-plain.jpg', 'image/jpeg');
        $before = file_get_contents($upload->uploadedFile->tempName);

        $this->assertTrue($upload->validate());
        $this->assertSame($before, file_get_contents($upload->uploadedFile->tempName));
    }

    public function testModuleErrorKeepsStoredContent(): void
    {
        $file = $this->prepareFile();
        $this->failCleaningWith(new \TypeError('A bug.'));
        $content = file_get_contents($this->fixture('meta-plain.jpg'));

        $file->setStoredFileContent($content);

        $this->assertSame($content, File::findOne(['id' => $file->id])->getStore()->getContent());
    }

    /**
     * The user is warned about a technical error only once HumHub stored
     * the file; a rejected or failed upload gets HumHub's own message.
     */
    public function testTechnicalErrorWarningWaitsForTheStoredFile(): void
    {
        $this->failCleaningWith(new \TypeError('A bug.'));
        $upload = $this->upload('meta-plain.jpg', 'image/jpeg');
        $this->assertTrue($upload->validate());
        $pending = new \ReflectionProperty(Events::class, 'pendingWarnings');
        $this->assertSame([sha1_file($upload->uploadedFile->tempName) => 'meta-plain.jpg'], $pending->getValue());

        $file = $this->prepareFile();
        $file->setStoredFileContent(file_get_contents($upload->uploadedFile->tempName));

        $this->assertSame([], $pending->getValue(), 'warned once the file is stored');
    }

    public function testNoWarningForBrokenFileOrSignedDocument(): void
    {
        $this->upload('broken.jpg', 'image/jpeg')->validate();

        $this->assertSame([], (new \ReflectionProperty(Events::class, 'pendingWarnings'))->getValue());
    }

    public function testNewStoredContentIsCleaned(): void
    {
        $file = $this->prepareFile();

        $file->setStoredFileContent(file_get_contents($this->fixture('meta-plain.jpg')));

        $content = $file->getStore()->getContent();
        $this->assertNotSame(file_get_contents($this->fixture('meta-plain.jpg')), $content);
        $this->assertSame(sha1($content), $file->hash_sha1);
        $this->assertSame(strlen($content), (int)$file->size);
    }

    /**
     * MG-CORE-09: replacing the content of an existing file (a new version,
     * an online editor, the REST API) must never delete the file, even when
     * the new content cannot be cleaned and rejecting is configured.
     */
    public function testStoredFileIsNeverDeletedInRejectMode(): void
    {
        $this->module()->settings->set('onError', Module::ON_ERROR_REJECT);
        $file = $this->prepareFile();
        $file->getPolymorphicRelation()->fileManagerEnableHistory = true;
        $file->setStoredFileContent('V1');
        $broken = file_get_contents($this->fixture('broken.jpg'));

        $file->setStoredFileContent($broken);

        $stored = File::findOne(['id' => $file->id]);
        $this->assertNotNull($stored, 'the file still exists');
        $this->assertSame($broken, $stored->getStore()->getContent());
        $this->assertCount(1, $stored->historyFiles, 'the previous version is kept');
        $this->assertTrue(MetadataLog::find()->where([
            'file_guid' => $file->guid,
            'status' => MetadataLog::STATUS_PASSED,
        ])->exists(), 'the failure is logged and the file kept');
    }

    /**
     * MG-SEC-10: the HumHub log is visible to every system administrator,
     * also to those who may not see the file: it never gets the file name,
     * only the module log entry and the file id.
     */
    public function testHumHubLogNeverContainsTheFileName(): void
    {
        $previous = Yii::getLogger();
        $logger = new \yii\log\Logger(['flushInterval' => 100000, 'traceLevel' => 0]);
        Yii::setLogger($logger);
        try {

        // Stored content that cannot be cleaned.
        $file = $this->prepareFile();
        $file->updateAttributes(['file_name' => 'secret-stored-name.jpg']);
        $file->setStoredFileContent(file_get_contents($this->fixture('broken.jpg')));
        // Upload that cannot be cleaned, kept and rejected.
        $this->upload('broken.jpg', 'image/jpeg', 'secret-upload-name.jpg')->validate();
        $this->module()->settings->set('onError', Module::ON_ERROR_REJECT);
        $this->upload('broken.jpg', 'image/jpeg', 'secret-rejected-name.jpg')->validate();
        } finally {
            Yii::setLogger($previous);
        }

        $messages = array_filter(
            $logger->messages,
            static fn($m) => $m[2] === 'metadata-cleaner',
        );
        $this->assertNotEmpty($messages);
        $text = implode("\n", array_map(static fn($m) => is_string($m[0]) ? $m[0] : (string)$m[0], $messages));
        $this->assertStringNotContainsString('secret-', $text);
        $this->assertMatchesRegularExpression('/Metadata not removed \(upload kept unchanged, log entry #\d+\)/', $text);
        $this->assertMatchesRegularExpression('/Metadata not removed \(stored file kept unchanged, log entry #\d+, file id ' . $file->id . '\)/', $text);
    }

    /**
     * Content stored by another request while a file is being cleaned (a
     * new version, an online editor...) must not be overwritten with the
     * old, cleaned content.
     */
    public function testContentReplacedWhileCleaningIsKept(): void
    {
        $file = $this->prepareFile();
        $file->setStoredFileContent('placeholder');
        // Store a JPEG with metadata without running the module.
        $file->getStore()->setContent(file_get_contents($this->fixture('meta-plain.jpg')));
        $file->updateAttributes(['hash_sha1' => $file->getStore()->checksum(), 'size' => $file->getStore()->fileSize()]);

        $fileId = $file->id;
        Yii::$container->set(MetadataCleanerService::class, static fn($c, $params) => new class (...$params) extends MetadataCleanerService {
            public function cleanPath(string $path): \humhub\modules\metadataCleaner\cleaners\CleanResult
            {
                $result = parent::cleanPath($path);
                // Meanwhile, another request stores a new version.
                $stored = File::findOne(['id' => $GLOBALS['mdcRaceFileId']]);
                $stored->getStore()->setContent('NEW VERSION');
                $stored->updateAttributes(['hash_sha1' => sha1('NEW VERSION'), 'size' => 11]);

                return $result;
            }
        });
        $GLOBALS['mdcRaceFileId'] = $fileId;
        try {
            $result = Events::cleanStoredFile(File::findOne(['id' => $fileId]), $this->module());
        } finally {
            unset($GLOBALS['mdcRaceFileId']);
        }

        $this->assertFalse($result->changed);
        $this->assertSame('NEW VERSION', File::findOne(['id' => $fileId])->getStore()->getContent());
    }

    private function failCleaningWith(\Throwable $error): void
    {
        Yii::$container->set(MetadataCleanerService::class, static fn() => new class ($error) extends MetadataCleanerService {
            public function __construct(private readonly \Throwable $error)
            {
                parent::__construct();
            }

            public function cleanPath(string $path): \humhub\modules\metadataCleaner\cleaners\CleanResult
            {
                throw $this->error;
            }
        });
    }

    private function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('metadata-cleaner');

        return $module;
    }

    private function fixture(string $name): string
    {
        return codecept_data_dir('fixtures/' . $name);
    }

    private function upload(string $fixture, string $type, ?string $name = null): FileUpload
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdcu');
        copy($this->fixture($fixture), $tmp);
        $this->tmpFiles[] = $tmp;

        $upload = new FileUpload();
        $upload->setUploadedFile(new UploadedFile([
            'name' => $name ?? $fixture,
            'tempName' => $tmp,
            'type' => $type,
            'size' => filesize($tmp),
            'error' => UPLOAD_ERR_OK,
        ]));

        return $upload;
    }

    private function prepareFile(): File
    {
        // A file can only be attached by its own creator.
        self::becomeUser('Admin');

        $file = new File();
        $file->file_name = 'photo.jpg';
        $file->save();
        Post::findOne(['id' => 1])->fileManager->attach($file);

        return $file;
    }
}
