<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Service\File\FileListService;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\ProjectException;
use App\Service\RAG\RagScopeResolver;
use App\Service\RAG\VectorSearchService;
use App\Service\RAG\VectorStorage\DTO\RagScope;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\Research\Run\Stage\ResearchFilePage;
use App\Service\Tool\Execution\FileIngestExecutor;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolExecution;
use App\Service\Tool\ToolSource;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use App\Tests\Unit\Service\Tool\Execution\ToolExecutionExamples;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The indexed text of the files in a shared project: who searches and opens
 * it, and that it goes where its file goes. Ana owns the project, Ben and
 * Cem are in it, Dora is not.
 */
final class SharedProjectKnowledgeTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;
    use ToolExecutionExamples;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private User $cem;
    private User $dora;
    private Project $project;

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
        $this->dora = $this->newPerson('Dora Gast');
        $this->project = $this->newProject($this->ana);
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $this->cem);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testACitedPassageOpensForWhoSeesTheFileAndForNobodyElse(): void
    {
        $shown = $this->indexed($this->newProjectFile($this->project, 'paint.txt', text: 'Two coats', by: $this->ben));
        $private = $this->indexed($this->newProjectFile($this->project, 'secret.txt', text: 'My wage', by: $this->ben, visibility: ProjectFile::VISIBILITY_PRIVATE));

        foreach ([[$this->ana, true, false], [$this->ben, true, true], [$this->cem, true, false], [$this->dora, false, false]] as [$reader, $opensShown, $opensPrivate]) {
            self::assertSame([$opensShown, $opensPrivate], [$this->opens($reader, $shown), $this->opens($reader, $private)], $reader->getMail());
        }

        $this->shareProject($this->project, $this->ana, $this->cem, false);
        self::assertFalse($this->opens($this->cem, $shown), 'Whoever is out reads nothing any more.');
        $this->switchSharing(false);
        self::assertFalse($this->opens($this->ana, $shown), 'Without sharing the files of members are hidden.');
        self::assertTrue($this->opens($this->ben, $shown));
    }

    /** Ben passes his chat on. That shows his own files, and not what Cem put into the project. */
    public function testAPassageOfSomebodyElseStaysInTheProjectWhenTheChatIsPassedOn(): void
    {
        $bens = $this->indexed($this->newProjectFile($this->project, 'paint.txt', text: 'Two coats', by: $this->ben));
        $cems = $this->indexed($this->newProjectFile($this->project, 'tiles.txt', text: 'Grey tiles', by: $this->cem));
        $chat = (new Chat())->setUserId((int) $this->ben->getId())->setTitle('Paint')->setProjectId((int) $this->project->getId())->shareWithProject(true);
        $chat->setIsPublic(true);
        $chat->generateShareToken();
        $token = (string) $chat->getShareToken();
        $this->em->persist($chat);
        $this->em->flush();
        $chunks = array_map(static fn (string $indexed): string => explode('/', $indexed)[1], [$bens, $cems]);
        $this->said($chat, 'Both', $this->ben)->setMeta('rag_sources', (string) json_encode(array_map(static fn (string $chunk): array => ['chunkId' => $chunk], $chunks)));
        $this->em->flush();
        $this->shareChat($chat, $this->dora);

        foreach ([[$this->ana, [200, 200]], [$this->ben, [200, 200]], [$this->dora, [200, 404]]] as [$reader, $expected]) {
            $this->as($reader);
            self::assertSame($expected, $this->statuses('/api/v1/chats/'.$chat->getId().'/rag/chunks/', $chunks), $reader->getMail());
        }
        $this->client->restart();
        self::assertSame([200, 404], $this->statuses("/api/v1/chats/shared/$token/rag/chunks/", $chunks));
    }

    public function testASearchInTheFolderCoversTheFilesOfEverybodyAndNoPrivateOne(): void
    {
        $anas = (int) $this->newProjectFile($this->project, 'offer.txt')->getId();
        $bens = (int) $this->newProjectFile($this->project, 'paint.txt', by: $this->ben)->getId();
        $this->newProjectFile($this->project, 'secret.txt', by: $this->ben, visibility: ProjectFile::VISIBILITY_PRIVATE);

        $scopes = $this->get(RagScopeResolver::class);
        self::assertSame([[$bens, (int) $this->ben->getId()], [$anas, (int) $this->ana->getId()]], array_map(
            static fn (RagScope $scope): array => [...$scope->fileIds, $scope->ownerId],
            $scopes->resolve((int) $this->cem->getId(), $this->project->getGroupKey()),
        ));
        // A stranger who names the folder searches a folder of that name in their own account.
        self::assertSame([[(int) $this->dora->getId(), $this->project->getGroupKey()]], array_map(
            static fn (RagScope $scope): array => [$scope->ownerId, $scope->groupKey],
            $scopes->resolve((int) $this->dora->getId(), $this->project->getGroupKey()),
        ));
    }

    /** The vector store was out of reach while the file left: the list must not put it back. */
    public function testAFileThatLeftStaysOutAlthoughItsTextStillNamesTheProject(): void
    {
        $file = $this->newProjectFile($this->project, 'paint.txt', by: $this->ben);
        $this->indexed($file);
        $this->em->getConnection()->delete('BPROJECTFILES', ['BFILEID' => $file->getId()]);
        $this->em->getConnection()->update('BFILES', ['BGROUPKEY' => null], ['BID' => $file->getId()]);
        $this->em->clear();

        $row = $this->get(FileListService::class)->buildListing((int) $this->ben->getId(), null, 0, 20, [])['files'][0];

        self::assertNull($row['group_key']);
        self::assertNull($this->folderOf($file));
        self::assertSame('DEFAULT', $this->em->getConnection()->fetchOne('SELECT BGROUPKEY FROM BRAG WHERE BMID = ?', [$file->getId()]));
    }

    public function testATextFromAToolIsAPrivateSourceOfTheProject(): void
    {
        $done = $this->ingest($this->ben);
        self::assertFalse($done->isError, $done->text);
        $fileId = (int) $done->details['payload']['file_id'];

        self::assertSame(['private'], array_column($this->sourcesOf($this->ben), 'visibility'));
        self::assertSame([], $this->sourcesOf($this->ana));
        $this->as($this->ben);
        $this->client->request('POST', $this->url("/sources/$fileId/share"));
        self::assertResponseIsSuccessful();
        self::assertSame([$fileId], array_column($this->sourcesOf($this->ana), 'id'));
    }

    public function testAToolFilesNothingInTheProjectOfSomebodyElse(): void
    {
        $refused = $this->ingest($this->dora);

        self::assertTrue($refused->isError);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BFILES WHERE BUSERID = ?', [$this->dora->getId()]));
    }

    public function testAFileWithoutARowIsShownAsPrivateAndCanBeShared(): void
    {
        $fileId = (int) $this->newProjectFile($this->project, 'loose.txt', withRow: false)->getId();
        self::assertSame(['private'], array_column($this->sourcesOf($this->ana), 'visibility'));
        self::assertSame([], $this->sourcesOf($this->ben));

        $this->as($this->ana);
        $this->client->request('POST', $this->url("/sources/$fileId/share"));
        self::assertResponseIsSuccessful();
        self::assertSame([$fileId], array_column($this->sourcesOf($this->ben), 'id'));
    }

    /** Ben leaves while his mail is unpacked: its attachments leave with it. */
    public function testWhatArrivesTooLateLeavesWithEverythingThatCameWithIt(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben, false);
        $mail = $this->newProjectFile($this->project, 'offer.eml', withRow: false, by: $this->ben);
        $attachment = $this->newProjectFile($this->project, 'plan.pdf', source: 'mail', sourceId: (string) $mail->getId(), withRow: false, by: $this->ben);
        $cems = $this->newProjectFile($this->project, 'tiles.pdf', by: $this->cem);

        try {
            $this->get(ProjectFileRows::class)->record($this->project, $mail, (int) $this->ben->getId());
            self::fail('Ben is not in the project any more.');
        } catch (ProjectException $e) {
            self::assertSame(404, $e->getCode());
        }

        self::assertSame([null, null, $this->project->getGroupKey()], array_map($this->folderOf(...), [$mail, $attachment, $cems]));
    }

    /** Switching sharing off throws nobody out, so nothing leaves that lies there already. */
    public function testWhatArrivesWhileSharingIsOffTakesNothingElseAlong(): void
    {
        $lies = $this->newProjectFile($this->project, 'paint.txt', by: $this->ben);
        $late = $this->newProjectFile($this->project, 'late.txt', withRow: false, by: $this->ben);
        $this->switchSharing(false);

        try {
            $this->get(ProjectFileRows::class)->record($this->project, $late, (int) $this->ben->getId());
            self::fail('Nobody but Ana is in the project now.');
        } catch (ProjectException) {
        }

        self::assertSame([$this->project->getGroupKey(), null], array_map($this->folderOf(...), [$lies, $late]));
    }

    private function ingest(User $by): ToolExecution
    {
        return $this->get(FileIngestExecutor::class)->execute(
            $this->descriptor(ToolSource::Plugin, 'file_ingest'),
            $this->invocation(ToolChannel::MCP_SERVER, 'file_ingest', ['name' => 'Paint', 'content' => 'Two coats of white', 'group_key' => $this->project->getGroupKey()], $by),
        );
    }

    /** @return string the chunk */
    private function indexed(File $file): string
    {
        $chunk = $this->get(VectorStorageFacade::class)->storeChunk(new VectorChunk(
            $file->getUserId(), (int) $file->getId(), $this->project->getGroupKey(), 0, 0, 1, 2, 'Two coats of white', array_fill(0, 1024, 0.1),
        ));
        self::assertNotSame('', $chunk);

        return $file->getId().'/'.$chunk;
    }

    private function opens(User $reader, string $indexed): bool
    {
        [$fileId, $chunk] = explode('/', $indexed);
        $passage = null !== $this->get(VectorSearchService::class)->passage((int) $reader->getId(), $chunk);
        self::assertSame($passage, !$this->get(ResearchFilePage::class)->open((int) $reader->getId(), (int) $fileId)->blocked);

        return $passage;
    }

    /**
     * @param list<string> $chunks
     *
     * @return list<int>
     */
    private function statuses(string $path, array $chunks): array
    {
        return array_map(function (string $chunk) use ($path): int {
            $this->client->request('GET', $path.$chunk);

            return $this->client->getResponse()->getStatusCode();
        }, $chunks);
    }

    private function folderOf(File $file): ?string
    {
        return $this->em->getConnection()->fetchOne('SELECT BGROUPKEY FROM BFILES WHERE BID = ?', [$file->getId()]);
    }

    /** @return list<array<string, mixed>> */
    private function sourcesOf(User $reader): array
    {
        $this->as($reader);
        $this->client->request('GET', $this->url('/sources'));
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['sources'];
    }

    private function as(User $person): void
    {
        $this->client->restart();
        $this->authenticateClient($this->client, $person);
    }

    private function url(string $path): string
    {
        return '/api/v1/projects/'.$this->project->getUuid().$path;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function get(string $class): object
    {
        return static::getContainer()->get($class);
    }
}
