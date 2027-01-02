<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Command\SweepCloudWatchesCommand;
use App\Entity\ApiKey;
use App\Entity\CloudDelivery;
use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\ExternalIdentity;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\PlatformInstance;
use App\Entity\Prompt;
use App\Entity\SavedPrompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Message\ReadWatchedFile;
use App\Message\RunTaskOnWatchedFile;
use App\Model\WatchTry;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Service\CloudWatch\CloudFileReader;
use App\Service\CloudWatch\OutdatedCopies;
use App\Service\CloudWatch\QuietPeriod;
use App\Service\CloudWatch\ReadingSlots;
use App\Service\CloudWatch\TaskFile;
use App\Service\CloudWatch\WatchedFileReading;
use App\Service\CloudWatch\WatchedFileRun;
use App\Service\CloudWatch\WatchLifecycleEffect;
use App\Service\CloudWatch\WatchLimits;
use App\Service\CloudWatch\WatchLocks;
use App\Service\CloudWatch\WatchPromoter;
use App\Service\CloudWatch\WatchPublisher;
use App\Service\CloudWatch\WatchTasks;
use App\Service\File\CloudFilesConfig;
use App\Service\File\CloudFileStatusCache;
use App\Service\File\CloudFileVersion;
use App\Service\File\FileFailure;
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\ReaderOutage;
use App\Service\File\UploadOptions;
use App\Service\Iam\Erasure\CloudWatchEraser;
use App\Service\Iam\Erasure\UserErasure;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskDeletion;
use App\Service\SavedTask\SavedTaskDelivery;
use App\Service\SavedTask\SavedTaskRunner;
use App\Service\SavedTask\SavedTaskService;
use App\Tests\Support\KeptMessages;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Watches: the person's API, the instance index, and what a lifecycle event does.
 */
