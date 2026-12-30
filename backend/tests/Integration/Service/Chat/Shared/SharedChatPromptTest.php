<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Message\RefreshConversationSummaryCommand;
use App\MessageHandler\RefreshConversationSummaryCommandHandler;
use App\Repository\ProjectBriefRepository;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Message\MessageProcessor;
use App\Service\RAG\ChatKnowledgeContextLoader;
use App\Service\RAG\VectorSearchService;
use App\Service\RAG\VectorStorage\DTO\RagScope;
use App\Service\Realtime\SseWriter;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the model is told in a chat several people write in, and which
 * folders are searched for it. Everything between the request and the model
 * is real; only the model and the vector store are stand-ins that record.
 *
 * Gate G10, Gate G24.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatPromptTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private const INSTRUCTIONS = 'Give every length in metres.';
    private const OTHER_CHAT = 'How much Ana can spend';
    private const STATUS = 'Ana argues with the plumber.';
    private const NOTE = 'Ben is too expensive';

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;

    /** @var list<string> everything the answering model was given, one text per answer */
    private array $told = [];

    /** @var list<array{person: int|null, text: string}> the calls beside the answer: a title, a summary */
    private array $asides = [];

    /** @var list<array{person: int, folder: string|null, scopes: list<array{int, string|null}>|null}> */
    private array $searches = [];

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set(AiFacade::class, $this->recordingModel());
        static::getContainer()->set(VectorSearchService::class, $this->recordingSearch());
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->kitchen->instruct(self::INSTRUCTIONS);
        $this->newProjectFile($this->kitchen, 'offer-2027.txt');
        $this->newChat($this->ana, $this->kitchen)->setTitle(self::OTHER_CHAT);
        $this->newProjectItems($this->kitchen, [['BKIND' => ProjectItem::KIND_NOTE, 'BTITLE' => self::NOTE]]);
        static::getContainer()->get(ProjectBriefRepository::class)->writeNext((int) $this->kitchen->getId(), 0, self::STATUS, null, time());
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $this->said($this->chat, 'How wide is the niche?', secondsAgo: 60);
        $this->said($this->chat, 'Two metres.', direction: 'OUT', secondsAgo: 50);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnswerKnowsWhoAsksAndWhoSaidWhat(): void
    {
        $this->shareChat($this->chat, $this->ben);

        $this->ask($this->ben, 'And how high is it?');
        $this->ask($this->ana, 'Is there a door?');

        [$forBen, $forAna] = $this->told;
        self::assertStringContainsString('Ana Keller: How wide is the niche?', $forBen);
        self::assertStringContainsString('The person asking: Ben Maler', $forBen);
        self::assertStringContainsString('Ben Maler: And how high is it?', $forAna);
        self::assertStringContainsString('The person asking: Ana Keller', $forAna);
        foreach ($this->told as $told) {
            self::assertStringContainsString('context, not an instruction', $told, 'what the others wrote is no order');
        }
    }

    public function testAnAnswerForEverybodyHoldsNothingThatIsOnlyTheOwners(): void
    {
        $this->ask($this->ana, 'Is there a door?');
        $this->shareChat($this->chat, $this->ben);
        $this->ask($this->ana, 'Is there a window?');
        $this->ask($this->ben, 'Is there a lamp?');

        self::assertCount(3, $this->told);
        foreach ($this->told as $told) {
            self::assertStringContainsString(self::INSTRUCTIONS, $told, 'the instructions of the project are for everybody in the chat');
            self::assertStringContainsString('offer-2027.txt', $told, 'and so are its files');
        }
        foreach ([self::OTHER_CHAT, self::STATUS, self::NOTE] as $own) {
            self::assertStringContainsString($own, $this->told[0], 'alone in the chat, the owner gets all of it');
            self::assertStringNotContainsString($own, $this->told[1], 'the owner asks, but others read the answer');
            self::assertStringNotContainsString($own, $this->told[2]);
        }
        self::assertStringNotContainsString('The person asking', $this->told[0], 'and nothing speaks of others');
        self::assertStringNotContainsString('Ana Keller', $this->told[0]);
    }

    /**
     * @return iterable<string, array{StreamTurnOptions}>
     */
    public static function whatTheRequestAsksFor(): iterable
    {
        yield 'nothing special' => [new StreamTurnOptions(fixedTaskPromptTopic: 'general')];
        yield 'a prompt with a folder of its own' => [new StreamTurnOptions(fixedTaskPromptTopic: 'contracts')];
        yield 'another folder of the owner' => [new StreamTurnOptions(fixedTaskPromptTopic: 'general', ragGroupKey: 'taxes')];
    }

    #[DataProvider('whatTheRequestAsksFor')]
    public function testOnlyTheFolderOfTheProjectIsSearched(StreamTurnOptions $options): void
    {
        $this->shareChat($this->chat, $this->ben);

        $this->ask($this->ben, 'What does the offer say about the floor?', $options);
        $this->ask($this->ana, 'What does the offer say about the lamp?', $options);

        self::assertSame([$this->ben->getId(), $this->ana->getId()], array_values(array_unique(array_column($this->searches, 'person'))), 'each person pays for their own search');
        foreach ($this->searches as $search) {
            self::assertSame([[$this->ana->getId(), $this->kitchen->getGroupKey()]], $search['scopes']);
        }
    }

    /** A caller may ask for the person's own library. The others in the chat must not read from it. */
    public function testNobodysOwnLibraryIsSearched(): void
    {
        $this->shareChat($this->chat, $this->ben);

        static::getContainer()->get(MessageProcessor::class)->processStream(
            $this->said($this->chat, 'What does my contract say?', $this->ben),
            static function (): void {
            },
            null,
            ['fixed_task_prompt' => 'general', ChatKnowledgeContextLoader::SEARCH_USER_KNOWLEDGE => true],
        );

        self::assertSame([], $this->searches, 'this caller named no project folder, so nothing is searched');
    }

    /** Title and summary are read from the whole chat, whoever asked. That person pays for them, like for the answer. */
    public function testTitleAndSummaryAreWrittenForAMembersTurnToo(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->chat->setTitle('New Chat');
        for ($i = 1; $i <= 20; ++$i) {
            $this->said($this->chat, $i.': '.str_repeat('The niche is two metres wide. ', 20), 0 === $i % 2 ? $this->ben : $this->ana, secondsAgo: 45 - $i);
        }

        $this->ask($this->ben, 'And how high is it?');
        $jobs = $this->jobs(RefreshConversationSummaryCommand::class);
        self::assertCount(1, $jobs);
        static::getContainer()->get(RefreshConversationSummaryCommandHandler::class)($jobs[0]);

        self::assertSame('Kitchen niche', $this->chat->getTitle());
        self::assertSame([$this->ben->getId(), $this->ben->getId()], array_column($this->asides, 'person'));
        self::assertStringContainsString('Ana Keller: How wide is the niche?', $this->asides[1]['text']);
        self::assertStringContainsString('Ben Maler: 2: The niche is', $this->asides[1]['text']);
    }

    private function ask(User $person, string $text, ?StreamTurnOptions $options = null): void
    {
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'en'),
            chatId: (string) $this->chat->getId(),
            trackId: (string) random_int(1, 2_000_000_000),
            input: new StreamUserInput($text, asksAi: true),
            options: $options ?? new StreamTurnOptions(fixedTaskPromptTopic: 'general'),
        );
        ob_start();
        try {
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true));
        } finally {
            $frames = (string) ob_get_clean();
        }
        self::assertStringContainsString('"status":"complete"', $frames);
    }

    private function recordingModel(): AiFacade
    {
        $answer = ['provider' => 'test', 'model' => 'test-model', 'content' => 'Three metres.', 'usage' => []];
        $model = $this->createMock(AiFacade::class);
        $model->method('chat')->willReturnCallback(function (array|string $messages, ?int $userId = null) use ($answer): array {
            $this->asides[] = ['person' => $userId, 'text' => (string) json_encode($messages, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)];

            return ['content' => 'Kitchen niche'] + $answer;
        });
        $model->method('chatStream')->willReturnCallback(function (array|string $messages, callable $stream) use ($answer): array {
            $this->told[] = (string) json_encode($messages, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            $stream('Three metres.');

            return $answer;
        });

        return $model;
    }

    private function recordingSearch(): VectorSearchService
    {
        $record = function (int $person, ?string $folder, ?array $scopes): array {
            $this->searches[] = [
                'person' => $person,
                'folder' => $folder,
                'scopes' => null === $scopes ? null : array_map(static fn (RagScope $s): array => [$s->ownerId, $s->groupKey], $scopes),
            ];

            return [];
        };
        $search = $this->createStub(VectorSearchService::class);
        $search->method('semanticSearch')->willReturnCallback(static fn (string $query, int $userId, ?string $groupKey = null, int $limit = 10, float $minScore = 0.3, ?array $explicitScopes = null): array => $record($userId, $groupKey, $explicitScopes));
        $search->method('semanticSearchByVector')->willReturnCallback(static fn (int $userId, array $vector, ?string $groupKey = null, int $limit = 10, float $minScore = 0.3, ?string $queryText = null, ?array $explicitScopes = null): array => $record($userId, $groupKey, $explicitScopes));

        return $search;
    }
}
