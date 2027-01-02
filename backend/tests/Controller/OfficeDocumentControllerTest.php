<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\File;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\File\FileFailure;
use App\Service\Office\Wopi\WopiFileUpdate;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * "New document" in the library: a signed-in person gets an empty office file
 * of their own, through the upload with its quota. Without the editor there
 * is nothing to open it with, and the route is absent.
 *
 * The dev container may have the editor's URLs set. Each test sets what it
 * needs for its own kernel boot and puts the values back afterwards.
 */
final class OfficeDocumentControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private const PATH = '/api/v1/files/office-documents';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    /** @var array<string, string|null> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (['OFFICE_PUBLIC_URL', 'OFFICE_WOPI_URL'] as $name) {
            $value = getenv($name);
            $this->before[$name] = \is_string($value) && '' !== $value ? $value : null;
        }
        $this->boot('https://office.example.com', 'http://backend');
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            $this->env($name, $value);
        }
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testItNeedsALogin(): void
    {
        $this->post(['kind' => 'docx', 'name' => 'Offer']);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode(), $this->body());
    }

    #[TestWith(['docx'])]
    #[TestWith(['xlsx'])]
    #[TestWith(['pptx'])]
    public function testASignedInPersonGetsAnEmptyDocumentInTheirFolder(string $kind): void
    {
        $user = $this->signedIn();

        $answer = $this->post(['kind' => $kind, 'name' => ' Offer / kitchen ', 'group_key' => 'Contracts']);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), $this->body());
        self::assertSame(['Offer kitchen.'.$kind, $kind], [$answer['filename'], $answer['file_type']]);
        self::assertGreaterThan(0, $answer['file_size']);

        $file = $this->em->getRepository(File::class)->find($answer['id']);
        self::assertInstanceOf(File::class, $file);
        self::assertSame(
            [$user->getId(), 'Contracts', 'web_upload', 'extracted', File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT],
            [$file->getUserId(), $file->getGroupKey(), $file->getSource(), $file->getStatus(), $file->getVectorState(), $file->getFailure()],
        );
        self::assertSame($answer['file_size'], $file->getFileSize());
    }

    /**
     * "Make searchable" on a document nothing is written in: no reader is
     * asked, and the file keeps the state that makes its first text searchable.
     * A read that found nothing turned it into a file that could not be read.
     */
    #[TestWith(['describe'])]
    #[TestWith(['re-vectorize'])]
    #[TestWith(['index-prompt'])]
    public function testAnEmptyDocumentIsNotReadAgainAndStillWaitsForItsFirstText(string $action): void
    {
        $this->signedIn();
        $id = $this->post(['kind' => 'docx', 'name' => 'Offer'])['id'];

        $this->client->request('POST', '/api/v1/files/'.$id.'/'.$action, server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), $this->body());
        self::assertSame(FileFailure::EMPTY_DOCUMENT, json_decode($this->body(), true)['code'] ?? null, $this->body());
        $this->em->clear();
        $file = $this->em->getRepository(File::class)->find($id);
        self::assertInstanceOf(File::class, $file);
        self::assertSame(
            ['extracted', File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT],
            [$file->getStatus(), $file->getVectorState(), $file->getFailure()],
        );
        self::assertTrue(WopiFileUpdate::isSearchable($file), 'The first text saved in the editor is searchable.');
    }

    public function testAFullStorageIsSaidWithItsCode(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, PlanLimitEnforcement::CONFIG_GROUP, PlanLimitEnforcement::KEY_WITHOUT_BILLING, 'true');
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'RATELIMITS_PRO', 'STORAGE_GB', '0');
        $this->signedIn();

        $answer = $this->post(['kind' => 'docx', 'name' => 'Offer']);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), $this->body());
        self::assertSame('storage_full', $answer['code'] ?? null, $this->body());
    }

    /** @param array<string, mixed>|string $body */
    #[TestWith([['kind' => 'pdf', 'name' => 'Offer']])]
    #[TestWith([['kind' => 'docx', 'name' => '...']])]
    #[TestWith([['kind' => 'docx', 'name' => 7]])]
    #[TestWith([['kind' => 'docx']])]
    #[TestWith([['kind' => 'docx', 'name' => 'Offer', 'group_key' => ['Contracts']]])]
    #[TestWith([['kind' => 'docx', 'name' => 'Offer', 'group_key' => 'project:0b6f3f0e-52a1-4c06-9d1f-3f1f0c6a9e11']])]
    #[TestWith(['not json'])]
    #[TestWith([''])]
    public function testWhatCannotBecomeADocumentIsABadRequest(array|string $body): void
    {
        $this->signedIn();

        $answer = $this->post($body);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), $this->body());
        self::assertIsString($answer['error'] ?? null);
    }

    public function testWithoutTheEditorItIsAbsent(): void
    {
        $this->boot(null, null);
        $this->signedIn();

        $this->post(['kind' => 'docx', 'name' => 'Offer']);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), $this->body());
    }

    private function boot(?string $publicUrl, ?string $wopiUrl): void
    {
        self::ensureKernelShutdown();
        $this->env('OFFICE_PUBLIC_URL', $publicUrl);
        $this->env('OFFICE_WOPI_URL', $wopiUrl);
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    private function signedIn(): User
    {
        $user = $this->newUser('new-document');
        $user->setUserLevel('PRO');
        $this->em->flush();
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /**
     * @param array<string, mixed>|string $body
     *
     * @return array<string, mixed>
     */
    private function post(array|string $body): array
    {
        $this->client->request(
            'POST',
            self::PATH,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR),
        );
        $answer = json_decode($this->body(), true);

        return \is_array($answer) ? $answer : [];
    }

    private function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    private function env(string $name, ?string $value): void
    {
        if (null === $value) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
