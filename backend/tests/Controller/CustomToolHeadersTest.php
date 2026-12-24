<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The headers of a custom HTTP tool over HTTP (#4074): "Try" answers with an
 * object also for a tool that sends none, because the client's schema refuses
 * a list, and a tool is not saved with `headers` or `query` as a list.
 */
final class CustomToolHeadersTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const SPEC = ['method' => 'POST', 'url' => 'https://tools.example.com/notes', 'body' => ['text' => '{{input.text}}']];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setMail('custom-tool-headers-'.bin2hex(random_bytes(6)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('custom-tool-headers')
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();
        static::getContainer()->get(ConfigRepository::class)
            ->setValue((int) $user->getId(), ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_CUSTOM_HTTP_ENABLED, '1');
        $this->authenticateClient($this->client, $user);
    }

    public function testTryAnswersWithHeadersAsAnObjectForAToolThatSendsNone(): void
    {
        $id = $this->createTool(self::SPEC);

        $this->send('POST', '/api/v1/tools/custom/'.$id.'/try', ['input' => ['text' => 'Call back']]);

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        // A write-class tool is resolved and never sent.
        self::assertStringContainsString('"sent":false', $content);
        self::assertStringContainsString('"headers":{}', $content);
        self::assertStringNotContainsString('"headers":[]', $content);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function lists(): iterable
    {
        yield 'headers' => ['headers', ['X-Tenant: acme']];
        yield 'query' => ['query', ['q=1']];
    }

    #[DataProvider('lists')]
    public function testAListIsRefusedOnCreateAndOnUpdate(string $field, mixed $value): void
    {
        $refusal = sprintf('"%s" must be a map of names to values', $field);

        $this->send('POST', '/api/v1/tools/custom', ['name' => 'crm_note_list', 'sideEffect' => 'write', 'spec' => self::SPEC + [$field => $value]]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame($refusal, $this->json()['error'] ?? null);

        $id = $this->createTool(self::SPEC + [$field => ['name' => 'value']]);
        $this->send('PATCH', '/api/v1/tools/custom/'.$id, ['spec' => self::SPEC + [$field => $value]]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame($refusal, $this->json()['error'] ?? null);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function createTool(array $spec): int
    {
        $this->send('POST', '/api/v1/tools/custom', ['name' => 'crm_note', 'title' => 'CRM note', 'sideEffect' => 'write', 'spec' => $spec]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->json()['tool']['id'] ?? null;
        self::assertIsInt($id);

        return $id;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(string $method, string $path, array $payload): void
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
