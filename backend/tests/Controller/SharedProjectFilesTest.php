<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\ProjectFileViewer;
use App\Repository\ProjectRepository;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\File\ProjectFileIntake;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectChatReaders;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The files of members in a shared project. Ana owns the project, Ben and
 * Cem are in it.
 */
final class SharedProjectFilesTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private User $cem;
    private Project $project;
    /** @var list<string> */
    private array $onDisk = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->cem = $this->newPerson('Cem Yilmaz');
        $this->project = $this->newProject($this->ana);
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $this->cem);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->onDisk, is_file(...)));
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testAMemberAddsASourceThatLiesInTheirOwnAccount(): void
    {
        $this->as($this->ben);
        $this->send('GET', $this->url());
        self::assertTrue($this->answer()['project']['canAddSources']);
        $this->send('POST', $this->url('/sources'), ['type' => 'text', 'title' => 'Paint', 'text' => 'Two coats of white']);
        self::assertResponseStatusCodeSame(201);
        $source = $this->answer()['sources'][0];
        self::assertSame([null, true, 'project'], [$source['addedBy'], $source['canManage'], $source['visibility']]);
        self::assertSame([$this->ben->getId(), $this->project->getGroupKey()], $this->placeOf($source['id']));

        foreach ([[$this->ana, true], [$this->cem, false]] as [$reader, $manages]) {
            $seen = $this->sourcesOf($reader);
            self::assertSame(['Paint'], array_column($seen, 'name'));
            self::assertSame(['id' => (int) $this->ben->getId(), 'name' => 'Ben Maler'], $seen[0]['addedBy']);
            self::assertSame($manages, $seen[0]['canManage']);
            self::assertStringNotContainsString($this->ben->getMail(), (string) $this->client->getResponse()->getContent());
        }
    }

    public function testAFullStorageOfTheMemberRefusesTheirFileAndNotTheOwners(): void
    {
        $this->ben->setUserLevel(AccountLevel::FREE);
        $full = $this->newProjectFile($this->project, 'film.mp4', by: $this->ben);
        $this->em->getConnection()->update('BFILES', ['BFILESIZE' => 2_000_000_000], ['BID' => $full->getId()]);

        $this->as($this->ben);
        $this->send('POST', $this->url('/sources'), ['type' => 'text', 'title' => 'Paint', 'text' => 'Two coats']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('storage_full', $this->answer()['code']);
        $this->as($this->ana);
        $this->send('POST', $this->url('/sources'), ['type' => 'text', 'title' => 'Paint', 'text' => 'Two coats']);
        self::assertResponseStatusCodeSame(201);
    }

    public function testAMemberManagesTheirOwnSourcesOnly(): void
    {
        $anas = (int) $this->newProjectFile($this->project, 'offer.pdf')->getId();
        $bens = (int) $this->newProjectFile($this->project, 'paint.pdf', by: $this->ben)->getId();
        $cems = (int) $this->newProjectFile($this->project, 'tiles.pdf', by: $this->cem)->getId();
        $this->as($this->ben);
        foreach ([$anas, $cems] as $id) {
            $this->send('PATCH', $this->url('/sources/'.$id), ['group' => 'Mine']);
            self::assertResponseStatusCodeSame(403);
            $this->send('DELETE', $this->url('/sources/'.$id));
            self::assertResponseStatusCodeSame(403);
            $this->send('POST', $this->url("/sources/$id/refresh"));
            self::assertResponseStatusCodeSame(403);
        }
        $this->send('PATCH', $this->url('/sources/'.$bens), ['group' => 'Mine']);
        self::assertResponseIsSuccessful();
        self::assertSame('Mine', $this->answer()['source']['group']);
        $this->send('DELETE', $this->url('/sources/'.$bens));
        self::assertResponseIsSuccessful();
        self::assertNull($this->placeOf($bens), 'The own file is deleted for good.');
        self::assertCount(2, $this->sourcesOf($this->ana));
    }

    public function testAMembersFileTheOwnerRemovesStaysInTheLibraryOfTheMember(): void
    {
        $mail = $this->newProjectFile($this->project, 'hello.eml', by: $this->ben);
        $attachment = $this->newProjectFile($this->project, 'plan.pdf', by: $this->ben);
        $this->em->getConnection()->update('BPROJECTFILES', ['BPARENTFILEID' => $mail->getId()], ['BFILEID' => $attachment->getId()]);
        $this->as($this->ana);
        $this->send('PATCH', $this->url('/sources/'.$attachment->getId()), ['group' => 'Plans']);
        self::assertResponseIsSuccessful();

        $this->send('DELETE', $this->url('/sources/'.$attachment->getId()));

        self::assertResponseIsSuccessful();
        self::assertSame([$this->ben->getId(), null], $this->placeOf((int) $attachment->getId()));
        self::assertSame(0, $this->rowsOf((int) $attachment->getId()));
        self::assertSame(['hello.eml'], array_column($this->sourcesOf($this->ben), 'name'));
        $this->send('GET', '/api/v1/files/'.$attachment->getId().'/content');
        self::assertResponseIsSuccessful('It is still their file.');
        $this->as($this->ana);
        $this->send('GET', '/api/v1/files/'.$attachment->getId().'/content');
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
    }

    public function testAGroupWithFilesOfOthersIsRenamedByTheOwnerOnly(): void
    {
        $bens = $this->inGroup($this->newProjectFile($this->project, 'paint.pdf', by: $this->ben), 'Paint');
        $cemsPrivate = $this->inGroup($this->newProjectFile($this->project, 'secret.pdf', by: $this->cem, visibility: ProjectFile::VISIBILITY_PRIVATE), 'Paint');
        $this->inGroup($this->newProjectFile($this->project, 'offer.pdf'), 'Offers');
        $this->inGroup($this->newProjectFile($this->project, 'offer2.pdf', by: $this->ben), 'Offers');
        $this->inGroup($this->newProjectFile($this->project, 'hidden.pdf', by: $this->cem, visibility: ProjectFile::VISIBILITY_PRIVATE), 'Hidden');

        $this->as($this->ben);
        $this->rename('Paint', 'Colours');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->answer()['moved'], 'The private file of somebody else is neither moved nor counted.');
        self::assertSame(['Colours', 'Paint'], [$this->groupOf($bens), $this->groupOf($cemsPrivate)]);
        $this->rename('Offers', 'Quotes');
        self::assertResponseStatusCodeSame(403);
        $this->rename('Hidden', 'Found');
        self::assertResponseStatusCodeSame(404);

        $this->as($this->ana);
        $this->rename('Offers', 'Quotes');
        self::assertSame(2, $this->answer()['moved']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: array<string, mixed>}>
     */
    public static function routesThatNameAFile(): iterable
    {
        yield 'move' => ['PATCH', '{project}/sources/{id}', ['group' => 'X']];
        yield 'remove' => ['DELETE', '{project}/sources/{id}'];
        yield 'refresh' => ['POST', '{project}/sources/{id}/refresh'];
        yield 'share with the project' => ['POST', '{project}/sources/{id}/share'];
        foreach (['content', 'download', 'thumb', 'export', 'revisions', 'group-key', 'share'] as $what) {
            yield 'GET '.$what => ['GET', '/api/v1/files/{id}/'.$what];
        }
        foreach (['process', 'describe', 'index-prompt', 'accept', 'share', 'migrate', 'mark-stale', 're-vectorize', 'revisions/1/restore'] as $what) {
            yield 'POST '.$what => ['POST', '/api/v1/files/{id}/'.$what, []];
        }
        yield 'group key' => ['PUT', '/api/v1/files/{id}/group-key', ['groupKey' => 'Taken']];
        yield 'no group key' => ['DELETE', '/api/v1/files/{id}/group-key'];
        yield 'no share' => ['DELETE', '/api/v1/files/{id}/share'];
        yield 'delete' => ['DELETE', '/api/v1/files/{id}'];
    }

    /**
     * A private file of Ben opens for nobody else, on no route, and nothing happens to it.
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('routesThatNameAFile')]
    public function testAPrivateFileOfAMemberIsNotThereForAnybodyElse(string $method, string $path, ?array $body = null): void
    {
        $file = $this->readable($this->newProjectFile($this->project, 'private.txt', by: $this->ben, visibility: ProjectFile::VISIBILITY_PRIVATE));
        $before = $this->stored($file);
        foreach ([$this->ana, $this->cem, $this->byGroup(), $this->removed(), $this->newPerson('Dora Lang')] as $reader) {
            $this->as($reader);
            $this->send($method, $this->path($path, $file), $body);
            self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404], $path.' as '.$reader->getMail());
            self::assertStringNotContainsString('private.txt', (string) $this->client->getResponse()->getContent());
        }
        $this->client->restart();
        $this->send($method, $this->path($path, $file), $body);
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403, 404]);
        self::assertSame($before, $this->stored($file));
    }

    /**
     * What Ben shows to everybody is read by everybody in the project, and changed outside of it by Ben alone.
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('routesThatNameAFile')]
    public function testAMembersFileIsReadInTheProjectAndChangedByNobodyElse(string $method, string $path, ?array $body = null): void
    {
        $file = $this->readable($this->newProjectFile($this->project, 'paint.txt', by: $this->ben));
        $before = $this->stored($file);
        $outside = [$this->removed(), $this->newPerson('Dora Lang')];
        foreach ($outside as $reader) {
            $this->as($reader);
            $this->send($method, $this->path($path, $file), $body);
            self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404], $path);
        }
        if (str_starts_with($path, '/api')) {
            $reads = \in_array($path, ['/api/v1/files/{id}/content', '/api/v1/files/{id}/download'], true);
            foreach ([$this->ana, $this->cem, $this->byGroup()] as $reader) {
                $this->as($reader);
                $this->send($method, $this->path($path, $file), $body);
                $reads
                    ? self::assertResponseIsSuccessful($path)
                    : self::assertTrue('GET' === $method || \in_array($this->client->getResponse()->getStatusCode(), [403, 404], true), $path);
            }
        }
        self::assertSame($before, $this->stored($file));

        $this->switchSharing(writingTogether: false);
        foreach ([$this->ana, $this->cem] as $reader) {
            $this->as($reader);
            $this->send($method, $this->path($path, $file), $body);
            self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404], $path.' while sharing is off');
        }
        self::assertSame($before, $this->stored($file));
    }

    /** The old routes of the library do not move a file into a project or out of it. */
    public function testReadingAFileAgainDoesNotMoveItIntoAProjectOrOut(): void
    {
        $in = $this->newProjectFile($this->project, 'paint.txt', by: $this->ben);
        $out = $this->newProjectFile($this->project, 'mine.txt', withRow: false, by: $this->ben);
        $this->em->getConnection()->update('BFILES', ['BGROUPKEY' => null], ['BID' => $out->getId()]);
        $this->em->clear();
        $this->as($this->ben);
        $this->send('POST', '/api/v1/files/'.$out->getId().'/re-vectorize', ['groupKey' => $this->project->getGroupKey()]);
        self::assertResponseStatusCodeSame(400);
        $this->send('POST', '/api/v1/files/'.$in->getId().'/re-vectorize', ['groupKey' => 'Elsewhere']);
        $this->send('POST', '/api/v1/files/'.$in->getId().'/index-prompt', ['group_key' => 'Elsewhere']);
        self::assertSame($this->project->getGroupKey(), $this->placeOf((int) $in->getId())[1] ?? null);
        self::assertNull($this->placeOf((int) $out->getId())[1] ?? null);
    }

    public function testAPrivateFileIsSharedByWhoAddedItWithItsAttachments(): void
    {
        $mail = $this->newProjectFile($this->project, 'hello.eml', by: $this->ben, visibility: ProjectFile::VISIBILITY_PRIVATE);
        $attachment = $this->newProjectFile($this->project, 'plan.pdf', by: $this->ben, visibility: ProjectFile::VISIBILITY_PRIVATE);
        $this->em->getConnection()->update('BPROJECTFILES', ['BPARENTFILEID' => $mail->getId()], ['BFILEID' => $attachment->getId()]);
        self::assertSame([], $this->sourcesOf($this->ana));
        self::assertSame(['private'], array_unique(array_column($this->sourcesOf($this->ben), 'visibility')));

        $this->send('POST', $this->url('/sources/'.$mail->getId().'/share'));

        self::assertResponseIsSuccessful();
        self::assertSame('project', $this->answer()['source']['visibility']);
        self::assertCount(2, $this->sourcesOf($this->ana));
        self::assertCount(2, $this->sourcesOf($this->cem));
    }

    /** What the model is told in a chat everybody reads: every account, nothing private. */
    public function testAChatIsToldTheFilesOfEverybodyAndNoPrivateOne(): void
    {
        $anas = (int) $this->newProjectFile($this->project, 'offer.pdf')->getId();
        $bens = (int) $this->newProjectFile($this->project, 'paint.pdf', by: $this->ben)->getId();
        $bensPrivate = (int) $this->newProjectFile($this->project, 'secret.pdf', by: $this->ben, visibility: ProjectFile::VISIBILITY_PRIVATE)->getId();
        $cems = (int) $this->newProjectFile($this->project, 'tiles.pdf', by: $this->cem)->getId();
        $shared = $this->chatOf($this->ben)->shareWithProject(true);
        $private = $this->chatOf($this->ben);
        $this->em->flush();

        self::assertEqualsCanonicalizing([$anas, $bens, $cems], $this->filesFor($shared));
        self::assertEqualsCanonicalizing([$anas, $bens, $bensPrivate, $cems], $this->filesFor($private));

        $this->shareProject($this->project, $this->ana, $this->cem, false);
        self::assertEqualsCanonicalizing([$anas, $bens], $this->filesFor($shared));
    }

    /** §0 #241: gone from the project, still an attachment of the chat that stays. */
    public function testAnAttachmentOfAChatThatStaysIsOpenedFromTheChatOnly(): void
    {
        $chat = $this->chatOf($this->ben)->shareWithProject(true);
        $file = $this->readable($this->newProjectFile($this->project, 'paint.txt', 'web_upload', by: $this->ben));
        $this->said($chat, 'My offer', $this->ben)->addFile($file);
        $this->em->flush();

        $this->shareProject($this->project, $this->ana, $this->ben, false);

        foreach ([$this->ana, $this->cem] as $reader) {
            self::assertSame([], $this->sourcesOf($reader));
            $this->send('GET', '/api/v1/files/'.$file->getId().'/content');
            self::assertResponseIsSuccessful('as '.$reader->getMail());
        }
        self::assertSame([], $this->filesFor($this->chatOf($this->ana)));
        $this->as($this->newPerson('Dora Lang'));
        $this->send('GET', '/api/v1/files/'.$file->getId().'/content');
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        $this->as($this->reload($this->ben));
        $this->send('DELETE', '/api/v1/files/'.$file->getId());
        self::assertResponseIsSuccessful();
        $this->as($this->ana);
        $this->send('GET', '/api/v1/files/'.$file->getId().'/content');
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
    }

    /** What somebody attaches in the chat of somebody else is their own file, as private as the chat. */
    public function testAnAttachmentIsTheFileOfWhoAttachedIt(): void
    {
        $chat = $this->chatOf($this->ben)->shareWithProject(true);
        $private = $this->chatOf($this->cem);
        $intake = static::getContainer()->get(ProjectFileIntake::class);
        foreach ([[$chat, 'shared.txt'], [$private, 'private.txt']] as [$in, $name]) {
            $file = $this->newProjectFile($this->project, $name, 'web_upload', withRow: false, by: $this->cem);
            $this->em->getConnection()->update('BFILES', ['BGROUPKEY' => null], ['BID' => $file->getId()]);
            $this->em->refresh($file);
            self::assertTrue($intake->attached($file, $in, $this->said($in, 'Look', $this->cem)));
        }

        self::assertSame(['shared.txt'], array_column($this->sourcesOf($this->ana), 'name'));
        self::assertSame('Cem Yilmaz', $this->answer()['sources'][0]['addedBy']['name']);
        self::assertEqualsCanonicalizing(['shared.txt', 'private.txt'], array_column($this->sourcesOf($this->cem), 'name'));
    }

    /**
     * @return iterable<string, array{0: \Closure(self): void}>
     */
    public static function waysOut(): iterable
    {
        yield 'leaves' => [static function (self $test): void {
            $test->as($test->ben);
            $test->send('DELETE', $test->url('/members/me'));
            self::assertResponseIsSuccessful();
        }];
        yield 'is removed' => [static fn (self $test) => $test->shareProject($test->project, $test->ana, $test->ben, false)];
        yield 'the project is deleted' => [static function (self $test): void {
            $test->as($test->ana);
            $test->send('DELETE', $test->url('?chats=keep'));
            self::assertResponseIsSuccessful();
        }];
        yield 'the project is deleted with its chats' => [static function (self $test): void {
            $test->as($test->ana);
            $test->send('DELETE', $test->url('?chats=delete'));
            self::assertResponseIsSuccessful();
        }];
        yield 'the account of the owner is deleted' => [static fn (self $test) => static::getContainer()->get(UserDeletionService::class)->deleteUser($test->reload($test->ana))];
    }

    /** @param \Closure(self): void $end */
    #[DataProvider('waysOut')]
    public function testTheFilesOfWhoIsOutStayInTheirLibrary(\Closure $end): void
    {
        $shown = (int) $this->newProjectFile($this->project, 'paint.pdf', by: $this->ben)->getId();
        $private = (int) $this->newProjectFile($this->project, 'secret.pdf', by: $this->ben, visibility: ProjectFile::VISIBILITY_PRIVATE)->getId();
        $noRow = (int) $this->newProjectFile($this->project, 'loose.pdf', withRow: false, by: $this->ben)->getId();

        $end($this);

        foreach ([$shown, $private, $noRow] as $id) {
            self::assertSame([$this->ben->getId(), null], $this->placeOf($id));
            self::assertSame(0, $this->rowsOf($id));
        }
        $this->as($this->reload($this->ben));
        $this->send('GET', '/api/v1/files');
        self::assertEqualsCanonicalizing([$shown, $private, $noRow], array_column($this->answer()['files'], 'id'));
    }

    public function testADeletedAccountTakesItsFilesOutOfTheProject(): void
    {
        $anas = (int) $this->newProjectFile($this->project, 'offer.pdf')->getId();
        $bens = (int) $this->newProjectFile($this->project, 'paint.pdf', by: $this->ben)->getId();

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->reload($this->ben));

        self::assertNull($this->placeOf($bens));
        self::assertSame(0, $this->rowsOf($bens));
        self::assertSame([$anas], array_column($this->sourcesOf($this->ana), 'id'));
    }

    public function testFilesOfMembersAreHiddenWhileSharingIsOffAndBackAfterwards(): void
    {
        $this->newProjectFile($this->project, 'offer.pdf');
        $this->newProjectFile($this->project, 'paint.pdf', by: $this->ben);
        $this->switchSharing(writingTogether: false);
        self::assertSame(['offer.pdf'], array_column($this->sourcesOf($this->ana), 'name'));
        $this->switchSharing();
        self::assertEqualsCanonicalizing(['offer.pdf', 'paint.pdf'], array_column($this->sourcesOf($this->ana), 'name'));
        self::assertCount(2, $this->sourcesOf($this->ben));
    }

    /** Ben's upload is stored, then he is taken out, then its row is to be written. */
    public function testAFileThatArrivesAfterItsPersonLeftStaysOutsideTheProject(): void
    {
        $file = $this->newProjectFile($this->project, 'late.pdf', withRow: false, by: $this->ben);
        $this->em->getConnection()->executeStatement('DELETE FROM BSHARES WHERE BRESOURCEKIND = \'project\' AND BSUBJECTID = ?', [$this->ben->getId()]);
        $project = static::getContainer()->get(ProjectRepository::class)->findByUuid($this->project->getUuid());
        self::assertInstanceOf(Project::class, $project);

        try {
            static::getContainer()->get(ProjectFileRows::class)->record($project, $file, (int) $this->ben->getId());
            self::fail('The file is in the project of others.');
        } catch (ProjectException $e) {
            self::assertSame(404, $e->getCode());
        }
        self::assertTrue($this->em->isOpen());
        self::assertSame([$this->ben->getId(), null], $this->placeOf((int) $file->getId()));
        self::assertSame(0, $this->rowsOf((int) $file->getId()));
    }

    public function testReadNowReadsTheOwnFilesOfAMemberAndEveryOneForTheOwner(): void
    {
        $anas = $this->unread('a.png', $this->ana);
        $bens = $this->unread('b.png', $this->ben);
        $cemsPrivate = $this->unread('c.png', $this->cem, ProjectFile::VISIBILITY_PRIVATE);

        $this->as($this->ben);
        $this->send('POST', $this->url('/sources/read'));
        self::assertResponseStatusCodeSame(202);
        self::assertSame([false, true, false], array_map($this->isQueued(...), [$anas, $bens, $cemsPrivate]));
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTFILES SET BMETA = NULL WHERE BPROJECTID = ?', [$this->project->getId()]);
        $this->em->clear();

        $this->as($this->ana);
        $this->send('POST', $this->url('/sources/read'));
        self::assertSame([true, true, false], array_map($this->isQueued(...), [$anas, $bens, $cemsPrivate]));
        $row = $this->em->getRepository(ProjectFile::class)->findOneBy(['fileId' => $bens]);
        self::assertSame([(int) $this->ana->getId(), (int) $this->ben->getId()], [$row?->getReadFor(), $row?->getAddedBy()], 'Whoever asks pays; the file stays Ben\'s.');
    }

    /** The plan and the ZIP hold the files of everybody, and nobody else's private one. */
    public function testTheExportHoldsTheFilesOfEverybody(): void
    {
        $this->readable($this->newProjectFile($this->project, 'wall offer.txt'));
        $this->readable($this->newProjectFile($this->project, 'wall paint.txt', by: $this->ben));
        $this->readable($this->newProjectFile($this->project, 'wall secret.txt', by: $this->cem, visibility: ProjectFile::VISIBILITY_PRIVATE));
        foreach ([[$this->ana, 2], [$this->ben, 2], [$this->cem, 3]] as [$reader, $count]) {
            $this->as($reader);
            $this->send('GET', $this->url('/search?q=wall'));
            self::assertCount($count, $this->answer()['files'], 'search as '.$reader->getMail());
            $this->send('GET', $this->url('/export/plan'));
            self::assertResponseIsSuccessful();
            self::assertSame($count, array_sum(array_column($this->answer()['groups'], 'files')), (string) $this->client->getResponse()->getContent());
        }
    }

    private function chatOf(User $person): Chat
    {
        $chat = (new Chat())->setUserId((int) $person->getId())->setTitle('Paint')->setProjectId((int) $this->project->getId());
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    /** @return list<int> */
    private function filesFor(Chat $chat): array
    {
        return static::getContainer()->get(ProjectChatReaders::class)->folder($this->project, $chat->isProjectShared() ? ProjectFileViewer::EVERYBODY : $chat->getUserId())?->fileIds() ?? [];
    }

    private function unread(string $name, User $by, string $visibility = ProjectFile::VISIBILITY_PROJECT): int
    {
        $file = $this->newProjectFile($this->project, $name, type: 'png', text: '', by: $by, visibility: $visibility);
        $this->em->getConnection()->update('BFILES', ['BSTATUS' => 'uploaded', 'BVECTORSTATE' => File::VECTOR_STATE_PENDING, 'BFILEMIME' => 'image/png'], ['BID' => $file->getId()]);
        $this->em->clear();

        return (int) $file->getId();
    }

    private function isQueued(int $fileId): bool
    {
        $this->em->clear();

        return null !== $this->em->getRepository(ProjectFile::class)->findOneBy(['fileId' => $fileId])?->getReadQueuedAt();
    }

    private function byGroup(): User
    {
        $person = $this->newPerson('Emil Group');
        $this->shareProject($this->project, $this->ana, $this->newGroup($this->ana, $person));

        return $person;
    }

    private function removed(): User
    {
        $person = $this->newPerson('Finn Gone');
        $this->shareProject($this->project, $this->ana, $person);
        $this->shareProject($this->project, $this->ana, $person, false);

        return $person;
    }

    private function readable(File $file): File
    {
        $path = static::getContainer()->getParameter('kernel.project_dir').'/var/uploads/project-member-'.$file->getId().'.txt';
        file_put_contents($path, 'Two coats of white');
        $this->onDisk[] = $path;
        $file->setFilePath(basename($path));
        $this->em->flush();

        return $file;
    }

    /** @return array<string, mixed>|false */
    private function stored(File $file): array|false
    {
        return $this->em->getConnection()->fetchAssociative('SELECT f.BUSERID, f.BGROUPKEY, f.BSTATUS, f.BVECTORSTATE, f.BSTALE, p.BVISIBILITY, p.BGROUP FROM BFILES f LEFT JOIN BPROJECTFILES p ON p.BFILEID = f.BID WHERE f.BID = ?', [$file->getId()]);
    }

    private function inGroup(File $file, string $group): int
    {
        $this->em->getConnection()->update('BPROJECTFILES', ['BGROUP' => $group], ['BFILEID' => $file->getId()]);

        return (int) $file->getId();
    }

    private function groupOf(int $fileId): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT BGROUP FROM BPROJECTFILES WHERE BFILEID = ?', [$fileId]);
    }

    private function rename(string $from, string $to): void
    {
        $this->send('POST', $this->url('/groups/rename'), ['from' => $from, 'to' => $to]);
    }

    /** @return array{0: int, 1: string|null}|null the account and the folder, null when the file is gone */
    private function placeOf(int $fileId): ?array
    {
        $row = $this->em->getConnection()->fetchNumeric('SELECT BUSERID, BGROUPKEY FROM BFILES WHERE BID = ?', [$fileId]);

        return false === $row ? null : [(int) $row[0], $row[1]];
    }

    private function rowsOf(int $fileId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BPROJECTFILES WHERE BFILEID = ?', [$fileId]);
    }

    /** @return list<array<string, mixed>> */
    private function sourcesOf(User $reader): array
    {
        $this->as($reader);
        $this->send('GET', $this->url('/sources'));
        self::assertResponseIsSuccessful();

        return $this->answer()['sources'];
    }

    private function reload(User $person): User
    {
        $this->em->clear();
        $found = $this->em->find(User::class, $person->getId());
        self::assertInstanceOf(User::class, $found);

        return $found;
    }

    private function path(string $path, File $file): string
    {
        return strtr($path, ['{project}' => $this->url(), '{id}' => (string) $file->getId()]);
    }

    private function url(string $path = ''): string
    {
        return '/api/v1/projects/'.$this->project->getUuid().$path;
    }

    private function as(User $person): void
    {
        $this->client->restart();
        $this->authenticateClient($this->client, $person);
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $url, ?array $body = null): void
    {
        $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function answer(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
