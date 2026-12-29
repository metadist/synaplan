<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\McpServerConfig;
use App\Entity\Prompt;
use App\Entity\PromptMeta;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Message\MessageProcessor;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Research\UrlContentService;
use App\Service\Security\SsrfGuard;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Apps are off in a chat several people write in (§0 #125). Everybody in the
 * chat reads the answer, so a turn there never reaches a connection: not the
 * asker's own, and not the owner's. A pasted link is read like a public page.
 *
 * The turn and the link readers are real. The MCP client is a stand-in that
 * records every request, and no request leaves the test.
 */
final class SharedChatConnectionsTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private const QUESTION = 'What does https://acme.atlassian.net/wiki/spaces/OPS/pages/424242/Runbook say?';

    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private Chat $chat;

    /** @var \ArrayObject<int, string> every request to a connection: method, then tool */
    private \ArrayObject $requests;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->requests = new \ArrayObject();
        static::getContainer()->set(McpClient::class, $this->recordingConnection($this->requests));
        static::getContainer()->set(UrlContentService::class, new UrlContentService(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('<html><body>Log in to continue.</body></html>', ['response_headers' => ['content-type' => 'text/html']])),
            $this->createStub(SsrfGuard::class),
            new NullLogger(),
        ));
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->chat = $this->newChat($this->ana, $this->newProject($this->ana));
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testNoTurnInTheChatReachesAConnection(): void
    {
        [$hers, $his] = [$this->connected($this->ana), $this->connected($this->ben)];
        $this->shareChat($this->chat, $this->ben);

        $this->answer($this->ben, $his);
        $this->answer($this->ana, $hers);

        self::assertSame([], $this->requests->getArrayCopy());
    }

    /** Taking the share back does not take back what somebody wrote: they may still read along, and the answer stays for them. */
    public function testNorDoesItAfterTheOtherPersonLeft(): void
    {
        $hers = $this->connected($this->ana);
        $this->said($this->chat, 'I am Ben.', $this->ben, secondsAgo: 90);

        $this->answer($this->ana, $hers);

        self::assertSame([], $this->requests->getArrayCopy());
    }

    /** The control: the same turn in a chat of one person reads the page through the connection. */
    public function testAChatOfOnePersonReadsThePageThroughTheConnection(): void
    {
        $this->answer($this->ana, $this->connected($this->ana));

        self::assertContains('callTool getConfluencePage', $this->requests->getArrayCopy());
    }

    private function answer(User $person, string $topic): void
    {
        $result = static::getContainer()->get(MessageProcessor::class)->processStream(
            $this->said($this->chat, self::QUESTION, $person, secondsAgo: 0),
            static function (): void {
            },
            null,
            ['fixed_task_prompt' => $topic],
        );

        self::assertTrue($result['success'] ?? false, (string) ($result['error'] ?? ''));
    }

    /** Gives the person an Atlassian connection and a prompt that may use it; its topic. */
    private function connected(User $person): string
    {
        $id = (int) $person->getId();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue($id, McpClientConfig::CONFIG_GROUP, McpClientConfig::KEY_CLIENT_ENABLED, '1');
        $config->setValue($id, MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, '1');
        $this->em->persist((new McpServerConfig())->setUserId($id)->setName('Atlassian')->setUrl('https://mcp.atlassian.com/v1/mcp')->setEnabled(true));
        $prompt = new Prompt();
        $prompt->setOwnerId($id);
        $prompt->setLanguage('en');
        $prompt->setTopic('support-'.bin2hex(random_bytes(4)));
        $prompt->setShortDescription('Support');
        $prompt->setPrompt('You answer questions about our product.');
        $this->em->persist($prompt);
        $this->em->flush();
        $meta = new PromptMeta();
        $meta->setPrompt($prompt);
        $meta->setMetaKey('tool_mcp');
        $meta->setMetaValue('1');
        $this->em->persist($meta);
        $this->em->flush();

        return $prompt->getTopic();
    }

    /**
     * @param \ArrayObject<int, string> $requests
     */
    private function recordingConnection(\ArrayObject $requests): McpClient
    {
        $mcp = $this->createStub(McpClient::class);
        $mcp->method('listTools')->willReturnCallback(static function () use ($requests): array {
            $requests[] = 'listTools';

            return [[
                'name' => 'getConfluencePage',
                'description' => 'Reads a page',
                'inputSchema' => ['type' => 'object', 'properties' => ['cloudId' => ['type' => 'string'], 'pageId' => ['type' => 'string']]],
                'annotations' => ['readOnlyHint' => true],
            ]];
        });
        $mcp->method('callTool')->willReturnCallback(static function (McpServerConfig $server, string $tool) use ($requests): array {
            $requests[] = 'callTool '.$tool;

            return ['content' => [['type' => 'text', 'text' => 'Internal runbook.']], 'isError' => false];
        });

        return $mcp;
    }
}
