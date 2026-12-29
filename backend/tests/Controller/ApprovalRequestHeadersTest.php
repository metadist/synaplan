<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Approval;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The approval of an HTTP tool that sends no headers carries `headers` as a
 * JSON object in every response. As a list it fails the client's schema, and
 * the inbox then shows no approval at all. Asked over HTTP, because the
 * response layer has its own way with an empty object.
 */
final class ApprovalRequestHeadersTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->user = (new User())
            ->setMail('approval-headers-'.bin2hex(random_bytes(6)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('approval-headers')
            ->setUserLevel('PRO');
        $this->user->setCreated(date('YmdHis'));
        $this->user->setEmailVerified(true);
        $this->em->persist($this->user);
        $this->em->flush();
        static::getContainer()->get(ConfigRepository::class)
            ->setValue((int) $this->user->getId(), ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_APPROVALS_ENABLED, '1');
    }

    /** @return iterable<string, array{string, string}> */
    public static function responses(): iterable
    {
        yield 'inbox' => ['GET', '/api/v1/approvals'];
        yield 'one approval' => ['GET', '/api/v1/approvals/{id}'];
        yield 'approved' => ['POST', '/api/v1/approvals/{id}/approve'];
        yield 'rejected' => ['POST', '/api/v1/approvals/{id}/reject'];
    }

    #[DataProvider('responses')]
    public function testARequestWithoutHeadersCarriesAnEmptyObject(string $method, string $path): void
    {
        self::assertStringContainsString(
            '"resolvedRequest":{"method":"POST","url":"https:\/\/tools.example.com\/notes","headers":{},"body":null,"bodyCut":false}',
            $this->responseForStoredHeaders([], $method, $path),
        );
    }

    /**
     * A tool saved over the API with header lines left a list on its
     * approvals. One such approval emptied the whole inbox (#4074).
     */
    #[DataProvider('responses')]
    public function testHeadersStoredAsAListCarryAnObjectOfNamesAndValues(string $method, string $path): void
    {
        self::assertStringContainsString(
            '"resolvedRequest":{"method":"POST","url":"https:\/\/tools.example.com\/notes","headers":{"X-Tenant":"acme"},"body":null,"bodyCut":false}',
            $this->responseForStoredHeaders(['X-Tenant: acme'], $method, $path),
        );
    }

    /**
     * @param array<array-key, string> $headers as the approval stores them
     */
    private function responseForStoredHeaders(array $headers, string $method, string $path): string
    {
        $approval = new Approval((int) $this->user->getId(), 'chat:15', 'custom:crm_note', 'write', time() + 3600);
        $approval->setArgs(['resolvedRequest' => ['method' => 'POST', 'url' => 'https://tools.example.com/notes', 'headers' => $headers, 'body' => null]]);
        $this->em->persist($approval);
        $this->em->flush();
        $this->authenticateClient($this->client, $this->user);

        $this->client->request(
            $method,
            str_replace('{id}', (string) $approval->getId(), $path),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: 'POST' === $method ? '{}' : null,
        );

        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }
}
