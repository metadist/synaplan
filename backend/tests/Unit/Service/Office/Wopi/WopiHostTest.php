<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Wopi;

use App\Entity\File;
use App\Entity\User;
use App\Message\ReadEditedFileMessage;
use App\Model\FileIndexingRow;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\File\FileFailure;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\Office\OfficeConverterClient;
use App\Service\Office\Assistant\EditorAssistant;
use App\Service\Office\Wopi\EditedFileQueue;
use App\Service\Office\Wopi\OfficeEditorConfig;
use App\Service\Office\Wopi\WopiAccess;
use App\Service\Office\Wopi\WopiDiscovery;
use App\Service\Office\Wopi\WopiDiscoveryParser;
use App\Service\Office\Wopi\WopiDocumentService;
use App\Service\Office\Wopi\WopiFileUpdate;
use App\Service\Office\Wopi\WopiLockStore;
use App\Service\Office\Wopi\WopiTimestamp;
use App\Service\Office\Wopi\WopiTokenService;
use App\Service\Usage\StorageQuotaService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class WopiHostTest extends TestCase
{
    private const SECRET = 'test-secret';

    private File $file;

    private WopiLockStore $locks;

    private EditedFileMarks $marks;

    /** @var (\Closure(): mixed)|null what the row says once nobody else can change it */
    private ?\Closure $whenLocked = null;
    private ?\Closure $whenFlushed = null;

    /** @var list<array{int, int}> the files that are to be read again, and after how many seconds */
    private array $asked = [];

    private bool $assistantOffered = true;

    public function testTokenIsScopedToOneFileAndExpires(): void
    {
        $tokens = $this->tokens();
        $now = 1_700_000_000;
        $token = $tokens->issue(9, 4, $now);

        $access = $tokens->verify($token, $now + 10);
        $this->assertNotNull($access);
        $this->assertSame(9, $access->fileId);
        $this->assertSame(4, $access->userId);

        $this->assertNull($tokens->verify($token, $now + WopiTokenService::TTL_SECONDS));
        $this->assertNull($tokens->verify($token.'x', $now));
        $this->assertNull($this->tokens('other-secret')->verify($token, $now));
    }

    public function testDiscoveryParserKeepsThePathAndPrefersEdit(): void
    {
        $xml = (string) file_get_contents(dirname(__DIR__, 4).'/Fixtures/wopi/discovery.xml');
        $map = WopiDiscoveryParser::parse($xml);

        $this->assertSame('/browser/abc/cool.html?', $map['docx']['path']);
        $this->assertTrue($map['docx']['writable']);
        $this->assertSame('/browser/abc/cool.html?lang=en', $map['xlsx']['path']);
        $this->assertFalse($map['pdf']['writable']);
        $this->assertSame([], WopiDiscoveryParser::parse('<not-discovery/>'));
        $this->assertSame([], WopiDiscoveryParser::parse('not xml'));
    }

    public function testEditorUrlUsesThePublicHost(): void
    {
        $config = $this->config();
        $url = $config->editorUrl('/browser/abc/cool.html?', $config->wopiSrc(9));

        $this->assertStringStartsWith('http://localhost:9981/browser/abc/cool.html?WOPISrc=', $url);
        $this->assertStringContainsString(rawurlencode('http://backend:80/api/v1/wopi/files/9'), $url);
        $this->assertSame('http://localhost:5173', $config->postMessageOrigin());
        $this->assertSame('http://collabora:9980', $config->discoverySource());
    }

    public function testTheVersionIsATimeThatAlsoKnowsTheBytes(): void
    {
        $version = self::versionOf('before');
        $this->assertMatchesRegularExpression('/^2023-11-14T22:13:20\.\d{6}0Z$/', $version);
        $this->assertTrue(WopiTimestamp::matches($version, $version));
        $this->assertTrue(WopiTimestamp::matches(substr($version, 0, -2).'Z', $version));
        $this->assertFalse(WopiTimestamp::matches(self::versionOf('after'), $version), 'Somebody else wrote in the same second.');
        $this->assertFalse(WopiTimestamp::matches(self::versionOf('before', 1_700_000_005), $version));
        $this->assertFalse(WopiTimestamp::matches('', $version));
        $this->assertTrue(WopiTimestamp::matches('2023-11-14T22:13:20Z', WopiTimestamp::format(1_700_000_000, '000000000000')));
    }

    public function testLockConflictReturnsTheCurrentLock(): void
    {
        $locks = new WopiLockStore(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $this->assertTrue($locks->lock(3, 'alpha')['ok']);
        $conflict = $locks->lock(3, 'beta');
        $this->assertFalse($conflict['ok']);
        $this->assertSame('alpha', $conflict['current']);
        $this->assertTrue($locks->relock(3, 'alpha', 'beta')['ok']);
        $this->assertTrue($locks->refresh(3, 'beta')['ok']);
        $this->assertFalse($locks->unlock(3, 'alpha')['ok']);
        $this->assertTrue($locks->unlock(3, 'beta')['ok']);
        $this->assertSame('', $locks->current(3));
    }

    public function testCheckFileInfoShape(): void
    {
        $dir = $this->tempDir();
        $this->stored($dir);
        $service = $this->service($dir);
        $this->file->setUpdatedAt(1_700_009_999);
        $token = $this->tokens()->issue(9, 4);
        $access = $this->tokens()->verify($token);
        $this->assertNotNull($access);

        $result = $service->checkFileInfo($access);

        $this->assertSame(Response::HTTP_OK, $result->status);
        $this->assertSame('notes.docx', $result->json['BaseFileName']);
        $this->assertSame(12, $result->json['Size']);
        $this->assertSame('4', $result->json['OwnerId']);
        $this->assertSame('4', $result->json['UserId']);
        $this->assertSame('Ada', $result->json['UserFriendlyName']);
        $this->assertTrue($result->json['UserCanWrite']);
        $this->assertTrue($result->json['SupportsLocks']);
        $this->assertTrue($result->json['SupportsUpdate']);
        $this->assertTrue($result->json['UserCanNotWriteRelative']);
        $this->assertTrue($result->json['EnableInsertRemoteImage']);
        $this->assertSame('http://localhost:5173', $result->json['PostMessageOrigin']);
        $this->assertSame(self::versionOf('before'), $result->json['LastModifiedTime'], 'The bytes count, not the last change of the row.');

        unlink($dir.'/notes.docx');
        $this->assertSame(Response::HTTP_NOT_FOUND, $service->checkFileInfo($access)->status);
    }

    public function testPutFileRejectsAStaleTimestampWithoutWriting(): void
    {
        $dir = $this->tempDir();
        $path = $this->stored($dir);
        $service = $this->service($dir);
        $access = $this->tokens()->verify($this->tokens()->issue(9, 4));
        $this->assertNotNull($access);
        $this->assertTrue($this->locks->lock(9, 'held')['ok']);

        $result = $service->putFile($access, 'after', self::versionOf('before', 1_700_000_050), 'held');

        $this->assertSame(Response::HTTP_CONFLICT, $result->status);
        $this->assertSame(WopiDocumentService::CONFLICT_CODE, $result->json['COOLStatusCode']);
        $this->assertSame('before', (string) file_get_contents($path));
    }

    public function testPutFileWritesAndBumpsTheTimestamp(): void
    {
        $dir = $this->tempDir();
        $this->stored($dir);
        $service = $this->service($dir, saves: 1);
        // A chat used the file since, or its text was read. Nobody else changed the document.
        $this->file->setUpdatedAt(1_700_000_077);
        $access = $this->tokens()->verify($this->tokens()->issue(9, 4));
        $this->assertNotNull($access);
        $this->file->setFileText('stale text');
        $this->file->setVectorState(File::VECTOR_STATE_VECTORIZED);
        $this->file->setChunkCount(3);
        $this->file->setThumbPath('posters/notes.jpg');
        mkdir($dir.'/posters');
        file_put_contents($dir.'/posters/notes.jpg', 'poster');
        $this->assertTrue($this->locks->lock(9, 'held')['ok']);

        $result = $service->putFile($access, 'after', self::versionOf('before'), 'held');

        $this->assertSame(Response::HTTP_OK, $result->status);
        $this->assertSame('after', (string) file_get_contents($dir.'/notes.docx'));
        $this->assertNotSame(self::versionOf('before'), $result->json['LastModifiedTime']);
        $this->assertSame('', $this->file->getFileText());
        $this->assertSame('uploaded', $this->file->getStatus());
        $this->assertSame([File::VECTOR_STATE_STALE, 3], [$this->file->getVectorState(), $this->file->getChunkCount()], 'It stays searchable, with the text before.');
        $this->assertFalse($this->file->isStale(), 'The source of the file did not change, so nothing may replace these changes.');
        $this->assertTrue($this->marks->of('notes.docx')?->isSearchable);
        $this->assertNull($this->file->getThumbPath());
        $this->assertFileDoesNotExist($dir.'/posters/notes.jpg');
    }

    /** A chat edit or a restored version does not know this lock, and a storage keeps whole seconds only. */
    public function testPutFileSeesAnEditFromElsewhereInTheSameSecond(): void
    {
        $dir = $this->tempDir();
        $path = $this->stored($dir);
        $service = $this->service($dir);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $known = (string) $service->checkFileInfo($access)->json['LastModifiedTime'];
        file_put_contents($path, 'edited by the chat');
        touch($path, 1_700_000_000);

        $this->assertSame(Response::HTTP_CONFLICT, $service->putFile($access, 'after', $known, 'held')->status);
        $this->assertSame('edited by the chat', (string) file_get_contents($path));
    }

    public function testPutFileRejectsAnUnlockedFileThatAlreadyHasBytes(): void
    {
        $dir = $this->tempDir();
        $path = $this->stored($dir);
        $service = $this->service($dir);
        $access = $this->tokens()->verify($this->tokens()->issue(9, 4));
        $this->assertNotNull($access);

        $result = $service->putFile($access, 'after', '', '');

        $this->assertSame(Response::HTTP_CONFLICT, $result->status);
        $this->assertSame('', $result->headers['X-WOPI-Lock']);
        $this->assertSame('before', (string) file_get_contents($path));
    }

    public function testPutFileOnAnEmptyUnlockedFileIsAllowed(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir.'/notes.docx', '');
        $service = $this->service($dir, fileSize: 0, saves: 1);
        $access = $this->tokens()->verify($this->tokens()->issue(9, 4));
        $this->assertNotNull($access);

        $result = $service->putFile($access, 'after', '', '');

        $this->assertSame(Response::HTTP_OK, $result->status);
        $this->assertSame('after', (string) file_get_contents($dir.'/notes.docx'));
    }

    public function testPutFileRejectsASavePastTheRemainingQuota(): void
    {
        $dir = $this->tempDir();
        $path = $this->stored($dir);
        $service = $this->service($dir, remainingBytes: 0);
        $access = $this->tokens()->verify($this->tokens()->issue(9, 4));
        $this->assertNotNull($access);
        $this->assertTrue($this->locks->lock(9, 'held')['ok']);

        $result = $service->putFile($access, str_repeat('x', 20), '', 'held');

        $this->assertSame(Response::HTTP_INSUFFICIENT_STORAGE, $result->status);
        $this->assertSame('before', (string) file_get_contents($path));
    }

    public function testLockWithAnOldLockRelocks(): void
    {
        $service = $this->service();
        $access = $this->tokens()->verify($this->tokens()->issue(9, 4));
        $this->assertNotNull($access);

        $this->assertSame(Response::HTTP_OK, $service->lock($access, 'LOCK', 'alpha', '')->status);
        $result = $service->lock($access, 'LOCK', 'beta', 'alpha');

        $this->assertSame(Response::HTTP_OK, $result->status);
        $this->assertSame('beta', $result->headers['X-WOPI-Lock']);
        $this->assertSame('beta', $this->locks->current(9));
    }

    /** The editor is told that it failed and still has the document. The database still says what the file was before. */
    public function testASaveTheDatabaseDoesNotTakeLeavesTheFileAsItWas(): void
    {
        $dir = $this->tempDir();
        $this->stored($dir);
        $service = $this->service($dir, flushes: 1);
        $this->whenFlushed = static fn () => throw new \RuntimeException('server has gone away');
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $service->putFile($access, 'after', self::versionOf('before'), 'held')->status);
        $this->assertSame('before', file_get_contents($dir.'/notes.docx'));
        $this->assertNotNull($this->marks->of('notes.docx'));
        $this->assertSame([], glob($dir.'/.{new,old}-*', \GLOB_BRACE));
        $this->assertSame(self::versionOf('before'), $service->checkFileInfo($access)->json['LastModifiedTime'], 'The next save of the same editor is good.');
    }

    /** These two have the same digits behind the second. */
    public function testTwoVersionsOfOneSecondWithTheSameDigitsAreToldApart(): void
    {
        $service = $this->service(saves: 2);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $this->assertSame(self::versionOf('document revision 632'), self::versionOf('document revision 724'));

        $first = $service->putFile($access, 'document revision 632', '', 'held')->json['LastModifiedTime'];
        $second = $service->putFile($access, 'document revision 724', $first, 'held')->json['LastModifiedTime'];

        $this->assertNotSame($first, $second);
        $this->assertSame(Response::HTTP_CONFLICT, $service->putFile($access, 'three', $first, 'held')->status);
    }

    public function testTwoSavesInTheSameSecondAreTwoVersions(): void
    {
        $service = $this->service(saves: 2);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');

        $first = $service->putFile($access, 'one', '', 'held')->json['LastModifiedTime'];
        $second = $service->putFile($access, 'two', $first, 'held');

        $this->assertSame(Response::HTTP_OK, $second->status);
        $this->assertNotSame($first, $second->json['LastModifiedTime']);
        $this->assertSame(Response::HTTP_CONFLICT, $service->putFile($access, 'three', $first, 'held')->status);
    }

    /** Collabora saves every few seconds while somebody types. The text is read once, when the last one is done. */
    public function testASavedFileIsReadAgainWhenTheEditorIsClosed(): void
    {
        $service = $this->service(saves: 2);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $this->assertSame(Response::HTTP_OK, $service->putFile($access, 'after', '', 'held')->status);
        $service->putFile($access, 'and more', '', 'held');
        $this->assertSame([[9, 1860]], $this->asked, 'Once, in case the editor breaks off.');
        $this->assertSame(File::VECTOR_STATE_NONE, $this->file->getVectorState(), 'It was not searchable before.');
        $this->assertFalse($this->marks->of('notes.docx')?->isSearchable);

        $this->assertSame(Response::HTTP_CONFLICT, $service->lock($access, 'UNLOCK', 'somebody else', '')->status);
        $this->assertCount(1, $this->asked);

        // A chat used the file meanwhile, which changes its status.
        $this->file->setStatus('processed')->setFileText('What an older version said');
        $service->lock($access, 'UNLOCK', 'held', '');
        $this->assertSame([[9, 1860], [9, 0]], $this->asked);
    }

    /** Collabora tells the person that the document is broken when this request fails, and the file is saved already. */
    public function testAQueueThatIsDownDoesNotRefuseTheEditor(): void
    {
        $attempts = 0;
        $queue = $this->createStub(MessageBusInterface::class);
        $queue->method('dispatch')->willReturnCallback(function (object $message, array $stamps) use (&$attempts): Envelope {
            return ++$attempts < 3 ? throw new TransportException('no connection') : $this->ask($message, $stamps);
        });
        $service = $this->service(saves: 2, queue: $queue);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $this->assertSame(Response::HTTP_OK, $service->putFile($access, 'after', '', 'held')->status);

        $this->assertSame(Response::HTTP_OK, $service->lock($access, 'UNLOCK', 'held', '')->status);
        $this->assertSame('', $this->locks->current(9));
        $this->assertNotNull($this->marks->of('notes.docx'), 'The file is still known to be unread.');

        $this->assertSame(2, $attempts, 'The save and the closing both asked.');
        $service->lock($access, 'LOCK', 'held', '');
        $service->putFile($access, 'and more', '', 'held');
        $this->assertSame([[9, 1860]], $this->asked, 'The next save asks again.');
    }

    /** That it has no text says nothing: reading a file costs, and nobody asked for it. */
    public function testAFileNobodyChangedIsNotReadAgain(): void
    {
        $service = $this->service();
        $access = $this->access();

        $service->lock($access, 'LOCK', 'held', '');
        $service->lock($access, 'UNLOCK', 'held', '');

        $this->assertSame([], $this->asked);
    }

    /** It was searchable until somebody saved it without a text, or the index did not take it. */
    public function testAFileThatIsNotInTheIndexForAReasonComesBackToIt(): void
    {
        foreach (['extracted' => true, 'error' => false] as $status => $isSearchable) {
            $service = $this->service(saves: 1);
            $this->file->setStatus($status)->setVectorState(File::VECTOR_STATE_FAILED);
            $access = $this->access();
            $service->lock($access, 'LOCK', 'held', '');
            $service->putFile($access, 'after', '', 'held');

            $this->assertSame([$isSearchable, File::VECTOR_STATE_NONE], [$this->marks->of('notes.docx')?->isSearchable, $this->file->getVectorState()], $status);
        }
    }

    /**
     * A chat the empty document was attached to gives it another status. It
     * still waits for its first text, which is searchable once it is saved.
     * A file of that status that could not be read for another reason is not.
     */
    public function testADocumentThatWaitsForItsFirstTextIsSearchableWhateverAChatDidToItsStatus(): void
    {
        foreach ([FileFailure::EMPTY_DOCUMENT => true, FileFailure::NO_TEXT => false] as $failure => $isSearchable) {
            $service = $this->service(saves: 1);
            $this->file->setStatus('processed')->setVectorState(File::VECTOR_STATE_FAILED, $failure);
            $access = $this->access();
            $service->lock($access, 'LOCK', 'held', '');
            $service->putFile($access, 'after', '', 'held');

            $this->assertSame($isSearchable, $this->marks->of('notes.docx')?->isSearchable, $failure);
        }
    }

    public function testASaveEndsTheIndexingOfTheVersionBefore(): void
    {
        $service = $this->service(saves: 1);
        $this->file->setStatus(FileIndexingRow::STATUS)->setVectorState(File::VECTOR_STATE_PENDING)->setChunkCount(40);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $service->putFile($access, 'after', '', 'held');

        $this->assertSame([File::VECTOR_STATE_NONE, 0], [$this->file->getVectorState(), $this->file->getChunkCount()], 'The run takes its entries along.');
        $this->assertTrue($this->marks->of('notes.docx')?->isSearchable, 'It is indexed once the editor is closed.');
    }

    public function testACopyThatIsOnlyOutdatedDoesNotBecomeSearchable(): void
    {
        $service = $this->service(saves: 1);
        $this->file->setSourceId('77')->setSourceEtag('"v1"')->setStale(true)->setVectorState(File::VECTOR_STATE_STALE);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $service->putFile($access, 'after', '', 'held');

        $this->assertFalse($this->marks->of('notes.docx')?->isSearchable);
        $this->assertSame(File::VECTOR_STATE_NONE, $this->file->getVectorState());
    }

    /** Else the next version from the cloud replaces the changes, or this one passes for it. */
    public function testACopyOfACloudFileIsAFileOfItsOwnOnceItWasChanged(): void
    {
        $service = $this->service(saves: 1);
        $this->file->setSource('nextcloud')->setSourceInstance('cloud-1')->setSourceId('77')->setSourceEtag('"v1"')->setKeepSynced(true)->setSourceDeletedAt(1_767_000_000);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $this->assertSame('77', $this->file->getSourceId(), 'Opening it changes nothing.');
        $service->putFile($access, 'after', '', 'held');

        $this->assertSame([null, null, null, null, false], [$this->file->getSourceId(), $this->file->getSourceInstance(), $this->file->getSourceEtag(), $this->file->getSourceDeletedAt(), $this->file->isKeepSynced()]);
        $this->assertSame('web_upload', $this->file->getSource());
    }

    /** An upload without an id finds its copy by the source and the name. */
    public function testACopyOnlyTheSourceTellsIsAFileOfItsOwnToo(): void
    {
        $service = $this->service(saves: 1);
        $this->file->setSource('owncloud')->setOriginalName('/Shared/notes.docx');
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $service->putFile($access, 'after', '', 'held');

        $this->assertSame(['web_upload', '/Shared/notes.docx'], [$this->file->getSource(), $this->file->getOriginalName()]);
    }

    public function testAnAttachmentOfAMailStillBelongsToIt(): void
    {
        $service = $this->service(saves: 1);
        $this->file->setSource('mail_attachment')->setSourceId('77');
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');
        $service->putFile($access, 'after', '', 'held');

        $this->assertSame(['mail_attachment', '77'], [$this->file->getSource(), $this->file->getSourceId()]);
    }

    /** The cloud stores its version elsewhere and deletes the one before. */
    public function testAVersionFromTheCloudThatCameFirstIsNotReplaced(): void
    {
        $dir = $this->tempDir();
        $this->stored($dir);
        file_put_contents($dir.'/newer.docx', 'from the cloud');
        $service = $this->service($dir, flushes: 1);
        $this->whenLocked = fn () => $this->file->setFilePath('newer.docx');
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');

        $result = $service->putFile($access, 'after', '', 'held');

        $this->assertSame([Response::HTTP_CONFLICT, ['COOLStatusCode' => 1010]], [$result->status, $result->json], 'The editor asks.');
        $this->assertSame(['before', 'from the cloud'], [file_get_contents($dir.'/notes.docx'), file_get_contents($dir.'/newer.docx')]);
        $this->assertNull($this->marks->of('newer.docx'));
    }

    /** Somebody set up a watch on the cloud file after the editor was opened. The next version from there would replace this one. */
    public function testACopyThatFollowsACloudByNowIsNotSaved(): void
    {
        $dir = $this->tempDir();
        $this->stored($dir);
        $service = $this->service($dir, flushes: 1);
        $this->file->setSource('nextcloud')->setSourceId('77');
        $this->whenLocked = fn () => $this->file->setKeepSynced(true);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');

        $this->assertSame(Response::HTTP_CONFLICT, $service->putFile($access, 'after', '', 'held')->status);
        $this->assertSame(['before', '77', true], [file_get_contents($dir.'/notes.docx'), $this->file->getSourceId(), $this->file->isKeepSynced()]);
    }

    public function testAFileDeletedMeanwhileIsNotSaved(): void
    {
        $dir = $this->tempDir();
        $this->stored($dir);
        $service = $this->service($dir);
        $this->whenLocked = static fn () => throw new EntityNotFoundException();
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');

        $this->assertSame(Response::HTTP_NOT_FOUND, $service->putFile($access, 'after', '', 'held')->status);
        $this->assertSame('before', file_get_contents($dir.'/notes.docx'));
    }

    /** That one still stores the text of the version before. The new version is read after it. */
    public function testSomebodyWhoReadsTheFileIsStillSeenAfterASave(): void
    {
        foreach ([[600, 'extracting'], [1000, 'uploaded']] as [$age, $status]) {
            $service = $this->service(saves: 1);
            $since = time() - $age;
            $this->file->setStatus('extracting')->setUpdatedAt($since);
            $access = $this->access();
            $service->lock($access, 'LOCK', 'held', '');
            $service->putFile($access, 'after', '', 'held');

            $this->assertSame($status, $this->file->getStatus());
            $this->assertSame('extracting' === $status, $since === $this->file->getUpdatedAt(), 'A reader that died is not waited for longer because somebody types.');
        }
    }

    public function testASaveIsGoodWithoutAPreview(): void
    {
        $service = $this->service(saves: 1, isPreviewQueueDown: true);
        $access = $this->access();
        $service->lock($access, 'LOCK', 'held', '');

        $this->assertSame(Response::HTTP_OK, $service->putFile($access, 'after', '', 'held')->status);
        $this->assertSame([[9, 1860]], $this->asked);
    }

    public function testEditSessionIsOwnerOnlyAndHidesWhenUnconfigured(): void
    {
        $owner = $this->user(4);
        $other = $this->user(8);
        $dir = $this->tempDir();
        file_put_contents($dir.'/notes.docx', 'before');
        $service = $this->service($dir, discoveryXml: (string) file_get_contents(dirname(__DIR__, 4).'/Fixtures/wopi/discovery.xml'));

        $denied = $service->editSession($other, 9);
        $this->assertSame(Response::HTTP_FORBIDDEN, $denied->status);

        $session = $service->editSession($owner, 9);
        $this->assertSame(Response::HTTP_OK, $session->status);
        $this->assertStringContainsString('WOPISrc=', (string) $session->json['editorUrl']);
        $verified = $this->tokens()->verify((string) $session->json['accessToken']);
        $this->assertNotNull($verified);
        $this->assertSame(9, $verified->fileId);
        $this->assertSame(4, $verified->userId);
        $this->assertSame(['notes.docx', true], [$session->json['fileName'], $session->json['canWrite']]);

        $off = new OfficeEditorConfig('', '', '', 'http://localhost:5173');
        $hidden = $this->service($dir, $off)->editSession($owner, 9);
        $this->assertSame(Response::HTTP_NOT_FOUND, $hidden->status);
    }

    /**
     * The answer about the file carries a key that opens the models of the
     * account. Whoever asks for the session with an API key could read it
     * there, and would reach more than that key was made for.
     */
    public function testOnlyADocumentOpenedInTheBrowserComesWithTheAssistant(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir.'/notes.docx', 'before');
        $told = function (bool $inBrowser, bool $offered) use ($dir): bool {
            $this->assistantOffered = $offered;
            $service = $this->service($dir, discoveryXml: (string) file_get_contents(dirname(__DIR__, 4).'/Fixtures/wopi/discovery.xml'));
            $access = $this->tokens()->verify((string) $service->editSession($this->user(4), 9, $inBrowser)->json['accessToken']);
            $this->assertNotNull($access);

            return \array_key_exists('UserPrivateInfo', $service->checkFileInfo($access)->json);
        };

        $this->assertTrue($told(inBrowser: true, offered: true));
        $this->assertFalse($told(inBrowser: false, offered: true));
        $this->assertFalse($told(inBrowser: true, offered: false));
    }

    public function testACopyThatFollowsACloudIsNotOpenedForEditing(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir.'/notes.docx', 'before');
        $service = $this->service($dir, discoveryXml: (string) file_get_contents(dirname(__DIR__, 4).'/Fixtures/wopi/discovery.xml'));
        $this->file->setKeepSynced(true);

        $this->assertSame(Response::HTTP_CONFLICT, $service->editSession($this->user(4), 9)->status);

        $this->file->setSourceDeletedAt(1_767_000_000);
        $this->assertSame(Response::HTTP_OK, $service->editSession($this->user(4), 9)->status, 'Nothing replaces it any more.');
    }

    private function tokens(string $secret = self::SECRET): WopiTokenService
    {
        return new WopiTokenService(new NullLogger(), $secret);
    }

    private function config(): OfficeEditorConfig
    {
        return new OfficeEditorConfig(
            'http://localhost:9981',
            'http://backend:80',
            'http://collabora:9980',
            'http://localhost:5173',
        );
    }

    private function service(?string $dir = null, ?OfficeEditorConfig $config = null, int $saves = 0, ?string $discoveryXml = null, int $fileSize = 12, int $remainingBytes = 1_073_741_824, ?MessageBusInterface $queue = null, bool $isPreviewQueueDown = false, ?int $flushes = null): WopiDocumentService
    {
        $dir ??= $this->tempDir();
        $file = new File();
        $id = new \ReflectionProperty(File::class, 'id');
        $id->setValue($file, 9);
        $file->setUserId(4);
        $file->setFileName('notes.docx');
        $file->setFilePath('notes.docx');
        $file->setFileSize($fileSize);
        $file->setFileType('docx');
        $file->setUpdatedAt(1_700_000_000);
        $file->setCreatedAt(1_700_000_000);
        $this->file = $file;

        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturnCallback(static function (int $id) use ($file): ?File {
            return 9 === $id ? $file : null;
        });
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): ?User => 4 === $id ? $this->user(4) : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->exactly($flushes ?? $saves))->method('flush')->willReturnCallback(function (): void {
            ($this->whenFlushed ?? static fn () => null)();
        });
        $em->method('refresh')->willReturnCallback(function (object $file, mixed $lock = null): void {
            if (LockMode::PESSIMISTIC_WRITE === $lock) {
                ($this->whenLocked ?? static fn () => null)();
            }
        });

        if ($saves > 0) {
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects($this->exactly($saves))->method('dispatch')->willReturnCallback(static fn (): Envelope => $isPreviewQueueDown ? throw new TransportException('no connection') : new Envelope(new \stdClass()));
        } else {
            $bus = $this->createStub(MessageBusInterface::class);
        }
        $converter = new OfficeConverterClient(new MockHttpClient(), new NullLogger(), 'http://collabora:9980', 1000);
        $responses = [];
        if (null !== $discoveryXml) {
            $responses[] = new MockResponse($discoveryXml, ['http_code' => 200]);
        }
        $discovery = new WopiDiscovery(
            new MockHttpClient($responses),
            new ArrayAdapter(),
            new NullLogger(),
            $config ?? $this->config(),
        );

        $this->locks = new WopiLockStore(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $this->marks = new EditedFileMarks($dir);
        $quota = $this->createStub(StorageQuotaService::class);
        $quota->method('getRemainingStorage')->willReturn($remainingBytes);

        return new WopiDocumentService(
            $files,
            $users,
            $this->tokens(),
            $discovery,
            $this->locks,
            new WopiFileUpdate($em, new DocumentThumbnailDispatcher($bus, $converter), $quota, $this->marks, new EditedFileQueue($queue ?? $this->queue(), new NullLogger()), new NullLogger(), $dir),
            $config ?? $this->config(),
            $this->assistant(),
            $dir,
        );
    }

    private function assistant(): EditorAssistant
    {
        $assistant = $this->createStub(EditorAssistant::class);
        $assistant->method('open')->willReturnCallback(fn (): bool => $this->assistantOffered);
        $assistant->method('settings')->willReturn(['UserPrivateInfo' => ['AIProviderAPIKey' => 'sk_editor']]);

        return $assistant;
    }

    private function queue(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback($this->ask(...));

        return $bus;
    }

    /** @param list<object> $stamps */
    private function ask(object $message, array $stamps): Envelope
    {
        $this->assertInstanceOf(ReadEditedFileMessage::class, $message);
        $delay = $stamps[0] ?? null;
        $this->asked[] = [$message->fileId, $delay instanceof DelayStamp ? intdiv($delay->getDelay(), 1000) : 0];

        return new Envelope($message);
    }

    private static function versionOf(string $bytes, int $unix = 1_700_000_000): string
    {
        return WopiTimestamp::format($unix, hash('xxh64', $bytes));
    }

    /** A document that was written at a time the tests know. */
    private function stored(string $dir): string
    {
        $path = $dir.'/notes.docx';
        file_put_contents($path, 'before');
        touch($path, 1_700_000_000);

        return $path;
    }

    private function access(): WopiAccess
    {
        $access = $this->tokens()->verify($this->tokens()->issue(9, 4));
        $this->assertNotNull($access);

        return $access;
    }

    private function user(int $id): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getDisplayName')->willReturn('Ada');

        return $user;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir().'/wopi-'.bin2hex(random_bytes(4));
        mkdir($dir);

        return $dir;
    }
}
