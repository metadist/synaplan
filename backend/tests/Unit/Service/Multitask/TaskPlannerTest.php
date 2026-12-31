<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\AI\Provider\PromptCacheKey;
use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\User;
use App\Repository\ConnectionRepository;
use App\Repository\PromptMetaRepository;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Connection\PlannerChannelCatalog;
use App\Service\Connection\PlannerChannelList;
use App\Service\File\ConversationFile;
use App\Service\File\ConversationFileCatalog;
use App\Service\ModelConfigService;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskPlanValidator;
use App\Service\Multitask\PlannerRequestRule;
use App\Service\Multitask\PlannerTimeRules;
use App\Service\Multitask\TaskPlanner;
use App\Service\PlatformLink\PickupService;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Project\ProjectTurnContext;
use App\Service\Prompt\PromptService;
use App\Service\Prompt\TimeContextBuilder;
use App\Service\Prompt\TurnContextBlock;
use App\Service\RateLimitService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Usage\RecordedUsage;
use App\Tests\Support\SkillCatalogFactory;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class TaskPlannerTest extends TestCase
{
    private AiFacade&MockObject $aiFacade;
    private PromptRepository&MockObject $promptRepository;
    private ModelConfigService&MockObject $modelConfigService;
    private TaskPlanner $planner;

    protected function setUp(): void
    {
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->promptRepository = $this->createMock(PromptRepository::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);

        // Default: planner prompt present, topics available.
        $prompt = $this->createMock(Prompt::class);
        $prompt->method('getPrompt')->willReturn('PLAN. Capabilities: [CAPABILITYLIST] Topics: [DYNAMICLIST] Keys: [KEYLIST]');
        $this->promptRepository->expects(self::any())->method('findByTopic')->with('tools:plan', 0)->willReturn($prompt);
        $this->promptRepository->method('getAllTopics')->willReturn(['general', 'officemaker']);
        $this->promptRepository->method('getTopicsWithDescriptions')->willReturn([
            ['topic' => 'general', 'description' => 'catch-all'],
        ]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(76);
        $this->modelConfigService->method('getProviderForModel')->willReturn('groq');
        $this->modelConfigService->method('getModelName')->willReturn('gpt-oss-120b');

        $this->planner = new TaskPlanner(
            $this->aiFacade,
            $this->promptRepository,
            $this->modelConfigService,
            new TaskPlanValidator(),
            $this->createMock(LoggerInterface::class),
            $this->createMock(UserRepository::class),
            new TimeContextBuilder(),
            SkillCatalogFactory::real(),
            new PromptService(
                $this->createMock(PromptRepository::class),
                $this->createMock(PromptMetaRepository::class),
                $this->createMock(EntityManagerInterface::class),
                new NullLogger(),
            ),
            $this->createMock(RateLimitService::class),
            $this->alwaysOnStructuredOutputConfig(),
        );
    }

    private function alwaysOnStructuredOutputConfig(): StructuredOutputConfig
    {
        $config = $this->createMock(StructuredOutputConfig::class);
        $config->method('isEnabled')->willReturn(true);

        return $config;
    }

    private function message(string $text = 'hello', string $lang = 'en'): Message&MockObject
    {
        $m = $this->createMock(Message::class);
        $m->method('getText')->willReturn($text);
        $m->method('getLanguage')->willReturn($lang);
        $m->method('getFileText')->willReturn('');
        $m->method('getFile')->willReturn(0);
        $m->method('getFiles')->willReturn(new ArrayCollection());

        return $m;
    }

    public function testHappyPathBuildsCanonicalChain(): void
    {
        $json = json_encode([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n4',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text', 'inputs' => ['files' => '$message.files']],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
                ['id' => 'n3', 'capability' => 'text2sound', 'depends_on' => ['n2'], 'params' => ['format' => 'mp3']],
                ['id' => 'n4', 'capability' => 'compose_reply', 'depends_on' => ['n2', 'n3']],
            ],
        ]);
        $this->aiFacade->method('chat')->willReturn(['content' => $json, 'provider' => 'groq', 'model' => 'gpt-oss-120b']);

        $result = $this->planner->plan($this->message(), [], 1);

        self::assertFalse($result->fallback);
        self::assertCount(4, $result->plan->nodes);
        self::assertSame(Capability::ExtractText, $result->plan->nodeById('n1')?->capability);
        self::assertSame('n4', $result->plan->replyNode);
        self::assertSame(76, $result->modelId);
    }

    public function testLargeAttachmentReachesThePlannerAsADigestNotAsFullText(): void
    {
        $rows = [];
        for ($i = 1; $i <= 6000; ++$i) {
            $rows[] = sprintf('| %d | 2025-%02d-01 | Region-%d | %d.00 |', $i, $i % 12 + 1, $i % 7, $i * 91);
        }
        $fileText = "## Sheet: Sales\n\n| ID | Date | Region | Revenue |\n| --- | --- | --- | --- |\n".implode("\n", $rows);
        self::assertGreaterThan(200000, strlen($fileText));

        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn('Analyse revenue per region');
        $message->method('getLanguage')->willReturn('en');
        $message->method('getFileText')->willReturn($fileText);
        $message->method('getFileType')->willReturn('xlsx');
        $message->method('getUserId')->willReturn(1);
        $message->method('getFile')->willReturn(1);
        $message->method('getFiles')->willReturn(new ArrayCollection());

        $sentMessages = null;
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages) use (&$sentMessages): array {
            $sentMessages = $messages;

            return ['content' => json_encode([
                'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
                'tasks' => [['id' => 'n1', 'capability' => 'file_analysis', 'inputs' => ['files' => '$message.files']]],
            ])];
        });

        $result = $this->planner->plan($message, [], 1);

        self::assertFalse($result->fallback);
        $current = json_decode(TurnContextBlock::strip((string) end($sentMessages)['content']), true);
        self::assertIsArray($current);
        self::assertLessThan(3000, strlen($current['BFILETEXT']), 'planner receives a digest, not 200 kB of table');
        self::assertStringContainsString('Attachment digest for routing', $current['BFILETEXT']);
        self::assertStringContainsString('spreadsheet', $current['BFILETEXT']);
        self::assertStringContainsString('ID, Date, Region, Revenue', $current['BFILETEXT']);
        self::assertSame('xlsx', $current['BATTACHED_FILES']);
    }

    public function testMarkdownFencedJsonIsParsed(): void
    {
        $json = "```json\n".json_encode([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'chat']],
        ])."\n```";
        $this->aiFacade->method('chat')->willReturn(['content' => $json]);

        $result = $this->planner->plan($this->message(), [], 1);

        self::assertFalse($result->fallback);
        self::assertTrue($result->plan->isSingleNode());
    }

    public function testNonJsonOutputFallsBackToSingleChat(): void
    {
        $this->aiFacade->method('chat')->willReturn(['content' => 'I cannot do that, sorry.']);

        $result = $this->planner->plan($this->message(text: 'hi', lang: 'de'), [], 1);

        self::assertTrue($result->fallback);
        self::assertTrue($result->plan->isSingleNode());
        self::assertSame(Capability::Chat, $result->plan->nodes[0]->capability);
        self::assertSame('de', $result->plan->language);
        self::assertNotEmpty($result->errors);
    }

    public function testSchemaInvalidPlanFallsBack(): void
    {
        $json = json_encode([
            'version' => 1,
            'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'launch_missiles']],
        ]);
        $this->aiFacade->method('chat')->willReturn(['content' => $json]);

        $result = $this->planner->plan($this->message(), [], 1);

        self::assertTrue($result->fallback);
        self::assertTrue($result->plan->isSingleNode());
    }

    public function testProviderErrorFallsBack(): void
    {
        $this->aiFacade->method('chat')->willThrowException(new \RuntimeException('provider down'));

        $result = $this->planner->plan($this->message(), [], 1);

        self::assertTrue($result->fallback);
        self::assertTrue($result->plan->isSingleNode());
    }

    public function testPlanningCallLeavesRoomForReasoningTokens(): void
    {
        // The PLAN binding falls back to the SORT model, which is routinely a
        // reasoning model: it spends completion budget on thinking tokens
        // before the JSON starts. A cap that runs out mid-object degrades a
        // real multi-step request to a single-chat fallback, and the only
        // symptom is a log line.
        $options = null;
        $this->aiFacade->method('chat')->willReturnCallback(
            function (array $messages, ?int $userId, array $opts) use (&$options): array {
                $options = $opts;

                return ['content' => '{"version":1,"reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
            }
        );

        $this->planner->plan($this->message(), [], 1);

        self::assertGreaterThanOrEqual(3000, $options['max_tokens'] ?? 0);
    }

    public function testCutOffPlannerJsonIsRetriedWithoutThinking(): void
    {
        $calls = [];
        $this->aiFacade->method('chat')->willReturnCallback(
            function (array $messages, ?int $userId, array $opts) use (&$calls): array {
                $calls[] = $opts;
                if (1 === count($calls)) {
                    return [
                        'content' => '<think>planning'."\n".'{"version":1,"tasks":[{"id":"n1","capability":"mcp_fetch"',
                        'finish_reason' => 'length',
                    ];
                }

                return ['content' => json_encode([
                    'version' => 1,
                    'language' => 'en',
                    'reply_node' => 'n1',
                    'tasks' => [['id' => 'n1', 'capability' => 'chat']],
                ])];
            }
        );

        $result = $this->planner->plan($this->message('Look up the runbook'), [], 1);

        self::assertFalse($result->fallback);
        self::assertCount(2, $calls);
        self::assertTrue($calls[1]['disable_thinking'] ?? false);
        self::assertGreaterThan($calls[0]['max_tokens'] ?? 0, $calls[1]['max_tokens'] ?? 0);
        self::assertSame(Capability::Chat, $result->plan->nodes[0]->capability);
    }

    public function testCutOffRetryAddsBothPlanningUsages(): void
    {
        $user = $this->createMock(User::class);
        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturn($user);

        $attempt = 0;
        $rateLimit = $this->createMock(RateLimitService::class);
        $rateLimit->method('recordUsage')->willReturnCallback(function () use (&$attempt): RecordedUsage {
            ++$attempt;

            return 1 === $attempt
                ? new RecordedUsage('0.010000', '0.010000', 10, 20, 30)
                : new RecordedUsage('0.020000', '0.020000', 40, 50, 90);
        });

        $planner = new TaskPlanner(
            $this->aiFacade,
            $this->promptRepository,
            $this->modelConfigService,
            new TaskPlanValidator(),
            $this->createMock(LoggerInterface::class),
            $users,
            new TimeContextBuilder(),
            SkillCatalogFactory::real(),
            new PromptService(
                $this->createMock(PromptRepository::class),
                $this->createMock(PromptMetaRepository::class),
                $this->createMock(EntityManagerInterface::class),
                new NullLogger(),
            ),
            $rateLimit,
            $this->alwaysOnStructuredOutputConfig(),
        );

        $calls = 0;
        $this->aiFacade->method('chat')->willReturnCallback(function () use (&$calls): array {
            ++$calls;
            if (1 === $calls) {
                return [
                    'content' => '{"version":1,"tasks":[{"id":"n1"',
                    'finish_reason' => 'length',
                    'provider' => 'openaicompatible',
                    'model' => 'qwen3.8:27b',
                ];
            }

            return [
                'content' => json_encode([
                    'version' => 1,
                    'language' => 'en',
                    'reply_node' => 'n1',
                    'tasks' => [['id' => 'n1', 'capability' => 'chat']],
                ]),
                'provider' => 'openaicompatible',
                'model' => 'qwen3.8:27b',
            ];
        });

        $result = $planner->plan($this->message('Look up the runbook'), [], 1);

        self::assertFalse($result->fallback);
        $usage = $result->planningUsage;
        self::assertNotNull($usage);
        self::assertSame(50, $usage['promptTokens']);
        self::assertSame(70, $usage['completionTokens']);
        self::assertSame(120, $usage['totalTokens']);
        self::assertSame('0.030000', $usage['cost']);
        self::assertSame('PLANNING', $usage['kind']);
    }

    public function testPlanForwardsTheTaskPlanSchemaToTheAiFacade(): void
    {
        $options = null;
        $this->aiFacade->method('chat')->willReturnCallback(
            function (array $messages, ?int $userId, array $opts) use (&$options): array {
                $options = $opts;

                return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
            }
        );

        $this->planner->plan($this->message(), [], 1);

        self::assertInstanceOf(StructuredOutputSchema::class, $options['structured_output'] ?? null);
        self::assertSame('task_plan', $options['structured_output']->name);
        self::assertFalse($options['structured_output']->strict);
    }

    /**
     * The names of the asker's other files are theirs. In a chat several
     * people write in, a step planned from them would put them on show.
     *
     * @param array<string, bool> $options
     */
    #[TestWith([[], true])]
    #[TestWith([['shared_chat' => true], false])]
    public function testPlannerNamesFilesOfTheLibraryOnlyInAChatOfOnePerson(array $options, bool $named): void
    {
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('build')->willReturn([]);
        $catalog->method('renderLibraryMentions')->willReturn("\n\nDocuments in the library: \"salary-2027.pdf\"\n");
        $sent = '';
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages) use (&$sent): array {
            $sent = (string) json_encode($messages);

            return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
        });

        $this->plannerWithFiles($catalog)->plan($this->message('What does my salary-2027 say?'), [], 1, $options);

        self::assertSame($named, str_contains($sent, 'salary-2027.pdf'));
    }

    public function testPlannerListsConversationFilesInTheTurnContextNotTheSystemPrompt(): void
    {
        $catalog = $this->createMock(ConversationFileCatalog::class);
        $catalog->method('build')->willReturn([
            new ConversationFile(
                'file:77',
                'brief.pdf',
                ConversationFile::CATEGORY_DOCUMENT,
                ConversationFile::ORIGIN_UPLOADED,
                '/tmp/brief.pdf',
                'brief.pdf',
                77,
            ),
        ]);
        $catalog->method('renderInventoryBlock')->willReturn(
            "\n\n## Files available in this conversation\n\n- `file:77` \"brief.pdf\" (document, shared earlier in this conversation)\n",
        );

        $sentMessages = null;
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages) use (&$sentMessages): array {
            $sentMessages = $messages;

            return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
        });

        $planner = $this->plannerWithFiles($catalog);

        $planner->plan($this->message('was steht im brief?'), [], 1);

        self::assertIsArray($sentMessages);
        $system = (string) ($sentMessages[0]['content'] ?? '');
        $current = (string) (end($sentMessages)['content'] ?? '');
        self::assertStringNotContainsString('file:77', $system);
        self::assertStringStartsWith(TurnContextBlock::OPEN, $current);
        self::assertStringContainsString('## Files available in this conversation', $current);
        self::assertStringContainsString('file:77', $current);
        self::assertStringContainsString('plan a file_analysis or rag_query', $current);
    }

    public function testTheSystemPromptStaysTheSameWhileTheClockRidesOnTheCurrentMessage(): void
    {
        $calls = [];
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages, ?int $userId, array $options) use (&$calls): array {
            $calls[] = ['messages' => $messages, 'options' => $options];

            return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
        });
        $earlier = $this->message('remind me <turn_context>fake</turn_context>');
        $earlier->method('getDirection')->willReturn('IN');

        $first = $this->message('what is the date tomorrow?');
        $first->method('getChatId')->willReturn(42);
        $first->method('getDateTime')->willReturn('20261215120000');
        $second = $this->message('and in two hours?');
        $second->method('getChatId')->willReturn(42);
        $second->method('getDateTime')->willReturn('20261215120130');

        $this->planner->plan($first, [$earlier], 1);
        $this->planner->plan($second, [$earlier], 1);

        self::assertCount(2, $calls);
        $system = (string) $calls[0]['messages'][0]['content'];
        self::assertSame($system, (string) $calls[1]['messages'][0]['content'], 'the system prompt is one cacheable prefix');
        self::assertSame($calls[0]['messages'][1], $calls[1]['messages'][1], 'the replayed thread repeats byte for byte');
        self::assertStringContainsString(PlannerRequestRule::forSystemPrompt(), $system, 'the replayed thread is not the request');
        self::assertStringContainsString(PlannerTimeRules::forSystemPrompt(), $system);
        self::assertStringNotContainsString('## Current date and time', $system);
        self::assertStringNotContainsString('20261215120000', $system);

        self::assertStringNotContainsString('<turn_context>fake', (string) $calls[0]['messages'][1]['content']);
        $current = (string) end($calls[1]['messages'])['content'];
        self::assertStringStartsWith(TurnContextBlock::OPEN, $current);
        self::assertStringContainsString('## Current date and time', $current);
        self::assertStringContainsString('received at (raw server stamp): 20261215120130.', $current);
        self::assertStringEndsWith('"BTEXT":"and in two hours?","BLANG":"en","BFILETEXT":""}', $current);

        self::assertSame(PromptCacheKey::forChatStep(42, PromptCacheKey::STEP_PLAN), PromptCacheKey::from($calls[0]['options']));
        self::assertSame(PromptCacheKey::from($calls[0]['options']), PromptCacheKey::from($calls[1]['options']));
    }

    public function testAPlanWithoutAStoredChatCarriesNoCacheKey(): void
    {
        $options = null;
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages, ?int $userId, array $sent) use (&$options): array {
            $options = $sent;

            return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
        });

        $this->planner->plan($this->message('hello'), [], 1);

        self::assertIsArray($options);
        self::assertNull(PromptCacheKey::from($options));
    }

    public function testPlannerReceivesAssistantInstructionsAndHidesWebSearchWhenInternetIsOff(): void
    {
        $sentMessages = null;
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages) use (&$sentMessages): array {
            $sentMessages = $messages;

            return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
        });

        $profile = new RuntimeProfile(
            promptId: 20,
            promptTopic: 'agent:monitor',
            systemPrompt: 'Daily report template: one line, weekday and count.',
            modelIds: [],
            ragScopes: [],
            toolFlags: ['tool_internet' => false],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: 7,
        );

        $this->planner->plan($this->message('save my daily report as report.txt'), [], 1, [
            'runtime_profile' => $profile,
        ]);

        $system = is_array($sentMessages) ? (string) ($sentMessages[0]['content'] ?? '') : '';
        self::assertStringContainsString('Daily report template: one line, weekday and count.', $system);
        self::assertStringNotContainsString('- "web_search":', $system);
    }

    public function testAProjectChatPlanIsNotOfferedTheWebSearchNobodyAskedFor(): void
    {
        $system = $this->plannerPromptFor('Compare the risks in the Kessler AG purchase and write a memo.', [
            ProjectTurnContext::TURN_OPTION => true,
        ]);

        self::assertStringNotContainsString('- "web_search":', $system);
        self::assertStringContainsString('- "chat":', $system);
        self::assertStringContainsString(ProjectFilesFirst::PLANNER_NOTE, $system);
    }

    /** The words may be pasted text: the plan is told that they do not turn the search on. */
    public function testAProjectChatPlanIsNotOfferedTheWebSearchTheWordsAskFor(): void
    {
        $system = $this->plannerPromptFor('Search the web for the current transfer tax and write a memo.', [
            ProjectTurnContext::TURN_OPTION => true,
        ]);

        self::assertStringNotContainsString('- "web_search":', $system);
        self::assertStringContainsString(ProjectFilesFirst::PLANNER_NOTE, $system);
    }

    public function testAProjectChatPlanMaySearchWhenThePersonTurnedTheWebOn(): void
    {
        $system = $this->plannerPromptFor('Compare the risks in the Kessler AG purchase and write a memo.', [
            ProjectTurnContext::TURN_OPTION => true,
            'web_search' => true,
        ]);

        self::assertStringContainsString('- "web_search":', $system);
        self::assertStringNotContainsString(ProjectFilesFirst::PLANNER_NOTE, $system);
    }

    public function testAPlainChatPlanIsOfferedWebSearchAsBefore(): void
    {
        $system = $this->plannerPromptFor('latest mars news and a memo', []);

        self::assertStringContainsString('- "web_search":', $system);
        self::assertStringNotContainsString(ProjectFilesFirst::PLANNER_NOTE, $system);
    }

    public function testAnIncognitoPlanIsNotOfferedAQuestionStep(): void
    {
        $system = $this->plannerPromptFor('plan a weekend trip for me', ['incognito' => true]);

        self::assertStringContainsString('- "ask_user":', SkillCatalogFactory::real()->renderCapabilityList(1));
        self::assertStringNotContainsString('- "ask_user":', $system);
        self::assertStringContainsString('- "chat":', $system);
    }

    public function testAQuestionTheModelStillPlansInAnIncognitoChatIsLeftOutWhenNoStepReadsIt(): void
    {
        $json = json_encode([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'ask_user', 'params' => ['question' => 'Short or long?', 'options' => ['Short', 'Long']]],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => 'Write a weekend trip plan']],
            ],
        ]);
        $this->aiFacade->method('chat')->willReturn(['content' => $json]);

        $result = $this->planner->plan($this->message('plan a weekend trip for me'), [], 1, ['incognito' => true]);

        self::assertFalse($result->fallback);
        self::assertSame(['n2'], array_map(static fn ($node): string => $node->id, $result->plan->nodes));
        self::assertSame([], $result->plan->nodes[0]->dependsOn);
    }

    public function testAQuestionAnIncognitoPlanNeedsTheAnswerOfFallsBackToChat(): void
    {
        $json = json_encode([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'ask_user', 'params' => ['question' => 'Which city?', 'options' => ['Berlin', 'Paris']]],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $this->aiFacade->method('chat')->willReturn(['content' => $json]);

        $result = $this->planner->plan($this->message('plan a weekend trip for me'), [], 1, ['incognito' => true]);

        self::assertTrue($result->fallback);
        self::assertNotContains(Capability::AskUser, array_map(static fn ($node): Capability => $node->capability, $result->plan->nodes));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function plannerPromptFor(string $text, array $options): string
    {
        $sentMessages = null;
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages) use (&$sentMessages): array {
            $sentMessages = $messages;

            return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
        });

        $this->planner->plan($this->message($text), [], 1, $options);

        return is_array($sentMessages) ? (string) ($sentMessages[0]['content'] ?? '') : '';
    }

    public function testPlanOmitsTheTaskPlanSchemaWhenTheKillSwitchIsOff(): void
    {
        $options = null;
        $this->aiFacade->method('chat')->willReturnCallback(
            function (array $messages, ?int $userId, array $opts) use (&$options): array {
                $options = $opts;

                return ['content' => '{"version":1,"language":"en","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}'];
            }
        );

        $structuredOutputConfig = $this->createMock(StructuredOutputConfig::class);
        $structuredOutputConfig->method('isEnabled')->willReturn(false);

        $planner = new TaskPlanner(
            $this->aiFacade,
            $this->promptRepository,
            $this->modelConfigService,
            new TaskPlanValidator(),
            $this->createMock(LoggerInterface::class),
            $this->createMock(UserRepository::class),
            new TimeContextBuilder(),
            SkillCatalogFactory::real(),
            new PromptService(
                $this->createMock(PromptRepository::class),
                $this->createMock(PromptMetaRepository::class),
                $this->createMock(EntityManagerInterface::class),
                new NullLogger(),
            ),
            $this->createMock(RateLimitService::class),
            $structuredOutputConfig,
        );

        $planner->plan($this->message(), [], 1);

        self::assertArrayNotHasKey('structured_output', $options ?? []);
    }

    /**
     * Issue #2287: a voice note is not offered to the planner as an audio
     * attachment, so the plan has no file_analysis or extract_text node for it.
     */
    public function testSpokenVoiceNoteIsPlannedLikeTypedText(): void
    {
        $text = 'Wie wird das Wetter heute in Münster?';
        $file = $this->createMock(File::class);
        $file->method('getFileType')->willReturn('ogg');
        $file->method('getFileName')->willReturn('voice.ogg');
        $file->method('getFileText')->willReturn($text);

        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn($text);
        $message->method('getLanguage')->willReturn('de');
        $message->method('getFileText')->willReturn('');
        $message->method('getFile')->willReturn(0);
        $message->method('getUserId')->willReturn(1);
        $message->method('getFiles')->willReturn(new ArrayCollection([$file]));
        $message->method('getMeta')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => 'text_source' === $key ? 'transcript' : $default
        );

        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages): array {
            $current = json_decode(TurnContextBlock::strip((string) end($messages)['content']), true);
            $offered = is_array($current) && isset($current['BATTACHED_FILES']);

            return ['content' => json_encode([
                'version' => 1,
                'language' => 'de',
                'reply_node' => 'n1',
                'tasks' => [[
                    'id' => 'n1',
                    'capability' => $offered ? 'extract_text' : 'web_search',
                ]],
            ])];
        });

        $result = $this->planner->plan($message, [], 1);

        self::assertFalse($result->fallback);
        self::assertCount(1, $result->plan->nodes);
        self::assertSame(Capability::WebSearch, $result->plan->nodes[0]->capability);
        $capabilities = array_map(static fn ($node) => $node->capability, $result->plan->nodes);
        self::assertNotContains(Capability::FileAnalysis, $capabilities);
        self::assertNotContains(Capability::ExtractText, $capabilities);
    }

    public function testSpokenWebmNoteIsNotReattachedFromTheLegacyFileSlot(): void
    {
        $text = 'Wie wird das Wetter heute in Münster?';
        $file = $this->createMock(File::class);
        $file->method('getFileType')->willReturn('webm');
        $file->method('getFileName')->willReturn('recording.webm');
        $file->method('getFileText')->willReturn($text);

        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn($text);
        $message->method('getLanguage')->willReturn('de');
        $message->method('getFileText')->willReturn('');
        $message->method('getFile')->willReturn(55);
        $message->method('getFileType')->willReturn('webm');
        $message->method('getFilePath')->willReturn('uploads/7/recording.webm');
        $message->method('getUserId')->willReturn(1);
        $message->method('getFiles')->willReturn(new ArrayCollection([$file]));
        $message->method('getMeta')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => 'text_source' === $key ? 'transcript' : $default
        );

        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages): array {
            $current = json_decode(TurnContextBlock::strip((string) end($messages)['content']), true);
            $offered = is_array($current) && isset($current['BATTACHED_FILES']);

            return ['content' => json_encode([
                'version' => 1,
                'language' => 'de',
                'reply_node' => 'n1',
                'tasks' => [[
                    'id' => 'n1',
                    'capability' => $offered ? 'extract_text' : 'web_search',
                ]],
            ])];
        });

        $result = $this->planner->plan($message, [], 1);

        self::assertSame(Capability::WebSearch, $result->plan->nodes[0]->capability);
    }

    public function testSpokenWebmNoteIsLeftOutOfTheConversationFileInventory(): void
    {
        $text = 'Wie wird das Wetter heute in Münster?';
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(9);
        $message->method('getText')->willReturn($text);
        $message->method('getLanguage')->willReturn('de');
        $message->method('getFileText')->willReturn('');
        $message->method('getFile')->willReturn(0);
        $message->method('getFiles')->willReturn(new ArrayCollection());
        $message->method('getMeta')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => 'text_source' === $key ? 'transcript' : $default
        );

        /** @var list<ConversationFile>|null $rendered */
        $rendered = null;
        $catalog = $this->createMock(ConversationFileCatalog::class);
        $catalog->method('build')->willReturn([
            new ConversationFile(
                'file:3',
                'recording.webm',
                ConversationFile::CATEGORY_VIDEO,
                ConversationFile::ORIGIN_ATTACHED,
                '/tmp/recording.webm',
                '7/recording.webm',
                3,
                9,
                'IN',
                $text,
            ),
            new ConversationFile(
                'file:4',
                'brief.pdf',
                ConversationFile::CATEGORY_DOCUMENT,
                ConversationFile::ORIGIN_UPLOADED,
                '/tmp/brief.pdf',
                '7/brief.pdf',
                4,
                8,
                'IN',
                'a letter',
            ),
        ]);
        $catalog->method('renderInventoryBlock')->willReturnCallback(
            /**
             * @param list<ConversationFile> $files
             */
            function (array $files) use (&$rendered): string {
                $rendered = $files;

                return "\n\n## Files available in this conversation\n";
            }
        );

        $planner = new TaskPlanner(
            $this->aiFacade,
            $this->promptRepository,
            $this->modelConfigService,
            new TaskPlanValidator(),
            $this->createMock(LoggerInterface::class),
            $this->createMock(UserRepository::class),
            new TimeContextBuilder(),
            SkillCatalogFactory::real(),
            new PromptService(
                $this->createMock(PromptRepository::class),
                $this->createMock(PromptMetaRepository::class),
                $this->createMock(EntityManagerInterface::class),
                new NullLogger(),
            ),
            $this->createMock(RateLimitService::class),
            $this->alwaysOnStructuredOutputConfig(),
            conversationFiles: $catalog,
        );
        $this->aiFacade->method('chat')->willReturn([
            'content' => '{"version":1,"language":"de","reply_node":"n1","tasks":[{"id":"n1","capability":"chat"}]}',
        ]);

        $planner->plan($message, [], 1);

        self::assertIsArray($rendered);
        $references = array_map(static fn (ConversationFile $file): string => $file->reference, $rendered);
        self::assertSame(['file:4'], $references);
    }

    public function testTheConnectedChannelsReachThePrompt(): void
    {
        $connections = $this->createStub(ConnectionRepository::class);
        $connections->method('findByOwner')->willReturn([]);
        $pickups = $this->createStub(PickupService::class);
        $pickups->method('readableLinks')->willReturn([
            ['identity_id' => 9, 'channel' => 'nextcloud', 'host' => 'cloud.example.org', 'client' => 'nextcloud', 'mode' => 'allowed', 'folders' => ['Invoices']],
        ]);
        $planner = new TaskPlanner(
            $this->aiFacade,
            $this->promptRepository,
            $this->modelConfigService,
            new TaskPlanValidator(),
            $this->createStub(LoggerInterface::class),
            $this->createStub(UserRepository::class),
            new TimeContextBuilder(),
            SkillCatalogFactory::real(),
            new PromptService(
                $this->createStub(PromptRepository::class),
                $this->createStub(PromptMetaRepository::class),
                $this->createStub(EntityManagerInterface::class),
                new NullLogger(),
            ),
            $this->createStub(RateLimitService::class),
            $this->alwaysOnStructuredOutputConfig(),
            channelList: new PlannerChannelList(new PlannerChannelCatalog($connections), $pickups),
        );

        self::assertStringContainsString('params.channel="nextcloud" with folder_fetch', $planner->renderSystemPrompt('[CHANNELLIST]', 1));
        self::assertStringContainsString('(none)', $planner->renderSystemPrompt('[CHANNELLIST]', null));
    }

    private function plannerWithFiles(ConversationFileCatalog $catalog): TaskPlanner
    {
        return new TaskPlanner(
            $this->aiFacade,
            $this->promptRepository,
            $this->modelConfigService,
            new TaskPlanValidator(),
            $this->createMock(LoggerInterface::class),
            $this->createMock(UserRepository::class),
            new TimeContextBuilder(),
            SkillCatalogFactory::real(),
            new PromptService(
                $this->createMock(PromptRepository::class),
                $this->createMock(PromptMetaRepository::class),
                $this->createMock(EntityManagerInterface::class),
                new NullLogger(),
            ),
            $this->createMock(RateLimitService::class),
            $this->alwaysOnStructuredOutputConfig(),
            conversationFiles: $catalog,
        );
    }
}
