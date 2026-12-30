<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\McpServerConfig;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Mcp\McpClientConfig;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\RunnerRegistry;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\RAG\VectorSearchService;
use App\Service\RAG\VectorStorage\DTO\RagScope;
use App\Service\Realtime\SseWriter;
use App\Service\Runtime\RuntimeProfile;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An answer that is planned in several steps. The rules for a chat several
 * people write in are the same there: nobody's own library is searched, and
 * nobody's connected systems are named to the model.
 *
 * Everything from the request to the steps is real. The model only records:
 * whatever it is asked to sort or to plan, it answers with the plan of the
 * test.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatPlanTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    /** Looks something up, then writes with it. */
    private const LIBRARY_FIRST = [
        ['id' => 'n1', 'capability' => 'rag_query', 'inputs' => ['text' => '$message.text']],
        ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
    ];

    /** Speaks about the platform, then sums it up. */
    private const ABOUT_THE_PLATFORM = [
        ['id' => 'n1', 'capability' => 'chat', 'inputs' => ['text' => '$message.text'], 'params' => ['topic_id' => 'synaplan']],
        ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
    ];

    /** What somebody calls a system they connected. */
    private const HER_SYSTEM = 'Zqprivate Clinic';

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;

    /** @var list<array<string, mixed>> the steps of the next plan */
    private array $steps = self::LIBRARY_FIRST;

    /** @var list<string> everything the steps told the model, one text for each call */
    private array $told = [];

    /** @var list<array{person: int, folder: string|null, scopes: list<array{int, string|null}>|null}> */
    private array $searches = [];

    /** What happens while the first step is being worked on. */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set(AiFacade::class, $this->planningModel());
        static::getContainer()->set(VectorSearchService::class, $this->recordingSearch());
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, ChatLoopConfig::GROUP, ChatLoopConfig::ENABLED, '0');
        $config->setValue(0, MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_ROUTING_ENABLED, '1');
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->newProjectFile($this->kitchen, 'offer-2027.txt');
        $this->chat = $this->newChat($this->ana, $this->kitchen);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** The control: in a chat of one person this plan searches their own library. */
    public function testAPlanInAChatOfOnePersonSearchesTheirLibrary(): void
    {
        $this->ask($this->ana, 'What does my contract say about the notice period?', $this->newChat($this->ana));

        self::assertSame([['person' => $this->ana->getId(), 'folder' => null, 'scopes' => null]], $this->searches);
    }

    /** The folder lies in the account of the owner, so it has to be named with its owner to be found. */
    public function testAPlanSearchesTheFolderOfTheProjectForEverybody(): void
    {
        $this->shareChat($this->chat, $this->ben);

        $this->ask($this->ben, 'What does the offer say about the floor?');
        $this->ask($this->ana, 'What does the offer say about the lamp?');

        self::assertCount(2, $this->searches);
        foreach ($this->searches as $search) {
            self::assertSame([[$this->ana->getId(), $this->kitchen->getGroupKey()]], $search['scopes']);
        }
    }

    /**
     * Ben wrote in the chat, so it counts for good, and he may still read it.
     * Outside a project there is no folder that belongs to all of them.
     */
    public function testAPlanSearchesNobodysOwnLibraryAfterTheChatLeftItsProject(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'I am Ben.', $this->ben);
        $this->chat->setProjectId(null);
        $this->entityManager()->flush();
        self::assertSame('use', $this->levelOf($this->chat, $this->ben), 'he still reads what is answered there');

        $this->ask($this->ana, 'What does my contract say about the notice period?');

        self::assertSame([], $this->searches, 'her whole library is not for the others in this chat');
    }

    /** An assistant that also searches the files of the person who asks. */
    public function testAnAssistantDoesNotBringTheLibraryOfTheAskerAlong(): void
    {
        $question = $this->said($this->chat, 'What does the offer say about the floor?', $this->ben);
        $assistant = RuntimeProfile::fromArray([
            'agentId' => 7,
            'ragScopes' => [['ownerId' => (int) $this->ana->getId(), 'groupKey' => 'building-rules']],
            'includeUserFiles' => true,
        ]);

        $step = static::getContainer()->get(RunnerRegistry::class)->get(Capability::RagQuery);
        self::assertNotNull($step);
        $step->run(new TaskNode('n1', Capability::RagQuery, [], ['text' => $question->getText()]), new NodeContext(
            $question,
            [],
            (int) $this->ben->getId(),
            ['language' => 'en'],
            static::getContainer()->get(SharedChats::class)->turnOptions($question) + ['runtime_profile' => $assistant],
        ));

        self::assertSame([[[$this->ana->getId(), 'building-rules']]], array_column($this->searches, 'scopes'), 'only the folders of the assistant');
    }

    /** Which systems somebody has connected is theirs, and the answer is for everybody. */
    public function testAPlanDoesNotNameTheSystemsOfTheAsker(): void
    {
        $this->steps = self::ABOUT_THE_PLATFORM;
        $this->connect($this->ana);

        $this->ask($this->ana, 'What can you do here?', $this->newChat($this->ana));
        self::assertStringContainsString(self::HER_SYSTEM, implode("\n", $this->told), 'alone she is told what she connected');
        $this->told = [];
        $this->shareChat($this->chat, $this->ben);
        $this->ask($this->ana, 'What can you do here?');

        self::assertNotSame([], $this->told);
        self::assertStringNotContainsString(self::HER_SYSTEM, implode("\n", $this->told));
    }

    /** The control: both steps ask the model while its person may write. */
    public function testAPlanRunsAllItsSteps(): void
    {
        $this->shareChat($this->chat, $this->ben);

        $this->ask($this->ben, 'What does the offer say about the floor?');

        self::assertCount(2, $this->told);
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function whatTheOwnerDoesMeanwhile(): iterable
    {
        yield 'removes him' => [null];
        yield 'lowers him to can use' => ['use'];
        yield 'lowers him to can view' => ['read'];
    }

    /** "An answer that is still being worked on ends with its current step." */
    #[DataProvider('whatTheOwnerDoesMeanwhile')]
    public function testAPlanEndsWithTheStepDuringWhichItsPersonLostTheRight(?string $level): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->meanwhile = fn () => $this->shareChat($this->chat, $this->ben, $level);

        $this->stream($this->ben, 'What does the offer say about the floor?');

        self::assertSame($level, $this->levelOf($this->chat, $this->ben));
        self::assertCount(1, $this->told, 'the second step is not begun for somebody who no longer writes here');
    }

    private function connect(User $person): void
    {
        $id = (int) $person->getId();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue($id, McpClientConfig::CONFIG_GROUP, McpClientConfig::KEY_CLIENT_ENABLED, '1');
        $config->setValue($id, MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, '1');
        $this->entityManager()->persist((new McpServerConfig())->setUserId($id)->setName(self::HER_SYSTEM)->setUrl('https://mcp.example.com/v1')->setEnabled(true));
        $this->entityManager()->flush();
    }

    private function ask(User $person, string $text, ?Chat $chat = null): void
    {
        $frames = $this->stream($person, $text, $chat);
        self::assertContains('complete', array_column(self::events($frames), 'status'), $frames);
    }

    private function stream(User $person, string $text, ?Chat $chat = null): string
    {
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'en'),
            chatId: (string) ($chat ?? $this->chat)->getId(),
            trackId: (string) random_int(100_000_000_000, 999_999_999_999),
            input: new StreamUserInput($text, asksAi: true),
            options: new StreamTurnOptions(),
        );
        ob_start();
        try {
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true));
        } finally {
            $frames = (string) ob_get_clean();
        }

        return $frames;
    }

    private function planningModel(): AiFacade
    {
        $answer = ['provider' => 'test', 'model' => 'test-model', 'usage' => []];
        $model = $this->createStub(AiFacade::class);
        $model->method('chat')->willReturnCallback(fn (): array => [
            'content' => (string) json_encode(['version' => 1, 'language' => 'en', 'reply_node' => 'n2', 'tasks' => $this->steps]),
        ] + $answer);
        $model->method('chatStream')->willReturnCallback(function (array|string $messages, callable $stream) use ($answer): array {
            $this->told[] = (string) json_encode($messages, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            $stream('Three metres.');
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            $meanwhile?->__invoke();

            return $answer + ['content' => 'Three metres.'];
        });

        return $model;
    }

    private function recordingSearch(): VectorSearchService
    {
        $record = function (int $person, ?string $folder, ?array $scopes): array {
            $this->searches[] = [
                'person' => $person,
                'folder' => $folder,
                'scopes' => null === $scopes ? null : array_map(static fn (RagScope $scope): array => [$scope->ownerId, $scope->groupKey], array_values($scopes)),
            ];

            return [];
        };
        $search = $this->createStub(VectorSearchService::class);
        $search->method('semanticSearch')->willReturnCallback(static fn (string $query, int $userId, ?string $groupKey = null, int $limit = 10, float $minScore = 0.3, ?array $explicitScopes = null): array => $record($userId, $groupKey, $explicitScopes));
        $search->method('semanticSearchByVector')->willReturnCallback(static fn (int $userId, array $vector, ?string $groupKey = null, int $limit = 10, float $minScore = 0.3, ?string $queryText = null, ?array $explicitScopes = null): array => $record($userId, $groupKey, $explicitScopes));

        return $search;
    }
}
