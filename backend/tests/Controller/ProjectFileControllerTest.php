<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectFileRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\ProjectsConfig;
use App\Service\Research\UrlContentResult;
use App\Service\Research\UrlContentService;
use App\Service\Usage\StorageQuotaService;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Project files in groups (PJ50, `03` §20.4, §20.5): what the list says
 * about each file, and what a person does with groups. A group a person set
 * is marked `person`, so the sorter leaves it alone.
 */
final class ProjectFileControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testTheListNamesGroupOriginAndAMailWithItsAttachments(): void
    {
        $project = $this->signedInProject();
        $offer = $this->newProjectFile($project, 'offer.pdf');
        $mail = $this->newProjectFile($project, 'Your offer.eml', type: 'eml', text: "From: Anna Vogt <anna@example.com>\nTo: Ben <ben@example.com>\nDate: 2026-11-30 10:12\nSubject: Your offer\n\nSubject: not a header\nHello");
        $this->newProjectFile($project, 'plan.pdf', MailFileIntake::SOURCE, (string) $mail->getId());
        $this->newProjectFile($project, 'photo.jpg', MailFileIntake::SOURCE, (string) $mail->getId(), withRow: false);

        $rows = $this->byName($this->list($project));

        self::assertNull($rows['offer.pdf']['group']);
        self::assertSame('upload', $rows['offer.pdf']['origin']);
        self::assertNull($rows['offer.pdf']['parentId']);
        self::assertSame(2, $rows['Your offer.eml']['attachments']);
        self::assertSame(['from' => 'Anna Vogt <anna@example.com>', 'date' => '2026-11-30 10:12', 'subject' => 'Your offer', 'leftOut' => []], $rows['Your offer.eml']['mail']);
        self::assertSame('mail', $rows['plan.pdf']['origin']);
        self::assertSame($mail->getId(), $rows['plan.pdf']['parentId']);
        self::assertSame('mail', $rows['photo.jpg']['origin'], 'a file without its row still says where it came from');
        self::assertSame($mail->getId(), $rows['photo.jpg']['parentId']);
        self::assertNull($rows['offer.pdf']['mail']);
        foreach (['summary', 'takenAt', 'thumbUrl'] as $field) {
            self::assertArrayHasKey($field, $rows['offer.pdf']);
        }
        self::assertSame($offer->getId(), $rows['offer.pdf']['id']);
    }

    public function testALongListComesInParts(): void
    {
        $project = $this->signedInProject();
        $this->newProjectFiles($project, FolderFileQuery::PART + 1);

        $first = $this->list($project);
        $next = $this->json()['next'];
        self::assertCount(FolderFileQuery::PART, $first);
        $this->send('GET', $project, '/sources?after='.$next);
        $second = $this->json();
        self::assertCount(1, $second['sources']);
        self::assertNull($second['next']);
        self::assertCount(FolderFileQuery::PART + 1, array_unique(array_column([...$first, ...$second['sources']], 'id')));

        foreach (['', '0', '-3', 'x', '5%0A', '99999999999999999999'] as $noPlace) {
            $this->send('GET', $project, '/sources?after='.$noPlace);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), '"'.$noPlace.'"');
        }
        $this->send('GET', $this->newProject($this->newUser()), '/sources?after='.$next);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus(), 'the project of another person');
    }

    public function testAMovedFileIsMarkedPersonAndUndoLeavesItWithoutAGroup(): void
    {
        $project = $this->signedInProject();
        $file = $this->newProjectFile($project, 'offer.pdf');

        $this->send('PATCH', $project, '/sources/'.$file->getId(), ['group' => "  Offers\u{200B} "]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), $this->body());
        self::assertSame('Offers', $this->json()['source']['group']);
        self::assertSame(ProjectFile::BY_PERSON, $this->row($project, $file)->getGroupBy());

        $this->send('PATCH', $project, '/sources/'.$file->getId(), ['group' => null]);
        self::assertNull($this->json()['source']['group']);
        self::assertSame(ProjectFile::BY_PERSON, $this->row($project, $file)->getGroupBy());
    }

    public function testMovingAFileWithoutARowGivesItOne(): void
    {
        $project = $this->signedInProject();
        $mail = $this->newProjectFile($project, 'a.eml', type: 'eml');
        $file = $this->newProjectFile($project, 'plan.pdf', MailFileIntake::SOURCE, (string) $mail->getId(), withRow: false);

        $this->send('PATCH', $project, '/sources/'.$file->getId(), ['group' => 'Plans']);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), $this->body());
        $row = $this->row($project, $file);
        self::assertSame(ProjectFile::ORIGIN_MAIL, $row->getOrigin());
        self::assertSame($mail->getId(), $row->getParentFileId());
    }

    public function testMovingAMailAnswersWithTheCountOfItsAttachments(): void
    {
        $project = $this->signedInProject();
        $mail = $this->newProjectFile($project, 'a.eml', type: 'eml');
        $this->newProjectFile($project, 'plan.pdf', MailFileIntake::SOURCE, (string) $mail->getId());
        $this->newProjectFile($project, 'photo.jpg', MailFileIntake::SOURCE, (string) $mail->getId(), withRow: false);

        $this->send('PATCH', $project, '/sources/'.$mail->getId(), ['group' => 'Mails']);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), $this->body());
        self::assertSame(2, $this->json()['source']['attachments']);
    }

    public function testTheFilesRoutesCannotMoveAFileOutOfTheProject(): void
    {
        $project = $this->signedInProject();
        $file = $this->newProjectFile($project, 'offer.pdf');
        $fileId = (int) $file->getId();

        $this->client->request('PUT', '/api/v1/files/'.$fileId.'/group-key', server: ['CONTENT_TYPE' => 'application/json'], content: '{"groupKey":"elsewhere"}');

        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus(), $this->body());
        $this->em->clear();
        self::assertNotNull(static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), $fileId));
    }

    public function testABadGroupNameIsRefusedAndNothingChanges(): void
    {
        $project = $this->signedInProject();
        $file = $this->newProjectFile($project, 'offer.pdf');

        foreach ([['group' => ''], ['group' => "Two\nlines"], ['group' => str_repeat('x', 65)], ['group' => 5], []] as $body) {
            $this->send('PATCH', $project, '/sources/'.$file->getId(), $body);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), json_encode($body, \JSON_THROW_ON_ERROR));
        }
        self::assertNull($this->row($project, $file)->getGroup());
        self::assertSame(ProjectFile::BY_AI, $this->row($project, $file)->getGroupBy());
    }

    public function testRenamingOntoAnExistingGroupMergesTheTwo(): void
    {
        $project = $this->signedInProject();
        $a = $this->newProjectFile($project, 'a.pdf');
        $b = $this->newProjectFile($project, 'b.pdf');
        $c = $this->newProjectFile($project, 'c.pdf');
        $this->place($project, $a, 'Offers');
        $this->place($project, $b, 'Quotes');
        $this->place($project, $c, 'Photos');

        $this->send('POST', $project, '/groups/rename', ['from' => 'Offers', 'to' => 'Quotes']);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), $this->body());
        self::assertSame(1, $this->json()['moved']);
        $rows = $this->byName($this->list($project));
        self::assertSame(['Quotes', 'Quotes', 'Photos'], [$rows['a.pdf']['group'], $rows['b.pdf']['group'], $rows['c.pdf']['group']]);

        $this->send('POST', $project, '/groups/rename', ['from' => 'Nothing here', 'to' => 'Quotes']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        $this->send('POST', $project, '/groups/rename', ['from' => 'Quotes', 'to' => "A\nB"]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());
    }

    public function testAFileOfAnotherProjectOrAccountIsNeverReached(): void
    {
        $project = $this->signedInProject();
        $mine = $this->newProject($this->ownerOf($project), 'Other of mine');
        $foreign = $this->newProject($this->newUser(), 'Not mine');
        $inOtherProject = $this->newProjectFile($mine, 'other.pdf');
        $foreignFile = $this->newProjectFile($foreign, 'foreign.pdf');
        $this->place($foreign, $foreignFile, 'Secret');

        foreach ([$inOtherProject, $foreignFile] as $file) {
            $this->send('PATCH', $project, '/sources/'.$file->getId(), ['group' => 'Mine now']);
            self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        }
        $this->send('PATCH', $foreign, '/sources/'.$foreignFile->getId(), ['group' => 'Mine now']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        $this->send('POST', $project, '/groups/rename', ['from' => 'Secret', 'to' => 'Mine now']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());

        self::assertSame('Secret', $this->row($foreign, $foreignFile)->getGroup());
        self::assertNull($this->row($mine, $inOtherProject)->getGroup());
    }

    public function testRemovingAFileRemovesItsRow(): void
    {
        $project = $this->signedInProject();
        $file = $this->newProjectFile($project, 'offer.pdf');
        $fileId = (int) $file->getId();

        $this->send('DELETE', $project, '/sources/'.$fileId);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), $this->body());
        $this->em->clear();
        self::assertNull(static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), $fileId));
    }

    public function testATextSourceGetsItsRowWithItsOrigin(): void
    {
        $project = $this->signedInProject();

        $this->send('POST', $project, '/sources', ['type' => 'text', 'title' => 'Measurements', 'text' => 'The niche is 560 x 590 mm']);

        self::assertSame(Response::HTTP_CREATED, $this->httpStatus(), $this->body());
        $source = $this->json()['sources'][0];
        self::assertSame('text', $source['origin']);
        $this->em->clear();
        $row = static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), $source['id']);
        self::assertInstanceOf(ProjectFile::class, $row);
        self::assertSame(ProjectFile::ORIGIN_TEXT, $row->getOrigin());
    }

    /**
     * The page says each of them in the language of the person; the sentence
     * of the server is for whoever reads the API.
     */
    public function testARefusedSourceNamesItsReasonAsACode(): void
    {
        $project = $this->signedInProject();
        $text = ['type' => 'text', 'title' => 'Measurements', 'text' => 'The niche is 560 x 590 mm'];

        $this->send('POST', $project, '/sources', ['text' => str_repeat('a', 500_001)] + $text);
        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, 'text_too_long');

        $this->newProjectFile($project, 'offer.pdf');
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ProjectsConfig::GROUP, ProjectsConfig::MAX_SOURCES, '1');
        $this->send('POST', $project, '/sources', $text);
        $this->assertRefused(Response::HTTP_CONFLICT, 'project_full');
        $this->send('POST', $project, '/sources', ['type' => 'link', 'url' => 'https://example.com/']);
        $this->assertRefused(Response::HTTP_CONFLICT, 'project_full');

        self::assertCount(1, $this->list($project), 'nothing was added');
    }

    public function testAFullStorageIsNotTakenForAFullProject(): void
    {
        $project = $this->signedInProject();
        $quota = $this->createStub(StorageQuotaService::class);
        $quota->method('checkStorageLimit')->willThrowException(new \RuntimeException('Storage limit exceeded. You have 0 B remaining, but the file is 25 B.'));
        static::getContainer()->set(StorageQuotaService::class, $quota);

        $this->send('POST', $project, '/sources', ['type' => 'text', 'title' => 'Measurements', 'text' => 'The niche is 560 x 590 mm']);

        $this->assertRefused(Response::HTTP_CONFLICT, 'storage_full');
    }

    public function testARefusalWithoutAReasonOfItsOwnHasNoCode(): void
    {
        $project = $this->signedInProject();

        $this->send('POST', $project, '/sources', ['type' => 'text', 'title' => '', 'text' => 'x']);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), $this->body());
        self::assertSame(['error'], array_keys($this->json()));
    }

    /**
     * The row of a link that could not be read says why in the language of
     * the person: the words of the reader are English, with status numbers.
     */
    public function testALinkThatCannotBeReadSaysWhyAsACode(): void
    {
        $project = $this->signedInProject();
        $pages = $this->createStub(UrlContentService::class);
        $pages->method('fetchForReading')->willReturn(new UrlContentResult('https://example.com/a', '', '', 'example.com', false, 'HTTP 403', blockedReason: 'bot_blocked'));
        static::getContainer()->set(UrlContentService::class, $pages);

        $this->send('POST', $project, '/sources', ['type' => 'link', 'url' => 'https://example.com/a']);

        $source = $this->json()['sources'][0];
        self::assertSame(['failed', 'page_refused', 'HTTP 403'], [$source['state'], $source['failure'], $source['reason']]);
        self::assertSame('page_refused', $this->list($project)[0]['failure'], 'and still says so after a reload');
    }

    public function testALinkThatNoLongerFitsTheStorageSaysSo(): void
    {
        $project = $this->signedInProject();
        $pages = $this->createStub(UrlContentService::class);
        $pages->method('fetchForReading')->willReturn(new UrlContentResult('https://example.com/a', 'Body', 'Title', 'example.com', true));
        static::getContainer()->set(UrlContentService::class, $pages);
        $quota = $this->createStub(StorageQuotaService::class);
        $quota->method('checkStorageLimit')->willThrowException(new \RuntimeException('Storage limit exceeded. You have 0 B remaining, but the file is 4 B.'));
        static::getContainer()->set(StorageQuotaService::class, $quota);

        $this->send('POST', $project, '/sources', ['type' => 'link', 'url' => 'https://example.com/a']);

        $source = $this->json()['sources'][0];
        self::assertSame(['failed', 'storage_full'], [$source['state'], $source['failure']]);
    }

    private function assertRefused(int $status, string $code): void
    {
        self::assertSame($status, $this->httpStatus(), $this->body());
        self::assertSame($code, $this->json()['code'] ?? null, $this->body());
        self::assertNotSame('', $this->json()['error']);
    }

    private function signedInProject(): Project
    {
        $user = $this->newUser();
        $this->authenticateClient($this->client, $user);

        return $this->newProject($user);
    }

    private function ownerOf(Project $project): User
    {
        $user = $this->em->find(User::class, $project->getUserId());
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function place(Project $project, File $file, string $group): void
    {
        $this->row($project, $file)->placeByPerson($group);
        $this->em->flush();
    }

    private function row(Project $project, File $file): ProjectFile
    {
        $this->em->clear();
        $row = static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), (int) $file->getId());
        self::assertInstanceOf(ProjectFile::class, $row);

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(Project $project): array
    {
        $this->send('GET', $project, '/sources');
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), $this->body());

        return $this->json()['sources'];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function byName(array $rows): array
    {
        return array_column($rows, null, 'name');
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, Project $project, string $rest, ?array $body = null): void
    {
        $this->client->request(
            $method,
            '/api/v1/projects/'.$project->getUuid().$rest,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR),
        );
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    private function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode($this->body(), true);

        return \is_array($decoded) ? $decoded : [];
    }
}