final class CloudWatchTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    /** Two steps that need no tool, with ids no planner would give them. */
    private const array STEPS = [
        ['id' => 'step_1', 'capability' => 'chat', 'depends_on' => [], 'params' => []],
        ['id' => 'step_2', 'capability' => 'chat', 'depends_on' => ['step_1'], 'params' => []],
    ];

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testWatchesAreAbsentWhileTheFeatureIsOff(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, CloudFilesConfig::GROUP, CloudFilesConfig::ENABLED, '0');
        $this->em->flush();
        $user = $this->person('off');
        $this->authenticateClient($this->client, $user);

        $this->client->request('GET', '/api/v1/cloud/watches');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('feature_not_configured', $this->json()['error']);

        $this->client->request('GET', '/api/v1/cloud/watches/options');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAPersonCanWatchAFolderPauseItAndStopIt(): void
    {
        $this->enable();
        $cloud = $this->cloud('watch');
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'target_kind' => 'folder',
            'target_id' => '1234',
            'target_path' => 'Incoming',
            'preset' => 'keep_searchable',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $id = $this->json()['id'];
        self::assertSame('active', $this->json()['state']);
        self::assertSame('keep_searchable', $this->json()['preset']);

        $this->client->request('GET', '/api/v1/cloud/watches', server: $cloud['server']);
        self::assertSame($id, $this->json()['items'][0]['id']);
        self::assertSame(0, $this->json()['paused_count']);

        $this->client->request('PATCH', '/api/v1/cloud/watches/'.$id, server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: '{"state":"paused"}');
        self::assertSame('paused', $this->json()['state']);
        self::assertSame('by_owner', $this->json()['reason']);

        $this->client->request('PATCH', '/api/v1/cloud/watches/'.$id, server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: '{"state":"active","handle_waiting":true}');
        self::assertSame('active', $this->json()['state']);
        self::assertSame(0, $this->json()['waiting']);

        $this->client->request('DELETE', '/api/v1/cloud/watches/'.$id, server: $cloud['server']);
        self::assertSame('stopped', $this->json()['state']);
        $this->client->request('GET', '/api/v1/cloud/watches', server: $cloud['server']);
        self::assertSame([], $this->json()['items']);
    }

    public function testTheDialogOptionsAreThisPersonsShortcutsAndFolders(): void
    {
        $this->enable();
        $cloud = $this->cloud('options');
        $ownerId = (int) $cloud['user']->getId();
        $prompt = (new SavedPrompt())
            ->setUserId($ownerId)
            ->setName('Vendor line')
            ->setCommand('vendor')
            ->setBody('Extract the vendor, the date and the total.');
        $this->em->persist($prompt);
        $file = new File();
        $file->setUserId($ownerId);
        $file->setFileName('inv.txt');
        $file->setFilePath('/uploads/inv.txt');
        $file->setFileType('txt');
        $file->setFileSize(8);
        $file->setFileMime('text/plain');
        $file->setStatus('uploaded');
        $file->setGroupKey('Invoices');
        $this->em->persist($file);
        $year = new File();
        $year->setUserId($ownerId);
        $year->setFileName('2026.txt');
        $year->setFilePath('/uploads/2026.txt');
        $year->setFileType('txt');
        $year->setFileSize(4);
        $year->setFileMime('text/plain');
        $year->setStatus('uploaded');
        $year->setGroupKey('2026');
        $this->em->persist($year);
        $other = $this->person('other-options');
        $foreign = (new SavedPrompt())
            ->setUserId((int) $other->getId())
            ->setName('Secret')
            ->setCommand('secret')
            ->setBody('Not yours.');
        $this->em->persist($foreign);
        $this->em->flush();

        $this->client->request('GET', '/api/v1/cloud/watches/options', server: $cloud['server']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $body = $this->json();
        self::assertSame(['en', 'de', 'es', 'fr', 'tr'], $body['languages']);
        self::assertSame([], $body['tasks']);
        self::assertSame('Vendor line', $body['shortcuts'][0]['name']);
        self::assertSame('vendor', $body['shortcuts'][0]['command']);
        self::assertSame('Extract the vendor, the date and the total.', $body['shortcuts'][0]['body']);
        $invoices = null;
        $yearCount = null;
        foreach ($body['folders'] as $folder) {
            self::assertIsString($folder['group_key']);
            if ('Invoices' === $folder['group_key']) {
                $invoices = $folder['file_count'];
            }
            if ('2026' === $folder['group_key']) {
                $yearCount = $folder['file_count'];
            }
        }
        self::assertSame(1, $invoices);
        self::assertSame(1, $yearCount);
        self::assertCount(1, $body['shortcuts']);
        self::assertCount(2, $body['folders']);
    }

    public function testTheCapRefusesAnotherWatch(): void
    {
        $this->enable();
        static::getContainer()->get(ConfigRepository::class)->setValue(0, CloudFilesConfig::GROUP, CloudFilesConfig::WATCHES_PER_PERSON, '1');
        $cloud = $this->cloud('cap');
        $body = json_encode(['target_kind' => 'folder', 'target_id' => '1', 'target_path' => 'A', 'preset' => 'keep_searchable'], JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: $body);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode(['target_kind' => 'file', 'target_id' => '2', 'target_path' => 'B', 'preset' => 'keep_searchable'], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('watch_cap', $this->json()['error']);
        self::assertStringContainsString('the most allowed', $this->json()['message']);
    }

    public function testAWatchDoesNotKeepFilesInTheFolderOfAProject(): void
    {
        $this->enable();
        $cloud = $this->cloud('project');
        $body = json_encode(['target_kind' => 'folder', 'target_id' => '1', 'target_path' => 'A', 'preset' => 'keep_searchable', 'group_key' => 'project:11111111-1111-1111-1111-111111111111'], JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: $body);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testAFileKeyCannotWatch(): void
    {
        $this->enable();
        $cloud = $this->cloud('filescope', ['files']);
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: '{"target_kind":"folder","target_id":"1","preset":"keep_searchable"}');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testTheSameVersionIsAlreadyHandledAndReconcileSortsTheRest(): void
    {
        $this->enable();
        $cloud = $this->cloud('file');
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'target_kind' => 'file',
            'target_id' => '5678',
            'target_path' => 'contract.docx',
            'preset' => 'keep_searchable',
        ], JSON_THROW_ON_ERROR));
        $id = $this->json()['id'];
        $path = tempnam(sys_get_temp_dir(), 'watch');
        self::assertIsString($path);
        file_put_contents($path, 'hello');
        $upload = new UploadedFile($path, 'contract.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
        $this->client->request('POST', '/api/v1/cloud/watches/'.$id.'/files', ['id' => '999', 'version' => 'v1', 'name' => 'other.docx', 'event' => 'created'], ['file' => $upload], $cloud['server']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $upload = new UploadedFile($path, 'contract.docx', 'text/plain', null, true);
        $this->client->request('POST', '/api/v1/cloud/watches/'.$id.'/files', ['id' => '5678', 'version' => 'v1', 'name' => 'contract.docx', 'event' => 'created'], ['file' => $upload], $cloud['server']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('waiting', $this->json()['state']);

        $this->client->request('POST', '/api/v1/cloud/watches/'.$id.'/files', ['id' => '5678', 'version' => 'v1', 'name' => 'contract.docx', 'event' => 'created'], ['file' => new UploadedFile($path, 'contract.docx', 'text/plain', null, true)], $cloud['server']);
        self::assertSame('already_handled', $this->json()['state']);

        $this->client->request('POST', '/api/v1/cloud/watches/'.$id.'/reconcile', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode(['items' => [
            ['id' => '5678', 'version' => 'v1'],
            ['id' => '5679', 'version' => 'v2'],
        ]], JSON_THROW_ON_ERROR));
        self::assertSame(['5679'], $this->json()['process']);
        self::assertSame(['5678'], $this->json()['forget']);
    }

    public function testAnInboundUploadIsNotAnOwnWrite(): void
    {
        $this->enable();
        $cloud = $this->cloud('inbound');
        $identityId = $cloud['identity']->getId();
        self::assertIsInt($identityId);
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'target_kind' => 'folder',
            'target_id' => 'incoming',
            'target_path' => 'Incoming',
            'preset' => 'keep_searchable',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $watchId = $this->json()['id'];
        if (!is_int($watchId) && !is_string($watchId)) {
            self::fail('The watch id is missing.');
        }
        $path = tempnam(sys_get_temp_dir(), 'watch');
        self::assertIsString($path);
        file_put_contents($path, 'notes');
        $before = $this->deliveriesFor($identityId);

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $path);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('waiting', $this->json()['state']);
        self::assertNull($this->json()['reason']);

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $path);
        self::assertSame('already_handled', $this->json()['state']);

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $path);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('waiting', $this->json()['state']);
        self::assertNull($this->json()['reason']);
        self::assertSame($before, $this->deliveriesFor($identityId));

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v3', $path, true);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('skipped', $this->json()['state']);
        self::assertSame('own_write', $this->json()['reason']);
        self::assertSame($before, $this->deliveriesFor($identityId));

        $this->recordCopyOut((int) $cloud['user']->getId(), $identityId, 'doc-1');
        self::assertSame($before + 1, $this->deliveriesFor($identityId));

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v4', $path);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('skipped', $this->json()['state']);
        self::assertSame('own_write', $this->json()['reason']);
        self::assertSame($before + 1, $this->deliveriesFor($identityId));

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-2', 'v1', $path);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('waiting', $this->json()['state']);
        self::assertNull($this->json()['reason']);
        self::assertSame($before + 1, $this->deliveriesFor($identityId));
    }

    public function testAFileOfASearchableWatchIsReadBeforeItCountsAsDone(): void
    {
        $this->enable();
        $cloud = $this->cloud('read');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertSame('waiting', $this->json()['state'], (string) $this->client->getResponse()->getContent());

        $this->settle($watchId);
        $this->sweep();

        $item = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame(CloudWatchItem::STATE_DONE, $item->getState(), (string) $item->getReason());
        $file = $this->em->find(File::class, $item->getFileId());
        self::assertInstanceOf(File::class, $file);
        self::assertStringContainsString('The contract runs until March.', $file->getFileText(), 'The file counts as done, but nobody read it.');
        self::assertSame('vectorized', $file->getStatus());
        self::assertSame(File::VECTOR_STATE_VECTORIZED, $file->getVectorState());
        self::assertSame('Contracts', $file->getGroupKey());
        self::assertFalse($file->isIncoming(), 'A file of a watch goes into its knowledge folder, not into Incoming.');
        self::assertTrue($file->isKeepSynced());
    }

    public function testANewVersionTakesThePlaceOfTheOneBefore(): void
    {
        $this->enable();
        $cloud = $this->cloud('versions');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $first = $this->itemOf($watchId, 'doc-1', 'v1')->getFileId();

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        $this->settle($watchId);
        $this->sweep();

        $files = $this->em->getRepository(File::class)->findBy(['userId' => $cloud['user']->getId(), 'sourceId' => 'doc-1']);
        self::assertCount(1, $files, 'Two versions of one cloud file answer side by side.');
        self::assertSame($first, $files[0]->getId(), 'Chats and projects that use the file lost it with its new version.');
        self::assertSame('v2', $files[0]->getSourceEtag());
        self::assertStringContainsString('until June', $files[0]->getFileText());
        self::assertStringNotContainsString('until March', $files[0]->getFileText());
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v2')->getState());
    }

    public function testAVersionThatWasReplacedBeforeItWasReadIsLeftOut(): void
    {
        $this->enable();
        $cloud = $this->cloud('replaced');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        // Settled, so it keeps its place in the queue, and then a newer one arrives.
        $this->settle($watchId);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        $this->settle($watchId);
        $this->sweep();

        self::assertSame(CloudWatchItem::STATE_SKIPPED, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        $current = $this->itemOf($watchId, 'doc-1', 'v2');
        self::assertSame(CloudWatchItem::STATE_DONE, $current->getState());
        self::assertStringContainsString('until June', (string) $this->em->find(File::class, $current->getFileId())?->getFileText());
    }

    public function testAVersionThatIsSearchableInTheFolderAlreadyIsNotReadAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('twice');
        $first = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($first, $cloud['server'], 'doc-1');
        $fileId = $this->itemOf($first, 'doc-1', 'v1')->getFileId();

        $second = $this->searchableWatch($cloud['server'], 'Contracts', 'second');
        $this->sendWatchFile($second, $cloud['server'], 'doc-1', 'v1', $this->notes());

        self::assertSame(CloudWatchItem::STATE_DONE, $this->json()['state']);
        self::assertSame($fileId, $this->itemOf($second, 'doc-1', 'v1')->getFileId());
        self::assertSame(File::VECTOR_STATE_VECTORIZED, $this->em->find(File::class, $fileId)?->getVectorState());
    }

    /** Its content did not change, so it stays searchable and costs no second reading. */
    public function testAVersionThatIsSearchableInAnotherFolderMovesIntoTheFolderOfTheWatch(): void
    {
        $this->enable();
        $cloud = $this->cloud('moves');
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'FILE_ANALYSIS_MONTHLY', '1');
        $this->newFile($first = $this->searchableWatch($cloud['server'], 'Contracts'), $cloud['server'], 'doc-1');
        $fileId = (int) $this->itemOf($first, 'doc-1', 'v1')->getFileId();

        $second = $this->searchableWatch($cloud['server'], 'Archive', 'second');
        $this->sendWatchFile($second, $cloud['server'], 'doc-1', 'v1', $this->notes());

        self::assertSame(CloudWatchItem::STATE_DONE, $this->json()['state'], (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        $file = $this->em->find(File::class, $fileId);
        self::assertInstanceOf(File::class, $file);
        self::assertSame(['Archive', File::VECTOR_STATE_VECTORIZED], [$file->getGroupKey(), $file->getVectorState()]);
        self::assertStringContainsString('until March', $file->getFileText());
        self::assertSame([$fileId], static::getContainer()->get(VectorStorageFacade::class)->getFileIdsByGroupKey((int) $cloud['user']->getId(), 'Archive'), 'Its vectors stayed in the other folder.');
        self::assertSame(1, $this->filesRead($cloud['user']));
    }

    /** Such a watch may be older than the rule that refuses it. */
    public function testAWatchThatNamesTheFolderOfAProjectStoresNothingThere(): void
    {
        $this->enable();
        $cloud = $this->cloud('oldwatch');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->em->find(CloudWatch::class, $watchId)?->setGroupKey('project:11111111-1111-1111-1111-111111111111');
        $this->em->flush();

        $this->newFile($watchId, $cloud['server'], 'doc-1');

        $file = $this->em->find(File::class, (int) $this->itemOf($watchId, 'doc-1', 'v1')->getFileId());
        self::assertInstanceOf(File::class, $file);
        self::assertStringContainsString('until March', $file->getFileText());
        self::assertStringStartsNotWith('project:', (string) $file->getGroupKey());
    }

    public function testAFileInAProjectStaysThereWhenAWatchStoresIt(): void
    {
        $this->enable();
        $cloud = $this->cloud('inproject');
        $project = 'project:11111111-1111-1111-1111-111111111111';
        $this->newFile($first = $this->searchableWatch($cloud['server'], 'Contracts'), $cloud['server'], 'doc-1');
        $fileId = (int) $this->itemOf($first, 'doc-1', 'v1')->getFileId();
        $this->em->find(File::class, $fileId)?->setGroupKey($project);
        $this->em->flush();
        $vectors = static::getContainer()->get(VectorStorageFacade::class);
        $vectors->updateGroupKey((int) $cloud['user']->getId(), $fileId, $project);

        $second = $this->searchableWatch($cloud['server'], 'Archive', 'second');
        $this->sendWatchFile($second, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->em->clear();
        self::assertSame($project, $this->em->find(File::class, $fileId)?->getGroupKey(), 'The same version took it out of the project.');

        $this->sendWatchFile($first, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        $this->settle($first);
        $this->sweep();
        $file = $this->em->find(File::class, $fileId);
        self::assertInstanceOf(File::class, $file);
        self::assertSame($project, $file->getGroupKey(), 'A new version took it out of the project.');
        self::assertStringContainsString('until June', $file->getFileText());
        self::assertSame([$fileId], static::getContainer()->get(VectorStorageFacade::class)->getFileIdsByGroupKey((int) $cloud['user']->getId(), $project));
    }

    public function testAVersionStaysUntilTheNextOneIsStored(): void
    {
        $this->enable();
        $cloud = $this->cloud('notstored');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $copy = (int) $this->itemOf($watchId, 'doc-1', 'v1')->getFileId();
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'STORAGE_GB', '1');
        $this->em->getConnection()->executeStatement('UPDATE BFILES SET BFILESIZE = 1073741824 WHERE BID = ?', [$copy]);

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));

        self::assertResponseStatusCodeSame(409);
        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_WAITING, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'The last version that arrived is lost.');
        self::assertGreaterThan(time() + 60, $this->em->find(File::class, $copy)?->getExpiresAt());
        self::assertNull(static::getContainer()->get(CloudWatchItemRepository::class)->findVersion($watchId, 'doc-1', 'v2'), 'The cloud cannot send the version again.');
    }

    /** Two requests of the cloud may overlap: the older version is then stored after the newer one arrived. */
    public function testOnlyVersionsThatCameBeforeAreLeftOut(): void
    {
        $this->enable();
        $cloud = $this->cloud('overlap');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        foreach (['v1', 'v2', 'v3'] as $version) {
            $this->em->persist(new CloudWatchItem($watchId, 'doc-1', $version, CloudWatchItem::STATE_WAITING));
            $this->em->flush();
        }

        $before = static::getContainer()->get(CloudWatchItemRepository::class)->waitingBefore($this->itemOf($watchId, 'doc-1', 'v2'));

        self::assertSame(['v1'], array_map(static fn (CloudWatchItem $item): string => $item->getVersion(), $before), 'A version that arrived later is lost.');
    }

    public function testAVersionANewerOneOvertookStaysLeftOut(): void
    {
        $this->enable();
        $cloud = $this->cloud('overtaken');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $this->client->disableReboot();
        $overtake = new class($watchId) {
            public function __construct(private readonly int $watchId)
            {
            }

            public function postPersist(PostPersistEventArgs $stored): void
            {
                if ($stored->getObject() instanceof File) {
                    $stored->getObjectManager()->getConnection()->executeStatement(
                        'UPDATE BCLOUDWATCHITEMS SET BSTATE = ?, BREASON = ? WHERE BWATCHID = ? AND BVERSION = ?',
                        [CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_GONE, $this->watchId, 'v1'],
                    );
                }
            }
        };
        $this->em->getEventManager()->addEventListener(Events::postPersist, $overtake);

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());

        self::assertSame(['skipped', 'gone'], [$this->json()['state'], $this->json()['reason']]);
        self::assertNull($this->itemOf($watchId, 'doc-1', 'v1')->getFileId());
    }

    public function testAnOldVersionThatComesLateDoesNotReplaceTheNewOne(): void
    {
        $this->enable();
        $cloud = $this->cloud('late');
        $first = $this->searchableWatch($cloud['server'], 'Contracts');
        $second = $this->searchableWatch($cloud['server'], 'Contracts', 'second');
        $new = 'The contract runs until June.';
        foreach ([[$first, 'v1', $this->notes()], [$first, 'v2', $this->notes($new)], [$second, 'v2', $this->notes($new)]] as [$watchId, $version, $path]) {
            $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', $version, $path);
            self::assertResponseIsSuccessful();
        }

        $this->sendWatchFile($second, $cloud['server'], 'doc-1', 'v1', $this->notes());

        self::assertSame(['skipped', 'gone'], [$this->json()['state'], $this->json()['reason']]);
        $this->settle($first);
        $this->settle($second);
        $this->sweep();
        $item = $this->itemOf($second, 'doc-1', 'v2');
        self::assertSame(CloudWatchItem::STATE_DONE, $item->getState());
        $file = $this->em->find(File::class, $item->getFileId());
        self::assertInstanceOf(File::class, $file);
        self::assertSame('v2', $file->getSourceEtag());
        self::assertStringContainsString('until June', $file->getFileText());
    }

    /** Nothing in the upload says which version is older. The cloud says every hour which one is current. */
    public function testANewVersionThatALateOlderOneReplacedIsSentAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('wrongorder');
        $new = 'The contract runs until June.';
        $first = $this->searchableWatch($cloud['server'], 'Contracts');
        $second = $this->searchableWatch($cloud['server'], 'Contracts', 'second');
        $this->sendWatchFile($first, $cloud['server'], 'doc-1', 'v2', $this->notes($new));
        $this->sendWatchFile($second, $cloud['server'], 'doc-1', 'v2', $this->notes($new));
        $this->settle($first);
        $this->settle($second);
        $this->sweep();
        $fileId = (int) $this->itemOf($first, 'doc-1', 'v2')->getFileId();
        self::assertSame(1, $this->countsOf($first)['done']);
        self::assertSame(['process' => [], 'forget' => ['doc-1']], $this->reconcile($first, $cloud['server'], 'doc-1', 'v2'));

        $this->sendWatchFile($second, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->em->clear();
        self::assertSame('v1', $this->em->find(File::class, $fileId)?->getSourceEtag());

        self::assertSame(['process' => ['doc-1'], 'forget' => []], $this->reconcile($first, $cloud['server'], 'doc-1', 'v2'));
        self::assertSame(0, $this->countsOf($first)['done']);
        $this->sendWatchFile($first, $cloud['server'], 'doc-1', 'v2', $this->notes($new));
        self::assertSame('waiting', $this->json()['state'], 'The current version counts as the older one.');
        $this->settle($first);
        $this->settle($second);
        $this->sweep();

        $file = $this->em->find(File::class, $fileId);
        self::assertInstanceOf(File::class, $file);
        self::assertSame(['v2', File::VECTOR_STATE_VECTORIZED], [$file->getSourceEtag(), $file->getVectorState()]);
        self::assertStringContainsString('until June', $file->getFileText());
        self::assertSame(['process' => [], 'forget' => ['doc-1']], $this->reconcile($first, $cloud['server'], 'doc-1', 'v2'));
    }

    /** The order in which a version came to somebody else, or to a watch that still waits, must not keep it out. */
    public function testTheCurrentVersionComesBackWhateverOtherWatchesHaveOfIt(): void
    {
        $this->enable();
        $cloud = $this->cloud('others');
        $new = 'The contract runs until June.';
        $colleague = $this->personOn('colleague', $cloud['instance_id'], 'grace');
        $theirs = $this->searchableWatch($colleague['server'], 'Contracts');
        $mine = $this->searchableWatch($cloud['server'], 'Contracts');
        $held = $this->searchableWatch($cloud['server'], 'Contracts', 'second');
        foreach ([[$theirs, $colleague], [$mine, $cloud], [$held, $cloud]] as [$watchId, $person]) {
            $this->sendWatchFile($watchId, $person['server'], 'doc-1', 'v2', $this->notes($new));
            self::assertResponseIsSuccessful();
        }
        $this->itemOf($held, 'doc-1', 'v2')->mark(CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING);
        $this->em->flush();
        static::getContainer()->get(CloudWatchRepository::class)->tally($held, 'waiting');
        $this->settle($theirs);
        $this->settle($mine);
        $this->sweep();
        $this->sendWatchFile($mine, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertSame('waiting', $this->json()['state']);

        self::assertSame(['process' => ['doc-1'], 'forget' => []], $this->reconcile($mine, $cloud['server'], 'doc-1', 'v2'));
        self::assertSame([0, 0], [$this->countsOf($mine)['done'], $this->countsOf($held)['waiting']]);
        self::assertSame(1, $this->countsOf($theirs)['done'], 'The file of somebody else is not concerned.');
        $this->sendWatchFile($mine, $cloud['server'], 'doc-1', 'v2', $this->notes($new));
        self::assertSame('waiting', $this->json()['state'], 'The current version counts as the older one.');
        $this->settle($mine);
        $this->sweep();

        $file = $this->em->find(File::class, $this->itemOf($mine, 'doc-1', 'v2')->getFileId());
        self::assertSame(['v2', File::VECTOR_STATE_VECTORIZED], [$file?->getSourceEtag(), $file?->getVectorState()]);
        self::assertStringContainsString('until June', (string) $file?->getFileText());
        self::assertSame(['process' => [], 'forget' => ['doc-1']], $this->reconcile($mine, $cloud['server'], 'doc-1', 'v2'));
    }

    public function testOnlyAVersionThatIsWantedAndNotAtWorkIsSentAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('notagain');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $forgotten = ['process' => [], 'forget' => ['doc-1']];
        $this->em->persist(new CloudWatchItem($watchId, 'doc-1', 'v2', CloudWatchItem::STATE_WAITING));
        $this->em->flush();
        $row = ['BWATCHID' => $watchId, 'BVERSION' => 'v2'];

        foreach ([
            'It is being stored.' => [CloudWatchItem::STATE_WAITING, null],
            'It is being read.' => [CloudWatchItem::STATE_RUNNING, null],
            'It is too large, and would be sent every hour.' => [CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_TOO_LARGE],
            'Synaplan wrote it itself.' => [CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_OWN_WRITE],
        ] as $why => [$state, $reason]) {
            self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BCLOUDWATCHITEMS WHERE BWATCHID = ? AND BVERSION = ?', array_values($row)));
            $this->em->getConnection()->update('BCLOUDWATCHITEMS', ['BSTATE' => $state, 'BREASON' => $reason], $row);
            self::assertSame($forgotten, $this->reconcile($watchId, $cloud['server'], 'doc-1', 'v2'), $why);
        }

        $this->em->getConnection()->update('BCLOUDWATCHITEMS', ['BSTATE' => CloudWatchItem::STATE_SKIPPED, 'BREASON' => CloudWatchItem::REASON_GONE], $row);
        $this->em->getConnection()->update('BCLOUDWATCHES', ['BSTATE' => CloudWatch::STATE_PAUSED], ['BID' => $watchId]);
        self::assertSame($forgotten, $this->reconcile($watchId, $cloud['server'], 'doc-1', 'v2'), 'For a paused watch the app only counts.');
        $this->em->getConnection()->update('BCLOUDWATCHES', ['BSTATE' => CloudWatch::STATE_ACTIVE], ['BID' => $watchId]);
        self::assertSame(['process' => ['doc-1'], 'forget' => []], $this->reconcile($watchId, $cloud['server'], 'doc-1', 'v2'));
    }

    /** Somebody who takes a file out of Synaplan does not want it back an hour later. */
    public function testADeletedFileIsNotSentAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('takenout');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $this->em->getConnection()->delete('BFILES', ['BID' => $this->itemOf($watchId, 'doc-1', 'v1')->getFileId()]);

        self::assertSame(['process' => [], 'forget' => ['doc-1']], $this->reconcile($watchId, $cloud['server'], 'doc-1', 'v1'));
    }

    public function testAMessageOfAnEarlierTryDoesNotStartALaterOne(): void
    {
        $this->enable();
        $cloud = $this->cloud('generation');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $itemId = (int) $this->queued($watchId, $cloud['server'])->getId();
        $items = static::getContainer()->get(CloudWatchItemRepository::class);
        self::assertNotNull($items->take($itemId, time()));
        self::assertTrue($items->putBack($itemId, new WatchTry(2)));

        self::assertNull($items->take($itemId, time()), 'The message of the first try came twice and did not wait.');
        self::assertFalse($items->keepInQueue($itemId));
        self::assertSame('retry_2', $items->take($itemId, time(), 2)?->getReason());
    }

    public function testAFileWhoseMessageWasLostGoesOnWithTheTryItWasAt(): void
    {
        $this->enable();
        $cloud = $this->cloud('losttry');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $itemId = (int) $this->queued($watchId, $cloud['server'])->getId();
        $container = static::getContainer();
        $items = $container->get(CloudWatchItemRepository::class);
        $bus = new KeptMessages();
        $promoter = new WatchPromoter($items, $container->get(CloudWatchRepository::class), new WatchLimits(), $this->em, $bus);

        foreach (['retry_4' => 4, 'interrupted' => 1] as $reason => $attempt) {
            $this->em->clear();
            $this->em->find(CloudWatchItem::class, $itemId)?->mark(CloudWatchItem::STATE_QUEUED, $reason);
            $this->em->flush();
            $this->age($watchId, WatchPromoter::LOST_SECONDS);
            $promoter->promote(time());

            $message = array_pop($bus->sent);
            self::assertInstanceOf(ReadWatchedFile::class, $message);
            self::assertSame($attempt, $message->attempt);
            // The message that was only late still counts: a queue of more than an hour would never end otherwise.
            self::assertSame($reason, $items->take($itemId, time(), $attempt)?->getReason());
        }
    }

    public function testAFileThatIsSearchableByNowIsNotGivenUp(): void
    {
        $this->enable();
        $cloud = $this->cloud('byothers');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server'])->mark(CloudWatchItem::STATE_QUEUED, (new WatchTry(WatchTry::GIVE_UP))->reason());
        $this->em->find(File::class, $item->getFileId())?->markVectorized();
        $this->em->flush();
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::never())->method('processFile');

        $this->reading($uploads)->read((int) $item->getId(), time(), WatchTry::GIVE_UP);

        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertSame(File::VECTOR_STATE_VECTORIZED, $this->em->find(File::class, $item->getFileId())?->getVectorState());
    }

    /** A worker can end right after it wrote the vectors, so nothing later could put this right. */
    public function testWhatWasReadNeverPassesForAnotherVersionFolderOrCopy(): void
    {
        $this->enable();
        $cloud = $this->cloud('publish');
        $item = $this->queued($this->searchableWatch($cloud['server'], 'Contracts'), $cloud['server']);
        foreach (['BGROUPKEY' => 'Archive', 'BFILEPATH' => 'another/version.txt'] as $column => $value) {
            $this->em->clear();
            $file = $this->em->find(File::class, $item->getFileId());
            self::assertInstanceOf(File::class, $file);
            $path = $file->getFilePath();
            $this->em->getConnection()->executeStatement('UPDATE BFILES SET '.$column.' = ? WHERE BID = ?', [$value, $file->getId()]);

            self::assertFalse(CloudFileVersion::publish($this->em, $file, 3, $path, static fn (): bool => true));
            $this->em->clear();
            self::assertSame(File::VECTOR_STATE_PENDING, $this->em->find(File::class, $item->getFileId())?->getVectorState());
        }

        $file = $this->em->find(File::class, $item->getFileId());
        self::assertInstanceOf(File::class, $file);
        self::assertTrue(CloudFileVersion::publish($this->em, $file, 3, $file->getFilePath(), static fn (): bool => true));
        $this->em->clear();
        $file = $this->em->find(File::class, $item->getFileId());
        self::assertSame([File::VECTOR_STATE_VECTORIZED, 3], [$file?->getVectorState(), $file?->getChunkCount()]);
    }

    /** The old version is marked while the new one is uploaded, after the upload has looked at the row. */
    public function testANewVersionIsNotSearchableBecauseTheOneBeforeJustBecameSo(): void
    {
        $this->enable();
        $cloud = $this->cloud('replace');
        $item = $this->queued($this->searchableWatch($cloud['server'], 'Contracts'), $cloud['server']);
        $file = $this->em->find(File::class, $item->getFileId());
        self::assertInstanceOf(File::class, $file);
        self::assertSame(File::VECTOR_STATE_PENDING, $file->getVectorState());
        $this->em->getConnection()->executeStatement('UPDATE BFILES SET BSTATUS = ?, BVECTORSTATE = ? WHERE BID = ?', ['vectorized', File::VECTOR_STATE_VECTORIZED, $file->getId()]);

        $answer = static::getContainer()->get(FileUploadService::class)->uploadBatch(
            [new UploadedFile($this->notes('The contract runs until May.'), 'notes.txt', 'text/plain', null, true)],
            $cloud['user'],
            'Contracts',
            FileUploadService::STORE_FOR_WORKER,
            new UploadOptions(source: $file->getSource(), originalName: $file->getOriginalName(), sourceId: $file->getSourceId(), sourceEtag: 'v2', overwrite: true, sourceInstance: $file->getSourceInstance()),
        );

        self::assertSame($file->getId(), $answer['files'][0]['id'] ?? null);
        $this->em->clear();
        $file = $this->em->find(File::class, $item->getFileId());
        self::assertSame(['v2', 'uploaded', File::VECTOR_STATE_PENDING], [$file?->getSourceEtag(), $file?->getStatus(), $file?->getVectorState()], 'The new version counts as read and nobody has read it.');
    }

    /** A task may send a mail: it never says something about a file nobody could read just now. */
    public function testATaskWaitsForAReaderThatIsDown(): void
    {
        $this->enable();
        $cloud = $this->cloud('taskoutage');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $itemId = (int) $this->queued($watchId, $cloud['server'])->getId();
        $answer = ['', ['strategy' => 'tika_failed', 'error' => 'Connection refused']];
        $reader = $this->createMock(FileProcessor::class);
        $reader->method('extractText')->willReturnCallback(static function () use (&$answer): array {
            return $answer;
        });
        $bus = new KeptMessages();
        $run = $this->taskRuns($reader, $bus);

        $run->run($itemId, time());
        self::assertSame([], $this->runsOf($task), 'The task ran without the text of its file.');
        $this->em->clear();
        self::assertSame([CloudWatchItem::STATE_QUEUED, 'retry_2'], [$this->itemOf($watchId, 'doc-1', 'v1')->getState(), $this->itemOf($watchId, 'doc-1', 'v1')->getReason()]);
        self::assertEquals([new RunTaskOnWatchedFile($itemId, 2)], $bus->sent);

        $answer = ['The contract runs until March.', ['strategy' => 'tika']];
        $run->run($itemId, time(), 2);
        self::assertCount(1, $this->runsOf($task));
        $this->em->clear();
        $item = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame(CloudWatchItem::STATE_DONE, $item->getState());
        self::assertSame('The contract runs until March.', $this->em->find(File::class, $item->getFileId())?->getFileText());
        self::assertSame(1, $this->filesRead($cloud['user']));
    }

    public function testATaskWhoseFileCouldNotBeReadAfterTheLastTryDoesNotRun(): void
    {
        $this->enable();
        $cloud = $this->cloud('tasknotread');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $item = $this->queued($watchId, $cloud['server'])->mark(CloudWatchItem::STATE_QUEUED, (new WatchTry(WatchTry::LAST))->reason());
        $this->em->flush();
        $reader = $this->createStub(FileProcessor::class);
        $reader->method('extractText')->willThrowException(new \RuntimeException('The reader went away.'));
        $bus = new KeptMessages();

        $this->taskRuns($reader, $bus)->run((int) $item->getId(), time(), WatchTry::LAST);

        $this->em->clear();
        $ended = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NOT_READ], [$ended->getState(), $ended->getReason()]);
        self::assertSame([[], []], [$this->runsOf($task), $bus->sent]);
        self::assertSame(1, $this->countsOf($watchId)['failed']);
    }

    /** The provider was paid for the reading, whatever comes of the run. */
    public function testAReadFileCountsAlsoWhenItsRunDoesNotStart(): void
    {
        $this->enable();
        $cloud = $this->cloud('notstarted');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $item = $this->queued($watchId, $cloud['server']);
        $this->failEveryRunOf($task, true);

        $this->taskRuns(null, new KeptMessages())->run((int) $item->getId(), time());

        self::assertSame(CloudWatchItem::STATE_FAILED, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertSame(1, $this->filesRead($cloud['user']));
    }

    /** The readers did answer: a task that mails what is in the file would mail that nothing is in it. */
    public function testATaskDoesNotRunOnAFileNobodyCanOpen(): void
    {
        $this->enable();
        $cloud = $this->cloud('damaged');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $answers = [
            'damaged' => ['', ['strategy' => 'chain_exhausted', ReaderOutage::KEY => false, 'refused' => true]],
            'encrypted-mail' => ['', ['strategy' => 'mail', 'failure' => 'encrypted']],
            'blank' => ['', ['strategy' => 'chain_exhausted', ReaderOutage::KEY => false, 'refused' => false]],
        ];
        foreach ($answers as $id => $answer) {
            $item = $this->queued($watchId, $cloud['server'], $id);
            $reader = $this->createStub(FileProcessor::class);
            $reader->method('extractText')->willReturn($answer);
            $this->taskRuns($reader, $bus = new KeptMessages())->run((int) $item->getId(), time());
            self::assertSame([], $bus->sent, 'Trying it again cannot help.');
            $this->em->clear();
        }

        $endOf = fn (string $id): array => [$this->itemOf($watchId, $id, 'v1')->getState(), $this->itemOf($watchId, $id, 'v1')->getReason()];
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NO_TEXT], $endOf('damaged'));
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NO_TEXT], $endOf('encrypted-mail'));
        self::assertSame([CloudWatchItem::STATE_DONE, null], $endOf('blank'), 'A file without text is an answer, and its task runs.');
        self::assertCount(1, $this->runsOf($task));
    }

    /** Somebody may pause a watch for longer than a copy is kept. */
    public function testTheCopyOfAFileThatWaitsForItsWatchStays(): void
    {
        $this->enable();
        $cloud = $this->cloud('longpause');
        $paused = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $stopped = $this->watchFor($this->taskOf($cloud['user']), $cloud['server'], 'other');
        $copies = [];
        foreach ([$paused => CloudWatch::STATE_PAUSED, $stopped => CloudWatch::STATE_STOPPED] as $watchId => $state) {
            $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
            $copies[$state] = (int) $this->itemOf($watchId, 'doc-1', 'v1')->getFileId();
            $this->em->find(CloudWatch::class, $watchId)?->mark($state, CloudWatch::REASON_BY_OWNER);
            $this->em->find(File::class, $copies[$state])?->setExpiresAt(time() + 600);
        }
        $this->em->flush();

        $this->sweep();

        self::assertGreaterThan(time() + TaskFile::KEEP_SECONDS, $this->em->find(File::class, $copies[CloudWatch::STATE_PAUSED])?->getExpiresAt(), 'A paused watch loses its files after two months.');
        self::assertLessThanOrEqual(time() + 600, $this->em->find(File::class, $copies[CloudWatch::STATE_STOPPED])?->getExpiresAt(), 'The files of a watch that ended stay for ever.');
    }

    public function testAFileOverTheHourlyLimitIsReadInALaterHour(): void
    {
        $this->enable();
        $cloud = $this->cloud('limit');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->itemOf($watchId, 'doc-1', 'v1')->mark(CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING);
        $this->em->flush();
        static::getContainer()->get(CloudWatchRepository::class)->tally($watchId, 'waiting');
        $this->settle($watchId);

        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_WAITING, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'The limit is for an hour, not for a minute.');

        $this->age($watchId, WatchPromoter::LIMIT_WAIT_SECONDS);
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'A file over the limit waited for ever.');
        self::assertSame(0, $this->em->find(CloudWatch::class, $watchId)?->getCounts()['waiting']);
    }

    /** Its message was lost, but it is read in this hour: ninety-nine files and three more are not a hundred. */
    public function testLostFilesShareTheHourOfTheirWatchAndGoFirst(): void
    {
        $this->enable();
        $cloud = $this->cloud('losthour');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $other = $this->watchFor($this->taskOf($cloud['user']), $cloud['server'], 'other');
        $now = time();
        $this->files($watchId, WatchLimits::TASK_PER_HOUR - 1, CloudWatchItem::STATE_DONE, null, $now - 60);
        $this->files($watchId, 3, CloudWatchItem::STATE_QUEUED, null, $now - 7200);
        $this->files($watchId, 1, CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING, $now - 7200);
        $this->files($watchId, 1, CloudWatchItem::STATE_WAITING, null, $now - 120);
        $this->files($other, 1, CloudWatchItem::STATE_QUEUED, null, $now - 7200);

        $this->sweep();

        $items = static::getContainer()->get(CloudWatchItemRepository::class);
        self::assertSame(WatchLimits::TASK_PER_HOUR, $items->countHandedOnSince([$watchId], $now - 3600));
        self::assertSame(2, $items->count(['watchId' => $watchId, 'state' => CloudWatchItem::STATE_QUEUED]), 'A lost file that finds no room keeps its place.');
        self::assertSame(2, $items->count(['watchId' => $watchId, 'reason' => CloudWatchItem::REASON_LIMIT_WAITING]), 'Another file took the turn of a lost one.');
        self::assertSame(1, $items->countHandedOnSince([$other], $now - 3600), 'A watch that is full kept the files of another watch waiting.');
    }

    public function testLostFilesShareTheHourOfTheirCloud(): void
    {
        $this->enable();
        $cloud = $this->cloud('lostcloud');
        $busy = $this->searchableWatch($cloud['server'], 'Contracts');
        $other = $this->watchFor($this->taskOf($cloud['user']), $cloud['server'], 'other');
        $now = time();
        $this->files($busy, WatchLimits::INSTANCE_PER_HOUR - 1, CloudWatchItem::STATE_DONE, null, $now - 60);
        $this->files($other, 3, CloudWatchItem::STATE_QUEUED, null, $now - 7200);

        $this->sweep();

        self::assertSame(1, static::getContainer()->get(CloudWatchItemRepository::class)->countHandedOnSince([$other], $now - 3600));
    }

    /** The request that receives a large file can take longer than a file settles. */
    public function testAFileThatIsStillBeingReceivedIsNotGivenUp(): void
    {
        $this->enable();
        $cloud = $this->cloud('receiving');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->em->persist(new CloudWatchItem($watchId, 'doc-1', 'v1', CloudWatchItem::STATE_WAITING));
        $this->em->flush();
        $this->settle($watchId);

        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_WAITING, $this->itemOf($watchId, 'doc-1', 'v1')->getState());

        $this->age($watchId, 3600);
        $this->sweep();
        self::assertSame(['process' => ['doc-1'], 'forget' => []], $this->reconcile($watchId, $cloud['server'], 'doc-1', 'v1'), 'A file whose request died is lost until its next change.');
    }

    /** The app tries again after an error, and must not hear that the file is there already. */
    public function testAnUploadThatBreaksAfterTheFileWasStoredCanBeSentAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('brokeoff');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->client->disableReboot();
        $this->em->getEventManager()->addEventListener(Events::preUpdate, new class {
            public function preUpdate(PreUpdateEventArgs $change): void
            {
                if ($change->getObject() instanceof CloudWatchItem) {
                    throw new \RuntimeException('The database went away.');
                }
            }
        });

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());

        self::assertResponseStatusCodeSame(500);
        $this->client->enableReboot();
        $this->client->request('GET', '/api/v1/cloud/watches', server: $cloud['server']);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertSame('waiting', $this->json()['state']);
        $this->settle($watchId);
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
    }

    /** The version before is all there is until the new one is written. */
    public function testAVersionThatCannotBeWrittenLeavesTheOneBeforeSearchable(): void
    {
        $this->enable();
        $cloud = $this->cloud('notwritten');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $fileId = (int) $this->itemOf($watchId, 'doc-1', 'v1')->getFileId();
        $before = $this->em->find(File::class, $fileId);
        self::assertInstanceOf(File::class, $before);
        $stored = $this->storedFilesBeside($before);
        self::assertGreaterThan(0, $stored);
        $this->client->disableReboot();
        $this->em->getEventManager()->addEventListener(Events::preUpdate, new class {
            public function preUpdate(PreUpdateEventArgs $change): void
            {
                if ($change->getObject() instanceof File && $change->hasChangedField('sourceEtag')) {
                    throw new \RuntimeException('The database went away.');
                }
            }
        });

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));

        self::assertResponseStatusCodeSame(503, 'The cloud takes the file for refused and does not send it again.');
        $this->client->enableReboot();
        $this->client->request('GET', '/api/v1/cloud/watches', server: $cloud['server']);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertNull(static::getContainer()->get(CloudWatchItemRepository::class)->findVersion($watchId, 'doc-1', 'v2'), 'The cloud cannot send the version again.');
        $file = $this->em->find(File::class, $fileId);
        self::assertInstanceOf(File::class, $file);
        self::assertSame(['v1', File::VECTOR_STATE_VECTORIZED], [$file->getSourceEtag(), $file->getVectorState()]);
        self::assertTrue(static::getContainer()->get(FileStorageService::class)->fileExists($file->getFilePath()), 'The stored file of the version before is gone.');
        self::assertSame($stored, $this->storedFilesBeside($file), 'Each try of the cloud leaves another file on the disk.');
        self::assertSame([$fileId], static::getContainer()->get(VectorStorageFacade::class)->getFileIdsByGroupKey((int) $cloud['user']->getId(), 'Contracts'));

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        self::assertResponseIsSuccessful();
        $this->settle($watchId);
        $this->sweep();
        self::assertStringContainsString('until June', (string) $this->em->find(File::class, $fileId)?->getFileText());
    }

    /** Watches used to store a file for each version, and those are still there. */
    public function testACopyWithAnOlderVersionLeavesTheSearchAndStaysInTheLibrary(): void
    {
        $this->enable();
        $cloud = $this->cloud('copies');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $oldId = (int) $this->itemOf($watchId, 'doc-1', 'v1')->getFileId();
        $old = $this->em->find(File::class, $oldId);
        self::assertInstanceOf(File::class, $old);
        $newer = (new File())->setFileName('notes.txt')->setFileText('');
        $newer->setUserId($old->getUserId());
        $newer->setFilePath('');
        $newer->setFileType('txt');
        $newer->setFileSize(1);
        $newer->setFileMime('text/plain');
        $newer->setStatus('uploaded');
        $newer->setGroupKey('Contracts');
        $newer->setSource($old->getSource());
        $newer->setSourceId('doc-1');
        $newer->setSourceInstance($cloud['instance_id']);
        $newer->setSourceEtag('v1');
        $this->em->persist($newer);
        $this->em->flush();

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        $this->settle($watchId);
        $this->sweep();

        $newId = $this->itemOf($watchId, 'doc-1', 'v2')->getFileId();
        self::assertSame($newer->getId(), $newId);
        self::assertSame([$newId], static::getContainer()->get(VectorStorageFacade::class)->getFileIdsByGroupKey((int) $cloud['user']->getId(), 'Contracts'), 'The search still answers with what the file said before.');
        $old = $this->em->find(File::class, $oldId);
        self::assertInstanceOf(File::class, $old, 'A chat may use this file.');
        self::assertSame(File::VECTOR_STATE_NONE, $old->getVectorState());
        self::assertTrue(static::getContainer()->get(FileStorageService::class)->fileExists($old->getFilePath()));
    }

    /** Two workers ask the limit at the same time, and it counts a file only once it was read. */
    public function testTheLastPlaceInTheReadingLimitIsTakenOnce(): void
    {
        $cloud = $this->cloud('lastplace');
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'FILE_ANALYSIS_MONTHLY', '1');
        $slots = static::getContainer()->get(ReadingSlots::class);

        self::assertTrue($slots->take($cloud['user'], 1, 'v1'));
        self::assertFalse($slots->take($cloud['user'], 2, null), 'A file of a task and a searchable one took the same place.');
        self::assertFalse($slots->take($cloud['user'], 1, 'v2'), 'Each version counts.');
        self::assertTrue($slots->take($cloud['user'], 1, 'v1'), 'Another try of the same file took a second place.');

        $slots->release($cloud['user'], 1, 'v1');
        self::assertTrue($slots->take($cloud['user'], 2, null));
    }

    public function testAFileThatWasCountedGivesItsPlaceBack(): void
    {
        $cloud = $this->cloud('countedplace');
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'FILE_ANALYSIS_MONTHLY', '3');
        $slots = static::getContainer()->get(ReadingSlots::class);
        $rates = static::getContainer()->get(RateLimitService::class);
        self::assertTrue($slots->take($cloud['user'], 1, null));
        self::assertTrue($slots->take($cloud['user'], 2, 'v2'));

        $rates->recordFileAnalysisOnce($cloud['user'], 1);
        self::assertTrue($slots->take($cloud['user'], 3, 'v1'), 'The file counts twice: by its place and by its reading.');
        $rates->recordFileAnalysisOnce($cloud['user'], 2, [], 'v1');
        self::assertFalse($slots->take($cloud['user'], 4, 'v1'), 'Another version of the file was read, not the one that has the place.');
    }

    public function testAFileHeldBackThatANewerVersionReplacesNoLongerCounts(): void
    {
        $this->enable();
        $cloud = $this->cloud('heldreplaced');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $this->files($watchId, WatchLimits::TASK_PER_HOUR, CloudWatchItem::STATE_DONE, null, time() - 60);

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertSame(CloudWatchItem::REASON_LIMIT_WAITING, $this->json()['reason']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes());

        self::assertSame(1, $this->countsOf($watchId)['waiting']);
    }

    public function testAFileTakenOnceIsNotTakenAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('once');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $item = $this->itemOf($watchId, 'doc-1', 'v1');
        $item->mark(CloudWatchItem::STATE_QUEUED, null);
        $this->em->flush();

        $items = static::getContainer()->get(CloudWatchItemRepository::class);
        self::assertInstanceOf(CloudWatchItem::class, $items->take((int) $item->getId(), time()));
        self::assertNull($items->take((int) $item->getId(), time()), 'A message that came twice started the file twice.');
    }

    public function testAFileWhoseMessageWasLostIsHandedOverAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('lost');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->itemOf($watchId, 'doc-1', 'v1')->mark(CloudWatchItem::STATE_QUEUED, null);
        $this->em->flush();

        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_QUEUED, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertSame(1, static::getContainer()->get(CloudWatchItemRepository::class)->countWaiting($watchId), 'A file nobody has started on still waits.');

        $this->age($watchId, WatchPromoter::LOST_SECONDS);
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
    }

    /** Somebody stored the later version as a file of its own, in another folder. */
    public function testACopyWithALaterVersionStaysInTheSearch(): void
    {
        $this->enable();
        $cloud = $this->cloud('latercopy');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $current = $this->em->find(File::class, $this->itemOf($watchId, 'doc-1', 'v1')->getFileId());
        self::assertInstanceOf(File::class, $current);
        $copy = (new File())->setFileName('notes.txt')->setFileText('');
        $copy->setUserId($current->getUserId())->setSource($current->getSource())->setSourceId('doc-1')->setSourceInstance($current->getSourceInstance())
            ->setSourceEtag('v2')->setGroupKey('Archive')->setVectorState(File::VECTOR_STATE_VECTORIZED);
        $this->em->persist($copy);
        $this->em->persist(new CloudWatchItem($watchId, 'doc-1', 'v2', CloudWatchItem::STATE_SKIPPED));
        $this->em->flush();

        static::getContainer()->get(OutdatedCopies::class)->leaveSearch($current);

        self::assertSame(File::VECTOR_STATE_VECTORIZED, $copy->getVectorState());
    }

    public function testTheCopyOfATaskIsNeverTakenForTheKnowledgeFile(): void
    {
        $this->enable();
        $cloud = $this->cloud('copies');
        $searchable = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($searchable, $cloud['server'], 'doc-1');
        $knowledge = $this->itemOf($searchable, 'doc-1', 'v1')->getFileId();
        $withTask = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $this->sendWatchFile($withTask, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $copy = $this->itemOf($withTask, 'doc-1', 'v1')->getFileId();
        self::assertNotSame($knowledge, $copy);

        $this->sendWatchFile($searchable, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        $this->settle($searchable);
        $this->sweep();

        self::assertSame($knowledge, $this->itemOf($searchable, 'doc-1', 'v2')->getFileId(), 'The new version went into the hidden copy a task works on.');
        self::assertSame('v2', $this->em->find(File::class, $knowledge)?->getSourceEtag());
        self::assertSame('v1', $this->em->find(File::class, $copy)?->getSourceEtag());
    }

    public function testEachVersionCountsOnceAgainstTheReadingLimit(): void
    {
        $this->enable();
        $cloud = $this->cloud('metered');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        self::assertSame(1, $this->filesRead($cloud['user']));

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        $this->settle($watchId);
        $this->sweep();
        self::assertSame(2, $this->filesRead($cloud['user']), 'A new version was read without counting.');

        // The same version once more, as after a worker that ended too early.
        $item = $this->itemOf($watchId, 'doc-1', 'v2')->mark(CloudWatchItem::STATE_QUEUED, null);
        $this->em->find(File::class, $item->getFileId())?->setVectorState(File::VECTOR_STATE_PENDING);
        $this->em->flush();
        $this->age($watchId, WatchPromoter::LOST_SECONDS);
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v2')->getState());
        self::assertSame(2, $this->filesRead($cloud['user']), 'Trying a version again counted it twice.');
    }

    public function testAFileWaitsForThePersonsReadingLimitInsteadOfBeingRefused(): void
    {
        $this->enable();
        $cloud = $this->cloud('readinglimit');
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'FILE_ANALYSIS_MONTHLY', '1');
        $first = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($first, $cloud['server'], 'doc-1');

        $this->newFile($first, $cloud['server'], 'doc-2');
        self::assertResponseIsSuccessful();
        $item = $this->itemOf($first, 'doc-2', 'v1');
        self::assertSame(CloudWatchItem::STATE_WAITING, $item->getState());
        self::assertSame(CloudWatchItem::REASON_LIMIT_WAITING, $item->getReason());

        // A month later the file read first no longer counts.
        $this->em->getConnection()->executeStatement("DELETE FROM BUSELOG WHERE BUSERID = ? AND BACTION = 'FILE_ANALYSIS'", [$cloud['user']->getId()]);
        $this->age($first, WatchPromoter::LIMIT_WAIT_SECONDS);
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($first, 'doc-2', 'v1')->getState());
    }

    public function testAFileAddedByHandFollowsTheCloudOnceItsFolderIsWatched(): void
    {
        $this->enable();
        $cloud = $this->cloud('byhand');
        $first = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($first, $cloud['server'], 'doc-1');
        $fileId = $this->itemOf($first, 'doc-1', 'v1')->getFileId();
        $this->em->find(File::class, $fileId)?->setKeepSynced(false);
        $this->em->flush();

        $second = $this->searchableWatch($cloud['server'], 'Contracts', 'second');
        $this->sendWatchFile($second, $cloud['server'], 'doc-1', 'v1', $this->notes());

        self::assertSame(CloudWatchItem::STATE_DONE, $this->json()['state']);
        $this->em->clear();
        self::assertTrue($this->em->find(File::class, $fileId)?->isKeepSynced());
    }

    public function testALongPathIsCutBetweenCharacters(): void
    {
        $this->enable();
        $cloud = $this->cloud('longpath');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $path = 'a'.str_repeat('ü', 300).'/notes.txt';

        $this->client->request('POST', '/api/v1/cloud/watches/'.$watchId.'/files', ['id' => 'doc-1', 'version' => 'v1', 'name' => 'notes.txt', 'path' => $path, 'event' => 'created'], ['file' => new UploadedFile($this->notes(), 'notes.txt', 'text/plain', null, true)], $cloud['server']);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(mb_substr($path, 0, 255), $this->em->find(File::class, $this->itemOf($watchId, 'doc-1', 'v1')->getFileId())?->getOriginalName());

        $folder = 'a'.str_repeat('ü', 300);
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode(['target_kind' => 'folder', 'target_id' => 'long', 'target_path' => $folder, 'preset' => 'keep_searchable', 'group_key' => $folder], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $watch = $this->em->find(CloudWatch::class, $this->json()['id']);
        self::assertSame([mb_substr($folder, 0, 255), mb_substr($folder, 0, 64)], [$watch?->getTargetPath(), $watch?->getGroupKey()]);
    }

    public function testAVersionThatArrivesWhileTheOneBeforeIsReadIsReadItself(): void
    {
        $this->enable();
        $cloud = $this->cloud('overtaken');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server']);
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->method('processFile')->willReturnCallback(function (File $file): array {
            // Another request replaces the file; then the text of the old version is stored.
            $file->setSourceEtag('v2');
            $file->setFileText('The contract runs until March.');
            $file->setStatus('extracted');
            $this->em->flush();

            return ['success' => false, 'status' => 'extracted'];
        });

        $this->reading($uploads)->read((int) $item->getId(), time());

        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_SKIPPED, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        $file = $this->em->find(File::class, $item->getFileId());
        self::assertSame(['uploaded', '', File::VECTOR_STATE_PENDING], [$file?->getStatus(), $file?->getFileText(), $file?->getVectorState()], 'The text of the old version passes for the new one.');
    }

    /** What was read of the old version is taken out of the index, and that must not leave the new one without its text. */
    public function testAVersionThatWasReadMeanwhileIsReadOnceMore(): void
    {
        $this->enable();
        $cloud = $this->cloud('overtakenread');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server']);
        $read = [];
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->method('processFile')->willReturnCallback(function (File $file, User $user, mixed $hints, ?string $version) use (&$read): array {
            $read[] = [$version, $file->getStatus(), $file->getFileText()];
            // The person had the new version read while the old one was; the second time it is read here.
            $file->setSourceEtag('v2');
            $file->setFileText('The contract runs until May.');
            $file->markVectorized();
            $this->em->flush();

            return ['success' => 'v2' === $version, 'status' => 'vectorized'];
        });

        $this->reading($uploads)->read((int) $item->getId(), time());

        self::assertSame([['v1', 'uploaded', ''], ['v2', 'uploaded', '']], $read);
        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_SKIPPED, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertSame(File::VECTOR_STATE_VECTORIZED, $this->em->find(File::class, $item->getFileId())?->getVectorState());
    }

    public function testAnOutageIsTriedAgainAndOnlyTheLastTrySaysItFailed(): void
    {
        $this->enable();
        $cloud = $this->cloud('outage');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server']);
        $texts = [];
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->method('processFile')->willReturnCallback(function (File $file) use (&$texts): array {
            $texts[] = $file->getFileText();
            $file->setFileText('The contract runs until March.');
            $file->setStatus('extracted');
            $this->em->flush();

            return ['success' => false, 'status' => 'extracted', 'error' => 'Vectorization failed'];
        });
        $bus = new KeptMessages();
        $reading = $this->reading($uploads, $bus);

        for ($attempt = 1; $attempt <= WatchTry::LAST; ++$attempt) {
            $reading->read((int) $item->getId(), time(), $attempt);
            $this->em->clear();
            self::assertSame(CloudWatchItem::STATE_QUEUED, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'An outage counted as a file without text.');
            $next = array_pop($bus->sent);
            self::assertInstanceOf(ReadWatchedFile::class, $next);
            self::assertSame($attempt + 1, $next->attempt);
        }
        self::assertSame('', $texts[0]);
        self::assertSame('The contract runs until March.', $texts[1], 'The text was read a second time because of the vectors.');
        self::assertSame('extracted', $this->em->find(File::class, $item->getFileId())?->getStatus());

        $reading->read((int) $item->getId(), time(), WatchTry::GIVE_UP);
        $this->em->clear();
        $ended = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NOT_READ], [$ended->getState(), $ended->getReason()]);
        self::assertSame(File::VECTOR_STATE_FAILED, $this->em->find(File::class, $item->getFileId())?->getVectorState(), 'The cloud shows "adding" for ever.');
        self::assertCount(WatchTry::LAST, $texts, 'Giving up read the file once more.');
        self::assertSame([], $bus->sent);
    }

    /** The rest of a large file is indexed by another worker, after its reading has ended. */
    public function testALargeFileIsDoneOnceItsRestIsSearchable(): void
    {
        $this->enable();
        $cloud = $this->cloud('large');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server']);
        $texts = [];
        $bus = new KeptMessages();
        $reading = $this->reading($this->indexingInTheBackground($texts), $bus);

        $reading->read((int) $item->getId(), time());
        $reading->read((int) $item->getId(), time(), 2);

        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_QUEUED, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'A file counts as done that nobody finds yet.');
        self::assertSame([2, 2], array_map(static fn (object $message): int => $message instanceof ReadWatchedFile ? $message->attempt : 0, $bus->sent), 'Looking again is not another try.');
        self::assertCount(1, $texts, 'The file was read again while it was indexed.');

        $this->em->find(File::class, $item->getFileId())?->markVectorized();
        $this->em->flush();
        $reading->read((int) $item->getId(), time(), 2);

        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertCount(1, $texts);
    }

    public function testALargeFileWhoseRestFailedIsTriedAgainWithItsText(): void
    {
        $this->enable();
        $cloud = $this->cloud('largefailed');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server']);
        $texts = [];
        $bus = new KeptMessages();
        $reading = $this->reading($this->indexingInTheBackground($texts), $bus);

        for ($attempt = 1; $attempt <= WatchTry::GIVE_UP; ++$attempt) {
            $reading->read((int) $item->getId(), time(), $attempt);
            $this->em->clear();
            $file = $this->em->find(File::class, $item->getFileId());
            self::assertInstanceOf(File::class, $file);
            $file->setStatus('extracted')->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::NOT_SAVED);
            $this->em->flush();
        }

        self::assertSame(['', ...array_fill(0, WatchTry::LAST - 1, 'The contract runs until March.')], $texts);
        self::assertCount(WatchTry::LAST, $bus->sent);
        $ended = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NOT_READ], [$ended->getState(), $ended->getReason()]);
    }

    /** @param list<string> $texts what the file held each time it was read */
    private function indexingInTheBackground(array &$texts): FileUploadService
    {
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('processFile')->willReturnCallback(function (File $file) use (&$texts): array {
            $texts[] = $file->getFileText();
            $file->setFileText('The contract runs until March.');
            $file->setStatus('vectorizing');
            $this->em->flush();

            return ['success' => true, 'status' => 'vectorizing'];
        });

        return $uploads;
    }

    /** What broke on the way says nothing about the file; what the file is does. */
    public function testOnlyAFailureOfTheFileItselfIsFinal(): void
    {
        $this->enable();
        $cloud = $this->cloud('failures');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $ends = [
            FileFailure::INTERRUPTED => [CloudWatchItem::STATE_QUEUED, 'retry_2'],
            FileFailure::NOT_SAVED => [CloudWatchItem::STATE_QUEUED, 'retry_2'],
            FileFailure::TOO_MUCH_TEXT => [CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NOT_READ],
            FileFailure::MAIL_ENCRYPTED => [CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NO_TEXT],
        ];
        foreach ($ends as $failure => $expected) {
            $item = $this->queued($watchId, $cloud['server'], $failure);
            $uploads = $this->createStub(FileUploadService::class);
            $uploads->method('processFile')->willReturnCallback(function (File $file) use ($failure): array {
                $file->markReadFailed($failure);
                $this->em->flush();

                return ['success' => false, 'status' => 'error', 'code' => $failure];
            });

            $this->reading($uploads, new KeptMessages())->read((int) $item->getId(), time());

            $this->em->clear();
            $ended = $this->itemOf($watchId, $failure, 'v1');
            self::assertSame($expected, [$ended->getState(), $ended->getReason()], $failure);
        }
    }

    public function testAnErrorWhileReadingLeavesTheFileInTheQueue(): void
    {
        $this->enable();
        $cloud = $this->cloud('thrown');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server']);
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->method('processFile')->willThrowException(new \RuntimeException('The database went away.'));
        $bus = new KeptMessages();

        $this->reading($uploads, $bus)->read((int) $item->getId(), time());

        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_QUEUED, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertCount(1, $bus->sent);
    }

    /** The upload service marks both files as failed: only its answer tells them apart. */
    public function testAReaderThatIsDownIsNoAnswerAboutTheFile(): void
    {
        $this->enable();
        $cloud = $this->cloud('readerdown');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $item = $this->queued($watchId, $cloud['server']);
        $down = true;
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->method('processFile')->willReturnCallback(function (File $file) use (&$down): array {
            $file->setStatus('error');
            $file->setVectorState(File::VECTOR_STATE_FAILED);
            $this->em->flush();

            return ['success' => false, 'status' => 'error', ReaderOutage::KEY => $down];
        });
        $bus = new KeptMessages();

        $this->reading($uploads, $bus)->read((int) $item->getId(), time());
        $this->em->clear();
        self::assertSame(CloudWatchItem::STATE_QUEUED, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertSame(File::VECTOR_STATE_PENDING, $this->em->find(File::class, $item->getFileId())?->getVectorState(), 'The cloud shows a file as failed that is read in a minute.');
        self::assertCount(1, $bus->sent);

        $down = false;
        $this->reading($uploads, $bus)->read((int) $item->getId(), time(), 2);
        $this->em->clear();
        self::assertSame(CloudWatchItem::REASON_NO_TEXT, $this->itemOf($watchId, 'doc-1', 'v1')->getReason());
        self::assertCount(1, $bus->sent);
    }

    public function testAFileWithoutTextIsNotTriedAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('empty');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes("  \n "));
        $this->settle($watchId);
        $this->sweep();

        $item = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NO_TEXT], [$item->getState(), $item->getReason()]);
    }

    public function testAReadThatWasCutOffIsReadOnceMoreAndThenGivenUp(): void
    {
        $this->enable();
        $cloud = $this->cloud('cutoff');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        foreach (['doc-1' => null, 'doc-2' => CloudWatchItem::REASON_INTERRUPTED] as $id => $reason) {
            $this->sendWatchFile($watchId, $cloud['server'], $id, 'v1', $this->notes());
            $this->itemOf($watchId, $id, 'v1')->mark(CloudWatchItem::STATE_RUNNING, $reason);
        }
        $this->em->flush();
        $this->age($watchId, SweepCloudWatchesCommand::STUCK_SECONDS + 1);

        $this->sweep();

        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'A worker that was stopped cost the person the file.');
        $second = $this->itemOf($watchId, 'doc-2', 'v1');
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NOT_READ], [$second->getState(), $second->getReason()]);
    }

    public function testATaskThatWasCutOffIsStartedAgainOnlyWhenNoRunBegan(): void
    {
        $this->enable();
        $cloud = $this->cloud('cutofftask');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        // The worker ended after the run of doc-1 and before the file was written off,
        // in the middle of the run of doc-3, and before a run of doc-2 began.
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $this->newFile($watchId, $cloud['server'], 'doc-3');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-2', 'v1', $this->notes());
        $cut = $this->itemOf($watchId, 'doc-3', 'v1')->getRunId();
        self::assertNotNull($cut);
        $this->em->getConnection()->executeStatement('UPDATE BSAVEDTASK_RUNS SET BSTATUS = ? WHERE BID = ?', [SavedTaskRun::STATUS_RUNNING, $cut]);
        $this->em->getConnection()->executeStatement('UPDATE BCLOUDWATCHITEMS SET BSTATE = ? WHERE BWATCHID = ?', [CloudWatchItem::STATE_RUNNING, $watchId]);
        $this->age($watchId, SweepCloudWatchesCommand::STUCK_SECONDS + 1);

        $this->sweep();

        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-2', 'v1')->getState());
        $third = $this->itemOf($watchId, 'doc-3', 'v1');
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_FAILED_RUN], [$third->getState(), $third->getReason()]);
        self::assertCount(3, $this->runsOf($task), 'A file started its task twice, or never.');
    }

    public function testAFileKnowsItsRunBeforeTheFirstStep(): void
    {
        $this->enable();
        $task = $this->taskOf($this->cloud('started')['user']);
        $seen = [];

        $result = static::getContainer()->get(SavedTaskRunner::class)->run($task->getOwnerId(), (int) $task->getId(), started: static function (SavedTaskRun $run) use (&$seen): void {
            $seen[] = [$run->getId(), $run->getStatus(), $run->getMessageId()];
        });

        self::assertSame([[$result['run']->getId(), SavedTaskRun::STATUS_QUEUED, null]], $seen);
    }

    public function testAFileAWorkerIsStillOnIsNotTakenForStuck(): void
    {
        $this->enable();
        $cloud = $this->cloud('slow');
        $task = $this->taskOf($cloud['user']);
        $withTask = $this->watchFor($task, $cloud['server']);
        $searchable = $this->searchableWatch($cloud['server'], 'Contracts', 'other');
        $locks = $this->locks();
        $held = [];
        foreach ([$withTask, $searchable] as $watchId) {
            $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
            $item = $this->itemOf($watchId, 'doc-1', 'v1')->mark(CloudWatchItem::STATE_RUNNING, null);
            $watch = $this->em->find(CloudWatch::class, $watchId);
            self::assertInstanceOf(CloudWatch::class, $watch);
            $held[] = $watch->isSearchable() ? $locks->ofFile((int) $item->getFileId()) : $locks->ofTask($watch);
            $this->em->flush();
        }
        foreach ([$withTask, $searchable] as $watchId) {
            $this->age($watchId, SweepCloudWatchesCommand::STUCK_SECONDS + 1);
        }
        foreach ($held as $lock) {
            self::assertTrue($lock->acquire());
        }

        $this->sweep();
        foreach ([$withTask, $searchable] as $watchId) {
            self::assertSame(CloudWatchItem::STATE_RUNNING, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'A slow file was started a second time.');
        }

        foreach ($held as $lock) {
            $lock->release();
        }
        $this->sweep();
        foreach ([$withTask, $searchable] as $watchId) {
            self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
        }
    }

    public function testASecondSweepEndsWhileOneIsRunning(): void
    {
        $this->enable();
        $cloud = $this->cloud('twosweeps');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->settle($watchId);
        $first = $this->locks()->ofSweep();
        self::assertTrue($first->acquire());

        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_WAITING, $this->itemOf($watchId, 'doc-1', 'v1')->getState(), 'Two sweeps each hand on the files of one hour.');

        $first->release();
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v1')->getState());
    }

    public function testATaskWaitsForItsOwnersReadingLimit(): void
    {
        $this->enable();
        $cloud = $this->cloud('tasklimit');
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'FILE_ANALYSIS_MONTHLY', '1');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        self::assertSame(1, $this->filesRead($cloud['user']), 'A file read for a task is not counted.');

        $this->newFile($watchId, $cloud['server'], 'doc-2');

        $item = $this->itemOf($watchId, 'doc-2', 'v1');
        self::assertSame([CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING], [$item->getState(), $item->getReason()]);
        self::assertCount(1, $this->runsOf($task), 'A file over the limit was read.');
        self::assertSame(1, $this->countsOf($watchId)['waiting']);

        $this->em->getConnection()->executeStatement("DELETE FROM BUSELOG WHERE BUSERID = ? AND BACTION = 'FILE_ANALYSIS'", [$cloud['user']->getId()]);
        $this->age($watchId, WatchPromoter::LIMIT_WAIT_SECONDS);
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-2', 'v1')->getState());
        self::assertSame(['done' => 2, 'waiting' => 0], array_intersect_key($this->countsOf($watchId), ['done' => 0, 'waiting' => 0]));
    }

    public function testFilesThatWereHeldBackGoBeforeNewOnes(): void
    {
        $this->enable();
        $cloud = $this->cloud('heldfirst');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $now = time();
        $this->files($watchId, WatchLimits::TASK_PER_HOUR - 1, CloudWatchItem::STATE_DONE, null, $now - 60);
        $this->files($watchId, 1, CloudWatchItem::STATE_WAITING, null, $now - 120);
        $this->files($watchId, 1, CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING, $now - 7200);
        $items = $this->em->getRepository(CloudWatchItem::class);
        [$new, $held] = array_map(static fn (CloudWatchItem $item): ?int => $item->getId(), $items->findBy(['watchId' => $watchId, 'state' => CloudWatchItem::STATE_WAITING], ['id' => 'ASC']));

        $this->sweep();

        self::assertNotSame(CloudWatchItem::STATE_WAITING, $items->find($held)?->getState(), 'New files take every hour, and the one that waits never has a turn.');
        self::assertSame(CloudWatchItem::REASON_LIMIT_WAITING, $items->find($new)?->getReason());
    }

    public function testTheCopyOfATaskStaysWhileItIsNeededAndGoesAfterwards(): void
    {
        $this->enable();
        $cloud = $this->cloud('expiry');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $expiry = fn (string $version): int => (int) $this->em->find(File::class, $this->itemOf($watchId, 'doc-1', $version)->getFileId())?->getExpiresAt();
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertGreaterThan(time() + TaskFile::HOLD_SECONDS - 60, $expiry('v1'), 'A file that waits for its run can lose its content.');

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        $this->em->clear();
        self::assertLessThanOrEqual(time(), $expiry('v1'), 'The copy of a version nobody runs on any more stays for two months.');

        $this->settle($watchId);
        $this->sweep();
        self::assertSame(CloudWatchItem::STATE_DONE, $this->itemOf($watchId, 'doc-1', 'v2')->getState());
        self::assertEqualsWithDelta(time() + TaskFile::KEEP_SECONDS, $expiry('v2'), 60);
    }

    public function testTheCopyOfARunThatWaitsForAnApprovalStays(): void
    {
        $container = static::getContainer();
        $taskFile = $container->get(TaskFile::class);
        $copy = (new File())->setEphemeral(true);
        $knowledge = new File();

        $taskFile->release($copy, true, 1000);
        self::assertSame(1000 + TaskFile::HOLD_SECONDS, $copy->getExpiresAt());
        $taskFile->release($copy, false, 1000);
        self::assertSame(1000 + TaskFile::KEEP_SECONDS, $copy->getExpiresAt());
        $taskFile->release($knowledge, false, 1000);
        self::assertNull($knowledge->getExpiresAt(), 'A file in the knowledge base got an end.');
    }

    public function testTwoWorkersThatEndAFileAreBothCounted(): void
    {
        $this->enable();
        $watchId = $this->searchableWatch($this->cloud('tally')['server'], 'Contracts');
        $watches = static::getContainer()->get(CloudWatchRepository::class);
        // Held by this worker since before the other one counted.
        $watch = $watches->find($watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);

        $watches->tally($watchId, 'done');
        $watch->setLastRunAt(time());
        $this->em->flush();
        $watches->tally($watchId, 'done');
        $watches->tally($watchId, 'waiting', -1);

        self::assertSame(['done' => 2, 'waiting' => 0], array_intersect_key($this->countsOf($watchId), ['done' => 0, 'waiting' => 0]));
    }

    public function testTheCloudDoesNotCallTheCopyOfATaskSearchable(): void
    {
        $this->enable();
        $cloud = $this->cloud('statuscopy');
        $searchable = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($searchable, $cloud['server'], 'doc-1');
        $withTask = $this->watchFor($this->taskOf($cloud['user']), $cloud['server'], 'other');
        foreach (['doc-1', 'doc-2'] as $id) {
            $this->sendWatchFile($withTask, $cloud['server'], $id, 'v1', $this->notes());
        }

        $this->client->request('POST', '/api/v1/cloud/status', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: '{"items":[{"id":"doc-1","version":"v1"},{"id":"doc-2","version":"v1"}]}');

        self::assertResponseIsSuccessful();
        $byId = array_column($this->json()['items'], null, 'id');
        self::assertSame('searchable', $byId['doc-1']['state'], 'The copy of a task hid the file the person can find.');
        self::assertSame($this->itemOf($searchable, 'doc-1', 'v1')->getFileId(), $byId['doc-1']['file_id'] ?? null);
        self::assertArrayNotHasKey('doc-2', array_filter($byId, static fn (array $item): bool => isset($item['file_id'])));
    }

    public function testANewVersionNeedsRoomOnlyForWhatItAdds(): void
    {
        $this->enable();
        $cloud = $this->cloud('room');
        $watchId = $this->searchableWatch($cloud['server'], 'Contracts');
        $this->newFile($watchId, $cloud['server'], 'doc-1');
        $file = $this->em->find(File::class, $this->itemOf($watchId, 'doc-1', 'v1')->getFileId());
        self::assertInstanceOf(File::class, $file);
        // The person has one gigabyte, and this file takes all of it but ten bytes.
        $nearlyAll = 1073741814;
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'STORAGE_GB', '1');
        $file->setFileSize($nearlyAll);
        $this->em->flush();

        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v2', $this->notes('The contract runs until June.'));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->em->getConnection()->executeStatement('UPDATE BFILES SET BFILESIZE = ? WHERE BID = ?', [$nearlyAll, $file->getId()]);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-2', 'v1', $this->notes());
        self::assertResponseStatusCodeSame(409, 'A new file went over the storage limit.');
    }

    public function testTheFilesOfOneTaskRunOneAfterTheOther(): void
    {
        $this->enable();
        $cloud = $this->cloud('oneatatime');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->itemOf($watchId, 'doc-1', 'v1')->mark(CloudWatchItem::STATE_QUEUED, null);
        $this->em->flush();
        $itemId = (int) $this->itemOf($watchId, 'doc-1', 'v1')->getId();
        $bus = new KeptMessages();
        $run = $this->taskRuns(null, $bus);
        $other = static::getContainer()->get(LockFactory::class)->createLock('watched-task-run-'.$task->getId());
        self::assertTrue($other->acquire());

        $run->run($itemId, time());
        self::assertSame([], $this->runsOf($task), 'Two files opened the chat of one task at the same time.');
        self::assertCount(1, $bus->sent, 'The second file lost its place.');

        $other->release();
        $run->run($itemId, time());
        self::assertCount(1, $this->runsOf($task));
    }

    public function testATaskDoesNotRunOnAFileWhoseContentIsGone(): void
    {
        $this->enable();
        $cloud = $this->cloud('contentgone');
        $task = $this->taskOf($cloud['user'], self::STEPS);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $file = $this->em->find(File::class, $this->itemOf($watchId, 'doc-1', 'v1')->getFileId());
        self::assertInstanceOf(File::class, $file);
        self::assertTrue(static::getContainer()->get(FileStorageService::class)->deleteFile($file->getFilePath()));

        $this->settle($watchId);
        $this->sweep();

        self::assertSame([], $this->runsOf($task));
        $item = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame([CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE], [$item->getState(), $item->getReason()]);
    }

    public function testNewAndHeldFilesShareTheHourOfTheirWatch(): void
    {
        $this->enable();
        $cloud = $this->cloud('hour');
        $full = $this->watchFor($this->taskOf($cloud['user']), $cloud['server'], 'full');
        $free = $this->watchFor($this->taskOf($cloud['user']), $cloud['server'], 'free');
        $now = time();
        $this->files($full, WatchLimits::TASK_PER_HOUR - 1, CloudWatchItem::STATE_DONE, null, $now - 60);
        $this->files($full, 120, CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING, $now - 7200);
        $this->files($full, 2, CloudWatchItem::STATE_WAITING, null, $now - 120);
        $this->files($free, 1, CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING, $now - 7200);

        $this->sweep();

        $handedOn = fn (int $watchId): int => static::getContainer()->get(CloudWatchItemRepository::class)->countHandedOnSince([$watchId], $now - 3600);
        self::assertSame(WatchLimits::TASK_PER_HOUR, $handedOn($full), 'New and held files together went over the hourly limit.');
        self::assertSame(1, $handedOn($free), 'A watch that is full kept the files of another watch waiting.');
        self::assertSame(121, $this->em->getRepository(CloudWatchItem::class)->count(['watchId' => $full, 'reason' => CloudWatchItem::REASON_LIMIT_WAITING]));

        $this->sweep();
        self::assertSame(WatchLimits::TASK_PER_HOUR, $handedOn($full));
    }

    public function testAllWatchesOfACloudShareItsHour(): void
    {
        $this->enable();
        $cloud = $this->cloud('cloudhour');
        $busy = $this->searchableWatch($cloud['server'], 'Contracts');
        $other = $this->searchableWatch($cloud['server'], 'Invoices', 'other');
        $now = time();
        $this->files($busy, WatchLimits::INSTANCE_PER_HOUR - 1, CloudWatchItem::STATE_DONE, null, $now - 60);
        $this->files($other, 3, CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING, $now - 7200);

        $this->sweep();

        self::assertSame(1, static::getContainer()->get(CloudWatchItemRepository::class)->countHandedOnSince([$other], $now - 3600));
        $this->sendWatchFile($other, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertSame(CloudWatchItem::REASON_LIMIT_WAITING, $this->json()['reason']);
    }

    public function testAWatchCannotPromiseToCollectFiles(): void
    {
        $this->enable();
        $cloud = $this->cloud('fileset');
        $task = $this->taskOf($cloud['user']);
        foreach ([CloudWatch::SET_TOGETHER, CloudWatch::SET_WHOLE_FOLDER] as $set) {
            $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                'target_kind' => 'folder', 'target_id' => 'in', 'target_path' => 'Incoming', 'preset' => 'task', 'task_id' => $task->getId(), 'file_set' => $set,
            ], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame('file_set_not_available', $this->json()['error']);
        }
    }

    public function testDisablingTheCloudPausesTheWatch(): void
    {
        $this->enable();
        $cloud = $this->cloud('life');
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: '{"target_kind":"folder","target_id":"z","target_path":"Z","preset":"keep_searchable"}');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $id = $this->json()['id'];
        $cloud['identity']->setAccess(true, false);
        $this->em->flush();
        static::getContainer()->get(WatchLifecycleEffect::class)->onPaused($cloud['identity']);
        $this->em->clear();
        $watch = $this->em->find(CloudWatch::class, $id);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(CloudWatch::STATE_PAUSED, $watch->getState());
        self::assertSame(CloudWatch::REASON_PLATFORM_USER_DISABLED, $watch->getReason());

        $freshIdentity = $this->em->find(ExternalIdentity::class, $cloud['identity']->getId());
        self::assertInstanceOf(ExternalIdentity::class, $freshIdentity);
        static::getContainer()->get(WatchLifecycleEffect::class)->onDeleted($freshIdentity);
        $this->em->clear();
        $stopped = $this->em->find(CloudWatch::class, $id);
        self::assertInstanceOf(CloudWatch::class, $stopped);
        self::assertSame(CloudWatch::STATE_STOPPED, $stopped->getState());
        self::assertSame(CloudWatch::REASON_IDENTITY_DELETED, $stopped->getReason());
    }

    public function testBindingAManualTaskSwitchesItsTrigger(): void
    {
        $this->enable();
        $cloud = $this->cloud('task');
        $task = new SavedTask((int) $cloud['user']->getId(), 1, 'Contract check');
        $task->setTrigger(SavedTask::TRIGGER_MANUAL, ['delivery' => SavedTaskDelivery::EMAIL]);
        $this->em->persist($task);
        $this->em->flush();
        $this->client->request('POST', '/api/v1/cloud/watches', server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'target_kind' => 'folder',
            'target_id' => 'in',
            'target_path' => 'Incoming',
            'preset' => 'task',
            'task_id' => $task->getId(),
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $watchId = $this->json()['id'];
        $this->em->clear();
        $fresh = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $fresh);
        self::assertSame(SavedTask::TRIGGER_FILE_EVENT, $fresh->getTriggerType());
        self::assertSame(SavedTaskDelivery::EMAIL, $fresh->getTriggerConfig()['delivery'] ?? null, 'Binding the watch dropped email as the result target.');

        $this->client->request('DELETE', '/api/v1/cloud/watches/'.$watchId, server: $cloud['server']);
        $this->em->clear();
        $again = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $again);
        self::assertSame(SavedTask::TRIGGER_MANUAL, $again->getTriggerType());
        self::assertSame(SavedTaskDelivery::EMAIL, $again->getTriggerConfig()['delivery'] ?? null, 'Removing the watch dropped email as the result target.');
    }

    public function testAWatchedTaskKeepsItsStepsReadableWhenBoundAndWhenReleased(): void
    {
        $this->enable();
        $cloud = $this->cloud('steps');
        $task = $this->taskOf($cloud['user'], self::STEPS);
        $factory = static::getContainer()->get(SavedTaskPlanFactory::class);

        $watchId = $this->watchFor($task, $cloud['server']);
        $this->em->clear();
        $bound = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $bound);
        self::assertSame(SavedTask::TRIGGER_FILE_EVENT, $bound->getGraph()['trigger']['type'] ?? null, 'The steps of a watched task still name "start yourself" (#4128).');
        self::assertCount(2, $factory->fromTask($bound, 'en')->nodes);

        $this->client->request('DELETE', '/api/v1/cloud/watches/'.$watchId, server: $cloud['server']);
        $this->em->clear();
        $released = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $released);
        self::assertSame(SavedTask::TRIGGER_MANUAL, $released->getTriggerType());
        self::assertSame(SavedTask::TRIGGER_MANUAL, $released->getGraph()['trigger']['type'] ?? null, 'The steps of a released task still name the watch.');
        self::assertCount(2, $factory->fromTask($released, 'en')->nodes);
    }

    public function testANewFileRunsTheStepsStoredOnTheWatchedTask(): void
    {
        $this->enable();
        $cloud = $this->cloud('stepsrun');
        $task = $this->taskOf($cloud['user'], self::STEPS);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());

        $this->settle($watchId);
        $this->sweep();

        $runs = $this->runsOf($task);
        self::assertCount(1, $runs);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $runs[0]->getStatus(), (string) $runs[0]->getError());
        $ran = array_column($runs[0]->getPlanSnapshot()['cards'] ?? [], 'nodeId');
        self::assertSame(['step_1', 'step_2'], $ran, 'The run did not take the steps stored on the task (#4128).');
    }

    public function testTheTaskOfAWatchGetsTheNewFile(): void
    {
        $this->enable();
        $cloud = $this->cloud('taskfile');
        $task = $this->taskOf($cloud['user'], self::STEPS);
        $watchId = $this->watchFor($task, $cloud['server']);

        $this->newFile($watchId, $cloud['server'], 'doc-1');

        $runs = $this->runsOf($task);
        self::assertCount(1, $runs);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $runs[0]->getStatus(), (string) $runs[0]->getError());
        $message = $this->em->find(Message::class, $runs[0]->getMessageId());
        self::assertInstanceOf(Message::class, $message);
        $files = $message->getFiles()->toArray();
        self::assertCount(1, $files, 'The task ran without the file that started it.');
        self::assertSame($this->itemOf($watchId, 'doc-1', 'v1')->getFileId(), $files[0]->getId());
        self::assertSame('notes.txt', $files[0]->getFileName());
        self::assertStringContainsString('The contract runs until March.', $files[0]->getFileText(), 'The steps of the task have the name of the file, not its text.');
    }

    public function testATaskNeverRunsWithoutTheFileThatStartedIt(): void
    {
        $this->enable();
        $cloud = $this->cloud('filegone');
        $task = $this->taskOf($cloud['user'], self::STEPS);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->em->getConnection()->executeStatement('DELETE FROM BFILES WHERE BID = ?', [$this->itemOf($watchId, 'doc-1', 'v1')->getFileId()]);

        $this->settle($watchId);
        $this->sweep();

        self::assertSame([], $this->runsOf($task));
        $item = $this->itemOf($watchId, 'doc-1', 'v1');
        self::assertSame(CloudWatchItem::STATE_FAILED, $item->getState());
        self::assertSame(CloudWatchItem::REASON_GONE, $item->getReason());
    }

    public function testStoppingAWatchLeavesATaskThatAnotherWatchHoldsByNow(): void
    {
        $this->enable();
        $cloud = $this->cloud('twowatches');
        $task = $this->taskOf($cloud['user']);
        $first = $this->watchFor($task, $cloud['server']);
        // The owner takes the task back and gives it to a second watch.
        $this->em->clear();
        $bound = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $bound);
        static::getContainer()->get(SavedTaskService::class)->update($bound, ['triggerType' => SavedTask::TRIGGER_MANUAL, 'triggerConfig' => []]);
        $second = $this->watchFor($task, $cloud['server'], 'second');

        $this->client->request('DELETE', '/api/v1/cloud/watches/'.$first, server: $cloud['server']);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $held = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $held);
        self::assertSame(SavedTask::TRIGGER_FILE_EVENT, $held->getTriggerType(), 'Stopping the first watch took the task away from the second (#4128).');
        self::assertSame($second, $held->getTriggerConfig()['watch_id'] ?? null);
    }

    public function testStoppingAWatchLeavesAScheduleItsTaskGotInTheMeantime(): void
    {
        $this->enable();
        $cloud = $this->cloud('keptschedule');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->em->clear();
        $bound = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $bound);
        static::getContainer()->get(SavedTaskService::class)->update($bound, [
            'triggerType' => SavedTask::TRIGGER_SCHEDULE,
            'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'],
            'allowUnattended' => true,
        ]);

        $this->client->request('DELETE', '/api/v1/cloud/watches/'.$watchId, server: $cloud['server']);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $scheduled = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $scheduled);
        self::assertSame(SavedTask::TRIGGER_SCHEDULE, $scheduled->getTriggerType(), 'Stopping the watch removed the schedule its task has by now (#4128).');
        self::assertSame('08:00', $scheduled->getTriggerConfig()['at'] ?? null);
    }

    public function testANewFileStartsTheWatchedTaskOnceAfterItSettles(): void
    {
        $this->enable();
        $cloud = $this->cloud('sweep');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertSame('waiting', $this->json()['state'], (string) $this->client->getResponse()->getContent());

        $this->sweep();
        self::assertSame([], $this->runsOf($task), 'A file that is still being written must not start the task.');

        $this->settle($watchId);
        $this->sweep();
        $runs = $this->runsOf($task);
        self::assertCount(1, $runs, 'A settled file must start the watched task once.');
        self::assertSame(SavedTask::TRIGGER_FILE_EVENT, $runs[0]->getTrigger());
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $runs[0]->getStatus(), (string) $runs[0]->getError());
        $item = $this->em->getRepository(CloudWatchItem::class)->findOneBy(['watchId' => $watchId]);
        self::assertInstanceOf(CloudWatchItem::class, $item);
        self::assertSame(CloudWatchItem::STATE_DONE, $item->getState());

        $this->settle($watchId);
        $this->sweep();
        self::assertCount(1, $this->runsOf($task), 'The next sweep started the task again for the same file.');
    }

    public function testWithSavedTasksOffANewFileStartsNoRun(): void
    {
        $this->enable();
        $cloud = $this->cloud('sweepoff');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $cloud['user']->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '0');
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());

        $this->settle($watchId);
        $this->sweep();

        self::assertSame([], $this->runsOf($task), 'The watch started a task although Saved Tasks are off for its owner.');
        $item = $this->em->getRepository(CloudWatchItem::class)->findOneBy(['watchId' => $watchId]);
        self::assertInstanceOf(CloudWatchItem::class, $item);
        self::assertSame(CloudWatchItem::STATE_FAILED, $item->getState());
        self::assertSame(CloudWatchItem::REASON_NOT_STARTED, $item->getReason(), 'No run failed: the task did not take the file.');
    }

    public function testANewFileDoesNotStartAWatchedTaskThatIsTurnedOff(): void
    {
        $this->enable();
        $cloud = $this->cloud('taskoff');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->em->clear();
        $bound = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $bound);
        $bound->setEnabled(false);
        $this->em->flush();
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());

        $this->settle($watchId);
        $this->sweep();

        self::assertSame([], $this->runsOf($task), 'The watch started a task that is turned off (#4118).');
        $item = $this->em->getRepository(CloudWatchItem::class)->findOneBy(['watchId' => $watchId]);
        self::assertInstanceOf(CloudWatchItem::class, $item);
        // The file is listed as one whose task did not run, and the watch counts it.
        self::assertSame(CloudWatchItem::STATE_FAILED, $item->getState());
        self::assertSame(CloudWatchItem::REASON_NOT_STARTED, $item->getReason(), 'No run failed: the task did not take the file.');
        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(CloudWatch::STATE_ACTIVE, $watch->getState(), 'A task that is turned off must not end its watch.');
        $off = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $off);
        self::assertSame(0, $off->getConsecutiveFailures(), 'A start that was refused must not count as a failed run.');

        // Turned on again, the next file starts the task.
        $off->setEnabled(true);
        $this->em->flush();
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-2', 'v1', $this->notes());
        $this->settle($watchId);
        $this->sweep();

        $runs = $this->runsOf($task);
        self::assertCount(1, $runs);
        self::assertSame(SavedTask::TRIGGER_FILE_EVENT, $runs[0]->getTrigger());
    }

    public function testAFileWhoseRunFailedIsListedAsFailedNotAsDone(): void
    {
        $this->enable();
        $cloud = $this->cloud('failedrun');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->failEveryRunOf($task, true);

        $this->newFile($watchId, $cloud['server'], 'doc-1');

        $runs = $this->runsOf($task);
        self::assertCount(1, $runs);
        self::assertSame(SavedTaskRun::STATUS_FAILED, $runs[0]->getStatus());
        $item = $this->em->getRepository(CloudWatchItem::class)->findOneBy(['watchId' => $watchId]);
        self::assertInstanceOf(CloudWatchItem::class, $item);
        self::assertSame(CloudWatchItem::STATE_FAILED, $item->getState(), 'A file whose run failed is listed as done (#4134).');
        self::assertSame(CloudWatchItem::REASON_FAILED_RUN, $item->getReason());
        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(['done' => 0, 'failed' => 1], array_intersect_key($watch->getCounts(), ['done' => 0, 'failed' => 0]));
        self::assertSame(CloudWatch::STATE_ACTIVE, $watch->getState(), 'One failed file must not stop the watch.');
    }

    public function testFiveFailedFilesInARowStopTheWatchAndItSaysWhy(): void
    {
        $this->enable();
        $cloud = $this->cloud('failing');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->failEveryRunOf($task, true);

        // Three failed runs pause the task; the files after that fail because it keeps failing.
        for ($file = 1; $file < CloudWatch::FAILING_AFTER; ++$file) {
            $this->newFile($watchId, $cloud['server'], 'doc-'.$file);
            self::assertSame(CloudWatch::STATE_ACTIVE, $this->em->find(CloudWatch::class, $watchId)?->getState(), 'The watch stopped after file '.$file.'.');
        }
        self::assertTrue($this->em->find(SavedTask::class, $task->getId())?->isAutoPaused());
        $this->newFile($watchId, $cloud['server'], 'doc-'.CloudWatch::FAILING_AFTER);

        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(CloudWatch::STATE_ATTENTION, $watch->getState(), 'A watch whose files all fail is still active (#4134).');
        self::assertSame(CloudWatch::REASON_FAILING, $watch->getReason());
        self::assertSame(CloudWatch::FAILING_AFTER, $watch->getCounts()['failed']);
        $this->client->request('GET', '/api/v1/cloud/watches', server: $cloud['server']);
        self::assertSame('Stopped after 5 failed files in a row', $this->json()['items'][0]['sentence'] ?? null);
    }

    public function testAFileThatIsDoneStartsTheRowOfFailedFilesAnew(): void
    {
        $this->enable();
        $cloud = $this->cloud('row');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);

        // Five failed files, and the third of the last three pauses the task:
        // without the good file in between the watch would stop here.
        foreach ([true, true, false, true, true, true] as $number => $fails) {
            $this->failEveryRunOf($task, $fails);
            $this->newFile($watchId, $cloud['server'], 'doc-'.$number);
        }

        self::assertTrue($this->em->find(SavedTask::class, $task->getId())?->isAutoPaused());
        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(['done' => 1, 'failed' => CloudWatch::FAILING_AFTER], array_intersect_key($watch->getCounts(), ['done' => 0, 'failed' => 0]));
        self::assertSame(CloudWatch::STATE_ACTIVE, $watch->getState(), 'Five failed files with a good one in between stopped the watch.');
    }

    /**
     * A file the task did not take because its owner had turned it off is no
     * failed run, so it is no part of the row that stops the watch.
     */
    public function testFilesATurnedOffTaskDidNotTakeDoNotCountOnceItRunsAgain(): void
    {
        $this->enable();
        $cloud = $this->cloud('mixedrow');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->turn($task, false);
        for ($file = 1; $file < CloudWatch::FAILING_AFTER; ++$file) {
            $this->newFile($watchId, $cloud['server'], 'off-'.$file);
        }
        $this->turn($task, true);
        $this->failEveryRunOf($task, true);

        // Three failed runs pause the task. With the four files from before the row would be full.
        for ($file = 1; $file <= SavedTask::AUTO_PAUSE_AFTER; ++$file) {
            $this->newFile($watchId, $cloud['server'], 'on-'.$file);
        }

        self::assertTrue($this->em->find(SavedTask::class, $task->getId())?->isAutoPaused());
        $reasons = array_count_values(array_map(
            static fn (CloudWatchItem $item): string => (string) $item->getReason(),
            $this->em->getRepository(CloudWatchItem::class)->findBy(['watchId' => $watchId]),
        ));
        self::assertSame(
            [CloudWatchItem::REASON_NOT_STARTED => CloudWatch::FAILING_AFTER - 1, CloudWatchItem::REASON_FAILED_RUN => SavedTask::AUTO_PAUSE_AFTER],
            $reasons,
        );
        self::assertSame(CloudWatch::STATE_ACTIVE, $this->em->find(CloudWatch::class, $watchId)?->getState(), 'Files a turned-off task did not take stopped the watch as failing.');
    }

    /**
     * Failed runs turned the task off. Then Saved Tasks are turned off for
     * the account: the next files are refused for that, not for the failed
     * runs, and do not fill the row.
     */
    public function testFilesRefusedBecauseSavedTasksAreOffDoNotCountAfterAnAutomaticPause(): void
    {
        $this->enable();
        $cloud = $this->cloud('featureoff');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->failEveryRunOf($task, true);
        for ($file = 1; $file <= SavedTask::AUTO_PAUSE_AFTER; ++$file) {
            $this->newFile($watchId, $cloud['server'], 'failed-'.$file);
        }
        self::assertTrue($this->em->find(SavedTask::class, $task->getId())?->isAutoPaused());

        static::getContainer()->get(ConfigRepository::class)->setValue((int) $cloud['user']->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '0');
        $this->em->flush();
        for ($file = SavedTask::AUTO_PAUSE_AFTER; $file < CloudWatch::FAILING_AFTER; ++$file) {
            $this->newFile($watchId, $cloud['server'], 'refused-'.$file);
        }

        $reasons = array_count_values(array_map(
            static fn (CloudWatchItem $item): string => (string) $item->getReason(),
            $this->em->getRepository(CloudWatchItem::class)->findBy(['watchId' => $watchId]),
        ));
        self::assertSame(
            [CloudWatchItem::REASON_FAILED_RUN => SavedTask::AUTO_PAUSE_AFTER, CloudWatchItem::REASON_NOT_STARTED => CloudWatch::FAILING_AFTER - SavedTask::AUTO_PAUSE_AFTER],
            $reasons,
        );
        self::assertSame(CloudWatch::STATE_ACTIVE, $this->em->find(CloudWatch::class, $watchId)?->getState(), 'Files refused because Saved Tasks are off stopped the watch as failing.');
    }

    /**
     * The owner starts a watch that stopped as failing again and turns its
     * task on. The files that failed before are still listed; the first new
     * failure does not stop the watch because of them.
     */
    public function testAWatchItsOwnerStartedAgainIsNotStoppedByTheFirstNewFailure(): void
    {
        $this->enable();
        $cloud = $this->cloud('revived');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->failEveryRunOf($task, true);
        for ($file = 1; $file <= CloudWatch::FAILING_AFTER; ++$file) {
            $this->newFile($watchId, $cloud['server'], 'doc-'.$file);
        }
        self::assertSame(CloudWatch::REASON_FAILING, $this->em->find(CloudWatch::class, $watchId)?->getReason());

        foreach (['paused', 'active'] as $state) {
            $this->client->request('PATCH', '/api/v1/cloud/watches/'.$watchId, server: $cloud['server'] + ['CONTENT_TYPE' => 'application/json'], content: json_encode(['state' => $state], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        }
        $this->turn($task, true);
        $this->newFile($watchId, $cloud['server'], 'again-1');

        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(CloudWatch::STATE_ACTIVE, $watch->getState(), 'One failure after the restart stopped the watch again.');

        // It still gives up when the task keeps failing: the third failure pauses the task.
        $this->newFile($watchId, $cloud['server'], 'again-2');
        self::assertSame(CloudWatch::STATE_ACTIVE, $this->em->find(CloudWatch::class, $watchId)?->getState());
        $this->newFile($watchId, $cloud['server'], 'again-3');
        self::assertSame(CloudWatch::REASON_FAILING, $this->em->find(CloudWatch::class, $watchId)?->getReason());
    }

    public function testFilesForATaskItsOwnerTurnedOffNeverStopTheWatch(): void
    {
        $this->enable();
        $cloud = $this->cloud('offrow');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->em->clear();
        $bound = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $bound);
        $bound->setEnabled(false);
        $this->em->flush();

        for ($file = 0; $file <= CloudWatch::FAILING_AFTER; ++$file) {
            $this->newFile($watchId, $cloud['server'], 'doc-'.$file);
        }

        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(CloudWatch::FAILING_AFTER + 1, $watch->getCounts()['failed']);
        self::assertSame(CloudWatch::STATE_ACTIVE, $watch->getState(), 'A task that is turned off must not end its watch (#4118).');
    }

    public function testANewFileAfterItsTaskWasDeletedStopsTheWatchAndSaysWhy(): void
    {
        $this->enable();
        $cloud = $this->cloud('taskgone');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        static::getContainer()->get(SavedTaskDeletion::class)->delete($task);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-2', 'v1', $this->notes());

        $this->settle($watchId);
        $this->sweep();

        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(CloudWatch::STATE_ATTENTION, $watch->getState(), 'The watch still takes files for a task that was deleted.');
        self::assertSame(CloudWatch::REASON_TASK_GONE, $watch->getReason());
        $queued = array_filter(
            static::getContainer()->get(CloudWatchItemRepository::class)->due(time()),
            static fn (CloudWatchItem $item): bool => $item->getWatchId() === $watchId,
        );
        self::assertSame([], $queued, 'The other file of the stopped watch still takes a place in every sweep.');
    }

    public function testAScheduleOnTheWatchedTaskEndsTheWatch(): void
    {
        $this->enable();
        $cloud = $this->cloud('rescheduled');
        $task = $this->taskOf($cloud['user']);
        $watchId = $this->watchFor($task, $cloud['server']);
        $this->em->clear();
        $bound = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $bound);
        static::getContainer()->get(SavedTaskService::class)->update($bound, [
            'triggerType' => SavedTask::TRIGGER_SCHEDULE,
            'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'],
            'allowUnattended' => true,
        ]);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());

        $this->settle($watchId);
        $this->sweep();

        self::assertSame([], $this->runsOf($task), 'The watch started a task that now runs on a schedule.');
        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);
        self::assertSame(CloudWatch::STATE_STOPPED, $watch->getState());
        self::assertSame(CloudWatch::REASON_BY_OWNER, $watch->getReason());
    }

    public function testErasingAnAccountWhoseCloudIsDisconnectedRemovesItsWatchedFiles(): void
    {
        $this->enable();
        $cloud = $this->cloud('erase');
        $watchId = $this->watchFor($this->taskOf($cloud['user']), $cloud['server']);
        $this->sendWatchFile($watchId, $cloud['server'], 'doc-1', 'v1', $this->notes());
        self::assertSame(1, $this->em->getRepository(CloudWatchItem::class)->count(['watchId' => $watchId]));
        // Disconnecting the cloud removes the link the watch was made through.
        $identity = $this->em->find(ExternalIdentity::class, $cloud['identity']->getId());
        self::assertInstanceOf(ExternalIdentity::class, $identity);
        $this->em->remove($identity);
        $this->em->flush();

        static::getContainer()->get(CloudWatchEraser::class)->erase(new UserErasure((int) $cloud['user']->getId(), $cloud['user']->getMail()));

        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(CloudWatchItem::class)->count(['watchId' => $watchId]), 'Erasing the account left its watched files behind.');
    }

    /** @param list<array<string, mixed>>|null $steps stored steps, as the steps editor saves them */
    private function taskOf(User $owner, ?array $steps = null): SavedTask
    {
        $ownerId = (int) $owner->getId();
        static::getContainer()->get(ConfigRepository::class)->setValue($ownerId, SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $prompt = new Prompt();
        $prompt->setOwnerId($ownerId);
        $prompt->setLanguage('en');
        $prompt->setTopic('watch-'.bin2hex(random_bytes(3)));
        $prompt->setShortDescription('Contract check');
        $prompt->setPrompt('Summarize the new contract in one sentence.');
        $this->em->persist($prompt);
        $this->em->flush();
        $task = new SavedTask($ownerId, (int) $prompt->getId(), 'Contract check');
        if (null !== $steps) {
            $task->setGraph(['version' => 1, 'trigger' => ['type' => SavedTask::TRIGGER_MANUAL], 'nodes' => $steps]);
        }
        $this->em->persist($task);
        $this->em->flush();

        return $task;
    }

    /**
     * @param array<string, string> $server
     */
    private function watchFor(SavedTask $task, array $server, string $folder = 'incoming'): int
    {
        $this->client->request('POST', '/api/v1/cloud/watches', server: $server + ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'target_kind' => 'folder',
            'target_id' => $folder,
            'target_path' => ucfirst($folder),
            'preset' => 'task',
            'task_id' => $task->getId(),
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $id = $this->json()['id'];
        self::assertIsInt($id);

        return $id;
    }

    /** @param array<string, string> $server */
    private function searchableWatch(array $server, string $knowledgeFolder, string $folder = 'incoming'): int
    {
        $this->client->request('POST', '/api/v1/cloud/watches', server: $server + ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'target_kind' => 'folder',
            'target_id' => $folder,
            'target_path' => ucfirst($folder),
            'preset' => 'keep_searchable',
            'group_key' => $knowledgeFolder,
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $id = $this->json()['id'];
        self::assertIsInt($id);

        return $id;
    }

    private function itemOf(int $watchId, string $remoteId, string $version): CloudWatchItem
    {
        $item = static::getContainer()->get(CloudWatchItemRepository::class)->findVersion($watchId, $remoteId, $version);
        self::assertInstanceOf(CloudWatchItem::class, $item);

        return $item;
    }

    private function turn(SavedTask $task, bool $on): void
    {
        $this->em->clear();
        $stored = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $stored);
        $stored->setEnabled($on);
        $this->em->flush();
    }

    /** A new file arrives, settles, and the sweep takes it. */
    private function newFile(int $watchId, array $server, string $remoteId): void
    {
        $this->sendWatchFile($watchId, $server, $remoteId, 'v1', $this->notes());
        $this->settle($watchId);
        $this->sweep();
    }

    /** A run of a task whose instruction is turned off starts and ends as failed. */
    private function failEveryRunOf(SavedTask $task, bool $fails): void
    {
        $this->em->getConnection()->executeStatement('UPDATE BPROMPTS SET BENABLED = :on WHERE BID = :id', ['on' => $fails ? 0 : 1, 'id' => $task->getPromptId()]);
        $this->em->clear();
    }

    private function notes(string $text = 'The contract runs until March.'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'watch');
        self::assertIsString($path);
        file_put_contents($path, $text);

        return $path;
    }

    private function storedFilesBeside(File $file): int
    {
        $path = static::getContainer()->get(FileStorageService::class)->getAbsolutePath($file->getFilePath());

        return count(glob(dirname($path).'/*') ?: []);
    }

    /** A file that was handed to the worker and not taken yet. */
    private function queued(int $watchId, array $server, string $sourceId = 'doc-1'): CloudWatchItem
    {
        $this->sendWatchFile($watchId, $server, $sourceId, 'v1', $this->notes());
        $item = $this->itemOf($watchId, $sourceId, 'v1')->mark(CloudWatchItem::STATE_QUEUED, null);
        $this->em->flush();

        return $item;
    }

    private function reading(FileUploadService $uploads, ?MessageBusInterface $bus = null): WatchedFileReading
    {
        $container = static::getContainer();

        return new WatchedFileReading(
            $container->get(CloudWatchItemRepository::class),
            $container->get(CloudWatchRepository::class),
            $container->get(FileRepository::class),
            new CloudFileReader($uploads, $this->createStub(VectorStorageFacade::class), $container->get(ReadingSlots::class), $container->get(OutdatedCopies::class), $this->em),
            $container->get(CloudFileStatusCache::class),
            $this->em,
            $this->locks(),
            $bus ?? new KeptMessages(),
            new NullLogger(),
        );
    }

    private function taskRuns(?FileProcessor $reader, MessageBusInterface $bus): WatchedFileRun
    {
        $container = static::getContainer();
        $items = $container->get(CloudWatchItemRepository::class);
        $file = $reader instanceof FileProcessor
            ? new TaskFile($container->get(FileRepository::class), $container->get(FileStorageService::class), $container->get(ReadingSlots::class), $this->em, $items, $reader, new NullLogger(), $container->get(RateLimitService::class))
            : $container->get(TaskFile::class);

        return new WatchedFileRun(
            $items,
            $container->get(CloudWatchRepository::class),
            $file,
            $container->get(SavedTaskRunner::class),
            $this->em,
            $container->get(WatchTasks::class),
            $container->get(WatchPublisher::class),
            $this->locks(),
            $bus,
        );
    }

    /** Files whose copy is gone, to fill the hour of a watch. */
    private function files(int $watchId, int $count, string $state, ?string $reason, int $at): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->em->getConnection()->insert('BCLOUDWATCHITEMS', [
                'BWATCHID' => $watchId,
                'BSOURCEID' => 'row-'.bin2hex(random_bytes(6)),
                'BVERSION' => 'v1',
                'BFILEID' => 0,
                'BSTATE' => $state,
                'BREASON' => $reason,
                'BCREATED' => $at,
                'BUPDATED' => $at,
            ]);
        }
    }

    private function locks(): WatchLocks
    {
        return new WatchLocks(static::getContainer()->get(LockFactory::class));
    }

    /** @return array<string, int> */
    private function countsOf(int $watchId): array
    {
        $this->em->clear();
        $watch = $this->em->find(CloudWatch::class, $watchId);
        self::assertInstanceOf(CloudWatch::class, $watch);

        return $watch->getCounts();
    }

    private function filesRead(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM BUSELOG WHERE BUSERID = ? AND BACTION = 'FILE_ANALYSIS'", [$user->getId()]);
    }

    /** The file has been quiet for longer than the settle time. */
    private function settle(int $watchId): void
    {
        $this->age($watchId, QuietPeriod::SECONDS + 1);
    }

    private function age(int $watchId, int $seconds): void
    {
        $this->em->createQuery('UPDATE '.CloudWatchItem::class.' i SET i.updated = i.updated - :age WHERE i.watchId = :watch')
            ->setParameter('age', $seconds)
            ->setParameter('watch', $watchId)
            ->execute();
        $this->em->clear();
    }

    private function sweep(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:cloud-watches:sweep'));
        $tester->execute([]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->em->clear();
    }

    /** @return list<SavedTaskRun> */
    private function runsOf(SavedTask $task): array
    {
        return $this->em->getRepository(SavedTaskRun::class)->findBy(['savedTaskId' => $task->getId()]);
    }

    private function enable(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, CloudFilesConfig::GROUP, CloudFilesConfig::ENABLED, '1');
        $this->em->flush();
    }

    /**
     * @param list<string> $scopes
     *
     * @return array{user: User, identity: ExternalIdentity, instance_id: string, server: array<string, string>}
     */
    private function cloud(string $prefix, array $scopes = ['cloud:watch', 'files']): array
    {
        $instanceId = 'pi_'.$prefix.bin2hex(random_bytes(3));
        $this->em->persist(new PlatformInstance('nextcloud', $instanceId, $prefix.'.example', ['https://'.$prefix.'.example/callback'], PlatformInstance::STATUS_ACTIVE));

        return $this->personOn($prefix, $instanceId, 'ada', $scopes);
    }

    /**
     * @param list<string> $scopes
     *
     * @return array{user: User, identity: ExternalIdentity, instance_id: string, server: array<string, string>}
     */
    private function personOn(string $prefix, string $instanceId, string $externalId, array $scopes = ['cloud:watch', 'files']): array
    {
        $user = $this->person($prefix);
        $plain = 'sk_'.bin2hex(random_bytes(29));
        $key = new ApiKey();
        $key->setOwner($user);
        $key->setKey($plain);
        $key->setName('cloud');
        $key->setStatus('active');
        $key->setScopes($scopes);
        $this->em->persist($key);
        $this->em->flush();
        $identity = (new ExternalIdentity())
            ->setUserId((int) $user->getId())
            ->setSource('nextcloud')
            ->setInstanceId($instanceId)
            ->setExternalId($externalId)
            ->setApiKeyId((int) $key->getId())
            ->setStatus(ExternalIdentity::STATUS_ACTIVE);
        $this->em->persist($identity);
        $this->em->flush();

        return [
            'user' => $user,
            'identity' => $identity,
            'instance_id' => $instanceId,
            'server' => ['HTTP_X_API_KEY' => $plain],
        ];
    }

    private function person(string $prefix): User
    {
        $user = (new User())
            ->setMail($prefix.'-'.bin2hex(random_bytes(3)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @param array<string, string> $server
     */
    private function sendWatchFile(int|string $watchId, array $server, string $remoteId, string $version, string $path, bool $ownWrite = false): void
    {
        $fields = [
            'id' => $remoteId,
            'version' => $version,
            'name' => 'notes.txt',
            'event' => 'created',
        ];
        if ($ownWrite) {
            $fields['own_write'] = '1';
        }
        $this->client->request(
            'POST',
            '/api/v1/cloud/watches/'.$watchId.'/files',
            $fields,
            ['file' => new UploadedFile($path, 'notes.txt', 'text/plain', null, true)],
            $server,
        );
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function reconcile(int $watchId, array $server, string $remoteId, string $version): array
    {
        $this->client->request('POST', '/api/v1/cloud/watches/'.$watchId.'/reconcile', server: $server + ['CONTENT_TYPE' => 'application/json'], content: json_encode(['items' => [['id' => $remoteId, 'version' => $version]]], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $this->json();
    }

    private function recordCopyOut(int $ownerId, int $identityId, string $remoteId): void
    {
        $file = new File();
        $file->setUserId($ownerId);
        $file->setFileName('copied.txt');
        $file->setFilePath('/uploads/copied.txt');
        $file->setFileType('txt');
        $file->setFileSize(4);
        $file->setFileMime('text/plain');
        $file->setStatus('uploaded');
        $this->em->persist($file);
        $this->em->flush();
        $fileId = $file->getId();
        self::assertIsInt($fileId);
        $delivery = new CloudDelivery($ownerId, $fileId, $identityId, CloudDelivery::TARGET_KIND_FOLDER, 'Incoming', CloudDelivery::CONFLICT_RENAME);
        $delivery->markDelivered('/Incoming/copied.txt', $remoteId, null);
        $this->em->persist($delivery);
        $this->em->flush();
    }

    private function deliveriesFor(int $identityId): int
    {
        return $this->em->getRepository(CloudDelivery::class)->count(['identityId' => $identityId]);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, (string) $this->client->getResponse()->getContent());

        return $decoded;
    }
}
