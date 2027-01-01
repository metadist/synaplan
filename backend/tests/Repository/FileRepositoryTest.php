<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Chat;
use App\Entity\ExternalIdentity;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\FileListRowQuery;
use App\Repository\FileRepository;
use App\Repository\StaleFileQuery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Integration tests for chat-scoped file lookup.
 *
 * findFilesByChatId() must see both BMESSAGEID rows and junction-table
 * attachments without loading every message ID into PHP first.
 */
class FileRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private FileRepository $repository;

    /** @var list<object> */
    private array $toRemove = [];

    protected function setUp(): void
    {
        parent::setUp();

        $kernel = self::bootKernel();
        $this->em = $kernel->getContainer()
            ->get('doctrine')
            ->getManager();
        $repository = $this->em->getRepository(File::class);
        self::assertInstanceOf(FileRepository::class, $repository);
        $this->repository = $repository;
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->toRemove) as $entity) {
            if ($this->em->contains($entity)) {
                $this->em->remove($entity);
            }
        }
        $this->em->flush();

        parent::tearDown();
    }

    public function testAListedFileBringsItsTextOnlyWhenAsked(): void
    {
        $user = $this->createUser('file-text-'.bin2hex(random_bytes(4)));
        $file = $this->storedFile($user, 'vectorized', str_repeat('ä', 300));
        $id = (int) $file->getId();
        $this->em->clear();

        $listed = $this->repository->findByUserPaginated((int) $user->getId(), null, 0, 50)['files'][0];
        $text = new \ReflectionProperty(File::class, 'fileText');
        self::assertTrue($text->isLazy($listed));

        $query = new FileListRowQuery($this->em->getConnection());
        $head = $query->heads([$id])[$id];
        self::assertSame(str_repeat('ä', 200), $head->text);
        self::assertSame(600, $head->bytes);

        $query->storeVectorState($listed->setChunkCount(3)->setVectorState(File::VECTOR_STATE_VECTORIZED));
        $query->storeVectorState($listed->setStatus('error')->setChunkCount(9));
        $query->storeMissingGroupKey($id, 'Letters');
        $query->storeMissingGroupKey($id, 'Other');
        self::assertTrue($text->isLazy($listed));
        $this->em->clear();
        $stored = $this->em->find(File::class, $id);
        self::assertSame(3, $stored->getChunkCount(), 'the second change belonged to a state the file is not in');
        self::assertSame(File::VECTOR_STATE_VECTORIZED, $stored->getVectorState());
        self::assertSame('Letters', $stored->getGroupKey());
        self::assertSame(str_repeat('ä', 300), $stored->getFileText());
        $this->toRemove = [$this->em->find(User::class, $user->getId()), $stored];
    }

    public function testOnlyFilesWithoutASignAreStale(): void
    {
        $user = $this->createUser('file-text-'.bin2hex(random_bytes(4)));
        $dead = $this->storedFile($user, 'extracting', 'a')->setUpdatedAt(1000);
        $alive = $this->storedFile($user, 'extracting', 'b')->setUpdatedAt(3000);
        $done = $this->storedFile($user, 'vectorized', 'c')->setUpdatedAt(1000);
        $this->em->flush();

        $found = iterator_to_array((new StaleFileQuery($this->em))->find(2000, ['extracting'], 200), false);

        self::assertContains($dead, $found);
        self::assertNotContains($alive, $found);
        self::assertNotContains($done, $found);
    }

    private function storedFile(User $user, string $status, string $text): File
    {
        $file = new File();
        $file->setUserId((int) $user->getId());
        $file->setFileName('a.txt');
        $file->setFilePath('a.txt');
        $file->setFileType('txt');
        $file->setStatus($status);
        $file->setFileText($text);
        $this->em->persist($file);
        $this->em->flush();
        $this->toRemove[] = $file;

        return $file;
    }

    /** A file that was changed since it was read is found with the text before, if it ever had any entries. */
    public function testWhatTheSearchFindsCanBeListed(): void
    {
        $user = $this->createUser('searchable-'.bin2hex(random_bytes(4)));
        foreach ([['vectorized', 3], ['stale', 3], ['stale', 0], ['none', 0], ['pending', 0], ['failed', 0], ['not_applicable', 0]] as [$state, $chunks]) {
            $this->storedFile($user, 'extracted', 'text')->setVectorState($state)->setChunkCount($chunks)->setFileName($state.'-'.$chunks)->setGroupKey('Offers');
        }
        $this->em->flush();
        $list = function (string $filter) use ($user): array {
            $names = array_map(static fn (File $file): string => $file->getFileName(), $this->repository->findByUserPaginated((int) $user->getId(), null, 0, 50, filters: ['vector_state' => $filter])['files']);
            sort($names);
            self::assertSame(\count($names), $this->repository->getGroupCountsByUser((int) $user->getId(), ['vector_state' => $filter])['Offers'] ?? 0);

            return $names;
        };

        self::assertSame(['stale-3', 'vectorized-3'], $list('searchable'));
        self::assertSame(['failed-0', 'none-0', 'pending-0', 'stale-0'], $list('not_searchable'));
        self::assertSame(['stale-3', 'vectorized-3'], $list('vectorized,searchable'));
        self::assertSame(['stale-0', 'stale-3'], $list('stale'));
        self::assertSame(['not_applicable-0', 'stale-3', 'vectorized-3'], $list('not_applicable, searchable'));
    }

    public function testFindFilesByChatIdReturnsEmptyForInvalidChatId(): void
    {
        $this->assertSame([], $this->repository->findFilesByChatId(1, 0));
        $this->assertSame([], $this->repository->findFilesByChatId(1, -4));
    }

    public function testFindFilesByChatIdSeesMessageIdAndAttachmentChannels(): void
    {
        $user = $this->createUser('files-chat-both');
        $chat = $this->createChat($user, 'Both channels');
        $linkedMessage = $this->createMessage($user, $chat, 'linked');
        $attachedMessage = $this->createMessage($user, $chat, 'attached');

        $viaMessageId = $this->createFile($user, 'via-message-id.pdf');
        $viaMessageId->setMessageId($linkedMessage->getId());
        $this->em->flush();

        $viaAttachment = $this->createFile($user, 'via-attachment.pdf');
        $attachedMessage->addFile($viaAttachment);
        $this->em->flush();

        $found = $this->repository->findFilesByChatId((int) $user->getId(), (int) $chat->getId());
        $ids = $this->idsOf($found);

        $this->assertContains($viaMessageId->getId(), $ids);
        $this->assertContains($viaAttachment->getId(), $ids);
    }

    public function testFindFilesByChatIdIgnoresOtherChatsAndUsers(): void
    {
        $user = $this->createUser('files-chat-scope');
        $otherUser = $this->createUser('files-chat-other');
        $chat = $this->createChat($user, 'Mine');
        $otherChat = $this->createChat($user, 'Other chat');
        $foreignChat = $this->createChat($otherUser, 'Foreign');

        $mine = $this->createFile($user, 'mine.pdf');
        $mine->setMessageId($this->createMessage($user, $chat, 'mine')->getId());

        $sameUserOtherChat = $this->createFile($user, 'other-chat.pdf');
        $sameUserOtherChat->setMessageId($this->createMessage($user, $otherChat, 'other')->getId());

        $foreign = $this->createFile($otherUser, 'foreign.pdf');
        $foreign->setMessageId($this->createMessage($otherUser, $foreignChat, 'foreign')->getId());
        $this->em->flush();

        $found = $this->repository->findFilesByChatId((int) $user->getId(), (int) $chat->getId());
        $ids = $this->idsOf($found);

        $this->assertSame([$mine->getId()], $ids);
    }

    public function testFindByUserPaginatedKeepsAFolderNamedZero(): void
    {
        $user = $this->createUser('folder-zero');
        $inZero = $this->createFile($user, 'in-zero.pdf');
        $inZero->setGroupKey('0');
        $inOther = $this->createFile($user, 'in-other.pdf');
        $inOther->setGroupKey('notes');
        $this->em->flush();

        $found = $this->repository->findByUserPaginated((int) $user->getId(), '0', 0, 50);
        $ids = $this->idsOf($found['files']);

        $this->assertSame([$inZero->getId()], $ids);
        $this->assertSame(1, $found['total']);
    }

    public function testGetGroupCountsByUserDropsFoldersWithoutMatchingFiles(): void
    {
        $user = $this->createUser('group-filter');
        $sheetFolder = 'Sheets_'.bin2hex(random_bytes(3));
        $docFolder = 'Docs_'.bin2hex(random_bytes(3));

        $sheet = $this->createFile($user, 'budget.xlsx');
        $sheet->setFileType('xlsx');
        $sheet->setGroupKey($sheetFolder);

        $csv = $this->createFile($user, 'budget.csv');
        $csv->setFileType('csv');
        $csv->setGroupKey($sheetFolder);

        $doc = $this->createFile($user, 'notes.pdf');
        $doc->setGroupKey($docFolder);
        $this->em->flush();

        $userId = (int) $user->getId();
        $all = $this->repository->getGroupCountsByUser($userId);
        $this->assertSame(2, $all[$sheetFolder]);
        $this->assertSame(1, $all[$docFolder]);

        $sheets = $this->repository->getGroupCountsByUser($userId, [
            'file_type' => 'xlsx,csv',
        ]);

        $this->assertSame(2, $sheets[$sheetFolder]);
        $this->assertArrayNotHasKey($docFolder, $sheets);

        $leadingComma = $this->repository->getGroupCountsByUser($userId, ['file_type' => ',xlsx']);
        $this->assertSame(1, $leadingComma[$sheetFolder]);
    }

    public function testExcludeSourceHidesGeneratedFilesFromListAndFolderCounts(): void
    {
        $user = $this->createUser('exclude-source');
        $folder = 'Mine_'.bin2hex(random_bytes(3));

        $upload = $this->createFile($user, 'notes-'.bin2hex(random_bytes(3)).'.pdf');
        $upload->setGroupKey($folder);

        $generated = $this->createFile($user, 'picture-'.bin2hex(random_bytes(3)).'.png');
        $generated->setSource('generated');
        $generated->setStatus('generated');
        $generated->setGroupKey($folder);

        $compute = $this->createFile($user, 'sheet-'.bin2hex(random_bytes(3)).'.xlsx');
        $compute->setSource('compute');
        $compute->setGroupKey($folder);
        $this->em->flush();

        $userId = (int) $user->getId();
        $filters = ['exclude_source' => 'generated,compute'];

        $listed = $this->repository->findByUserPaginated($userId, null, 0, 50, [], $filters);
        $ids = $this->idsOf($listed['files']);
        $this->assertContains($upload->getId(), $ids);
        $this->assertNotContains($generated->getId(), $ids);
        $this->assertNotContains($compute->getId(), $ids);
        $this->assertSame(1, $listed['total']);

        $unfiltered = $this->repository->findByUserPaginated($userId, null, 0, 50);
        $allIds = $this->idsOf($unfiltered['files']);
        $this->assertContains($generated->getId(), $allIds);
        $this->assertContains($compute->getId(), $allIds);
        $this->assertSame(3, $unfiltered['total']);

        $counts = $this->repository->getGroupCountsByUser($userId, $filters);
        $this->assertSame(1, $counts[$folder]);

        $allCounts = $this->repository->getGroupCountsByUser($userId);
        $this->assertSame(3, $allCounts[$folder]);
    }

    public function testAProjectsSourcesStayOutOfTheLibrary(): void
    {
        $user = $this->createUser('project-sources');
        $userId = (int) $user->getId();
        $folder = 'Mine_'.bin2hex(random_bytes(3));
        $projectFolder = Project::GROUP_KEY_PREFIX.'6f1c0b6e-0000-4000-8000-'.bin2hex(random_bytes(6));

        $own = $this->createFile($user, 'own-'.bin2hex(random_bytes(3)).'.pdf');
        $own->setGroupKey($folder);
        $loose = $this->createFile($user, 'loose-'.bin2hex(random_bytes(3)).'.pdf');
        $source = $this->createFile($user, 'source-'.bin2hex(random_bytes(3)).'.pdf');
        $source->setSource('project_file');
        $source->setGroupKey($projectFolder);
        $named = $this->createFile($user, 'named-'.bin2hex(random_bytes(3)).'.pdf');
        $named->setGroupKey('project:customer-docs');
        $this->em->flush();

        $listed = $this->repository->findByUserPaginated($userId, null, 0, 50);
        $this->assertSame($this->sorted([$own->getId(), $loose->getId(), $named->getId()]), $this->sorted($this->idsOf($listed['files'])));
        $this->assertSame(3, $listed['total']);

        $inFolder = $this->repository->findByUserPaginated($userId, $projectFolder, 0, 50);
        $this->assertSame(0, $inFolder['total']);

        $this->assertSame([$folder => 1, 'project:customer-docs' => 1], $this->repository->getGroupCountsByUser($userId));

        $facets = $this->repository->getFacetsByUser($userId);
        $this->assertSame(3, $facets['total']);
        $this->assertArrayNotHasKey('project_file', $facets['source']);

        $this->assertTrue($this->repository->existsForUser($userId));

        $this->assertTrue(Project::isGroupKey($projectFolder));
        $this->assertFalse(Project::isGroupKey('project:customer-docs'));
        $this->assertFalse(Project::isGroupKey($folder));
    }

    public function testFindFilesByChatIdRespectsLimitNewestFirst(): void
    {
        $user = $this->createUser('files-chat-limit');
        $chat = $this->createChat($user, 'Limit');

        $older = $this->createFile($user, 'older.pdf');
        $older->setMessageId($this->createMessage($user, $chat, 'older')->getId());
        $this->em->flush();

        $newer = $this->createFile($user, 'newer.pdf');
        $newer->setMessageId($this->createMessage($user, $chat, 'newer')->getId());
        $this->em->flush();

        $found = $this->repository->findFilesByChatId((int) $user->getId(), (int) $chat->getId(), 1);

        $this->assertCount(1, $found);
        $this->assertSame($newer->getId(), $found[0]->getId());
    }

    public function testTwoCloudsWithTheSameRemoteIdDoNotOverwriteEachOther(): void
    {
        $user = $this->createUser('cloud');
        $this->identity($user, 'nextcloud', 'inst-a');
        $this->identity($user, 'nextcloud', 'inst-b');

        $onA = $this->createFile($user, 'a.txt');
        $onA->setSource('nextcloud');
        $onA->setSourceId('5678');
        $onA->setSourceInstance('inst-a');
        $this->em->flush();

        $found = $this->repository->findForOverwrite((int) $user->getId(), 'nextcloud', '5678', null, null, 'inst-b');
        self::assertNull($found);

        $same = $this->repository->findForOverwrite((int) $user->getId(), 'nextcloud', '5678', null, null, 'inst-a');
        self::assertSame($onA->getId(), $same?->getId());

        $plain = $this->repository->findForOverwrite((int) $user->getId(), 'nextcloud', '5678', null, null, null);
        self::assertNull($plain);
    }

    public function testAHiddenCopyIsNotTheFileOfTheCloud(): void
    {
        $user = $this->createUser('hidden-copy');
        $rows = [];
        foreach ([false, true] as $hidden) {
            $file = $this->createFile($user, 'contract.txt');
            $file->setSource('nextcloud');
            $file->setSourceId('5678');
            $file->setSourceInstance('inst-a');
            $file->setOriginalName('contract.txt');
            $file->setEphemeral($hidden);
            $rows[] = $file;
        }
        $this->em->flush();

        self::assertSame($rows[0], $this->repository->findForOverwrite((int) $user->getId(), 'nextcloud', '5678', null, null, 'inst-a'));
        self::assertSame($rows[0], $this->repository->findForOverwrite((int) $user->getId(), 'nextcloud', null, null, 'contract.txt', 'inst-a'));
        self::assertSame(['5678' => $rows[0]], $this->repository->findByUserSourceIds((int) $user->getId(), 'nextcloud', ['5678'], 'inst-a'));
    }

    public function testAnUnscopedFileIsClaimedOnlyForAnOwnerWithOneCloud(): void
    {
        $one = $this->createUser('one-cloud');
        $this->identity($one, 'nextcloud', 'inst-only');
        $file = $this->createFile($one, 'old.txt');
        $file->setSource('nextcloud');
        $file->setSourceId('5678');
        $this->em->flush();

        $claimed = $this->repository->findForOverwrite((int) $one->getId(), 'nextcloud', '5678', null, null, 'inst-only');
        self::assertSame('inst-only', $claimed?->getSourceInstance());

        $two = $this->createUser('two-clouds');
        $this->identity($two, 'nextcloud', 'inst-a');
        $this->identity($two, 'nextcloud', 'inst-b');
        $shared = $this->createFile($two, 'shared.txt');
        $shared->setSource('nextcloud');
        $shared->setSourceId('5678');
        $this->em->flush();

        self::assertNull($this->repository->findForOverwrite((int) $two->getId(), 'nextcloud', '5678', null, null, 'inst-a'));
    }

    public function testAnExactInstanceMatchWinsOverANewerUnscopedRow(): void
    {
        $user = $this->createUser('exact');
        $this->identity($user, 'nextcloud', 'inst-a');
        $this->identity($user, 'nextcloud', 'inst-b');
        $scoped = $this->createFile($user, 'scoped.txt');
        $scoped->setSource('nextcloud');
        $scoped->setSourceId('5678');
        $scoped->setSourceInstance('inst-a');
        $newer = $this->createFile($user, 'newer.txt');
        $newer->setSource('nextcloud');
        $newer->setSourceId('5678');
        $this->em->flush();

        $found = $this->repository->findForOverwrite((int) $user->getId(), 'nextcloud', '5678', null, null, 'inst-a');
        self::assertSame($scoped->getId(), $found?->getId());

        $byName = $this->repository->findForOverwrite((int) $user->getId(), 'nextcloud', null, null, 'scoped.txt', 'inst-b');
        self::assertNull($byName);
    }

    public function testCheckStalePersistsAClaimedInstance(): void
    {
        $user = $this->createUser('stale-claim');
        $this->identity($user, 'nextcloud', 'inst-only');
        $file = $this->createFile($user, 'claim.txt');
        $file->setSource('nextcloud');
        $file->setSourceId('99');
        $this->em->flush();

        $check = static::getContainer()->get(\App\Service\File\SourceStaleCheck::class);
        $check->check((int) $user->getId(), 'nextcloud', [['source_id' => '99', 'source_etag' => null]], 'inst-only');
        $this->em->clear();
        $reloaded = $this->em->find(File::class, $file->getId());
        self::assertSame('inst-only', $reloaded?->getSourceInstance());
    }

    private function identity(User $user, string $source, string $instanceId): void
    {
        $row = (new ExternalIdentity())
            ->setUserId((int) $user->getId())
            ->setSource($source)
            ->setInstanceId($instanceId)
            ->setExternalId($instanceId.'-user')
            ->setStatus(ExternalIdentity::STATUS_ACTIVE);
        $this->em->persist($row);
        $this->em->flush();
        $this->toRemove[] = $row;
    }

    private function createUser(string $prefix): User
    {
        $user = new User();
        $user->setMail($prefix.'_'.bin2hex(random_bytes(4)).'@test.com');
        $user->setPw('test123');
        $user->setProviderId('WEB');
        $user->setUserLevel('NEW');
        $this->em->persist($user);
        $this->em->flush();
        $this->toRemove[] = $user;

        return $user;
    }

    private function createChat(User $user, string $title): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $user->getId());
        $chat->setTitle($title);
        $this->em->persist($chat);
        $this->em->flush();
        $this->toRemove[] = $chat;

        return $chat;
    }

    private function createMessage(User $user, Chat $chat, string $text): Message
    {
        $message = new Message();
        $message->setUserId((int) $user->getId());
        $message->setChat($chat);
        $message->setTrackingId(time());
        $message->setUnixTimestamp(time());
        $message->setDateTime(date('YmdHis'));
        $message->setText($text);
        $message->setDirection('IN');
        $message->setProviderIndex('WEB');
        $message->setMessageType('TEST');
        $message->setTopic('CHAT');
        $message->setLanguage('en');
        $message->setStatus('complete');
        $this->em->persist($message);
        $this->em->flush();
        $this->toRemove[] = $message;

        return $message;
    }

    private function createFile(User $user, string $name): File
    {
        $file = new File();
        $file->setUserId((int) $user->getId());
        $file->setFileName($name);
        $file->setFilePath('/uploads/'.$name);
        $file->setFileType('pdf');
        $file->setFileSize(32);
        $file->setFileMime('application/pdf');
        $file->setStatus('uploaded');
        $this->em->persist($file);
        $this->toRemove[] = $file;

        return $file;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /**
     * @param list<File> $files
     *
     * @return list<int>
     */
    private function idsOf(array $files): array
    {
        $ids = [];
        foreach ($files as $file) {
            $id = $file->getId();
            if (null !== $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
