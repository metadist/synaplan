<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Chat;

use App\AI\Exception\ChatFailureClassifier;
use App\AI\Exception\ChatFailureReason;
use App\AI\Exception\ProviderException;
use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\AI\ToolCalling\ToolCallingCapability;
use App\AI\ToolCalling\ToolCallingTranslator;
use App\AI\ToolCalling\ToolCallParser;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Repository\ModelRepository;
use App\Repository\OtherChatTailRepository;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelPolicy;
use App\Service\Digest\DigestSearchService;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Feedback\FeedbackConfigService;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\DocumentGeneratorService;
use App\Service\File\DocumentImageCatalog;
use App\Service\File\DocumentImageReferenceResolver;
use App\Service\File\GeneratedImageVisionFlag;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Memory\MemoryExtractionDispatcher;
use App\Service\Memory\UserMemoryService;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\Message\ChatErrorPresenter;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Message\MessageSorter;
use App\Service\Message\PerfPipelineFlag;
use App\Service\Message\Routing\RoutingToolset;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\Prompt\PromptService;
use App\Service\Prompt\TimeContextBuilder;
use App\Service\RAG\VectorSearchService;
use App\Service\RateLimitService;
use App\Service\VectorSearch\QdrantClientInterface;
use App\Service\Vision\VisionModelResolver;
use App\Tests\Support\ChatHandlerFactory;
use App\Tests\Support\ProjectWallStub;
use App\Tests\Support\SeatStopFacade;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * An installation whose usable chat models are all above the EDU plan has
 * no model for an EDU seat. Here the one model is the one the provider picks
 * by itself; its service is a frontier service and the setting names no
 * plan for it, so it is for PRO only. The turn of an EDU account finds no
 * model and sends its call without one. The call is stopped before the provider, and
 * the person reads one sentence that says why. The sorting step before the
 * turn is stopped the same way and falls back, as it does for any model
 * that cannot answer.
 *
 * The turn and the sorter are the real ones over the real facade and the
 * real pipeline. The provider is an object of the test that counts its
 * calls, so nothing leaves the process.
 */
final class ChatTurnSeatStopTest extends TestCase
{
    use SeatStopFacade;

    private const EDU = 7;

    /** @return iterable<string, array{string, string}> */
    public static function sentences(): iterable
    {
        yield 'en' => ['en', 'No model of your plan is available on this installation right now, so no answer was generated.'];
        yield 'de' => ['de', 'Auf dieser Installation ist gerade kein Modell deines Plans verfügbar, deshalb wurde keine Antwort erzeugt.'];
        yield 'es' => ['es', 'Ahora mismo no hay ningún modelo de tu plan disponible en esta instalación, así que no se generó ninguna respuesta.'];
        yield 'fr' => ['fr', 'Aucun modèle de ta formule n’est disponible sur cette installation pour le moment, donc aucune réponse n’a été générée.'];
        yield 'tr' => ['tr', 'Bu kurulumda şu anda planına dahil hiçbir model kullanılamıyor, bu yüzden yanıt oluşturulmadı.'];
    }

    #[DataProvider('sentences')]
    public function testTheStreamedTurnOfAnEduAccountEndsWithTheSentenceOfThePlanAndNoProviderCall(string $locale, string $sentence): void
    {
        $handler = $this->handler($this->facadeWithTheSeatStop($this->policy()));

        try {
            $handler->handleStream($this->prompt(), [], ['topic' => 'CHAT', 'language' => $locale], static function (): void {
            });
            self::fail('The turn was answered.');
        } catch (ProviderException $stopped) {
            // What the processor hands to the stream: the failure with its exception.
            $view = $this->presenter()->presentFromResult(['success' => false, 'error' => $stopped->getMessage(), 'exception' => $stopped], $locale);
        }

        self::assertSame($sentence, $view->userText);
        self::assertSame(ChatFailureReason::ModelUnavailable, $view->reason);
        self::assertFalse($view->canRetryWithOtherModel);
        self::assertSame(0, $this->providerCalls, 'no provider call');
        self::assertSame(0, $this->usageRecords, 'no usage row');
        self::assertSame(['refused'], $this->outcomes);
    }

    public function testTheBufferedTurnIsStoppedTheSameWay(): void
    {
        $handler = $this->handler($this->facadeWithTheSeatStop($this->policy()));

        try {
            $handler->handle($this->prompt('TELEGRAM'), [], ['topic' => 'CHAT', 'language' => 'en']);
            self::fail('The turn was answered.');
        } catch (ProviderException $stopped) {
            self::assertSame(
                'No model of your plan is available on this installation right now, so no answer was generated.',
                $this->presenter()->present($stopped, 'en')->userText,
            );
        }

        self::assertSame(0, $this->providerCalls);
        self::assertSame(0, $this->usageRecords);
    }

    public function testTheSortingStepIsStoppedAndFallsBackAsForAnyModelThatCannotAnswer(): void
    {
        $sorter = $this->sorter($this->facadeWithTheSeatStop($this->policy()));

        $sorted = $sorter->classify(['BTEXT' => 'What is the capital of France?', 'BLANG' => 'en', 'BTOPIC' => ''], [], self::EDU);

        self::assertSame('general', $sorted['topic'], 'the turn goes on with the general topic');
        self::assertSame(0, $this->providerCalls, 'no provider call');
        self::assertSame(0, $this->usageRecords, 'no usage row');
        self::assertSame(['refused'], $this->outcomes);
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function whereTheSeatDoesNotStopTheCall(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true];
        yield 'no Stripe billing' => [[], false];
        yield 'the setting gives the model of the provider to EDU' => [[BillingSetting::PLAN_MODELS->value => '{"house:house-model":"EDU"}'], true];
        yield 'the service of the provider is no frontier service' => [[BillingSetting::FRONTIER_SERVICES->value => 'lab'], true];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('whereTheSeatDoesNotStopTheCall')]
    public function testWhereTheSeatDoesNotStopTheCallTheTurnAndTheSorterRunOnTheModelOfTheProviderAsBefore(array $stored, bool $billing): void
    {
        $facade = $this->facadeWithTheSeatStop($this->policy($stored, $billing));

        $this->sorter($facade)->classify(['BTEXT' => 'What is the capital of France?', 'BLANG' => 'en', 'BTOPIC' => ''], [], self::EDU);
        $answer = '';
        $this->handler($facade)->handleStream($this->prompt(), [], ['topic' => 'CHAT', 'language' => 'en'], static function (mixed $chunk) use (&$answer): void {
            $answer .= is_string($chunk) ? $chunk : '';
        });

        self::assertSame(2, $this->providerCalls, 'the sorter and the turn each called the provider once');
        self::assertSame(['(none)', '(none)'], $this->sentModels, 'with no model named, so the provider picked its own');
        self::assertStringContainsString('an answer of the house', $answer);
        self::assertSame(['ok', 'ok'], $this->outcomes);
    }

    /**
     * @param array<string, string> $stored
     */
    private function policy(array $stored = [], bool $billing = true): SeatModelPolicy
    {
        return $this->seatModelPolicy(stored: $stored, billing: $billing, levels: [self::EDU => 'EDU']);
    }

    /** The presenter of the chat with the sentences of the five translation files. */
    private function presenter(): ChatErrorPresenter
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'de', 'es', 'fr', 'tr'] as $locale) {
            $translator->addResource('yaml', \dirname(__DIR__, 5).'/translations/ai_errors.'.$locale.'.yaml', $locale, 'ai_errors');
        }

        return new ChatErrorPresenter($translator, new ChatFailureClassifier(), $this->createStub(AuthorizationCheckerInterface::class));
    }

    private function prompt(string $channel = 'WEB'): Message
    {
        $prompt = $this->createStub(Message::class);
        $prompt->method('getUserId')->willReturn(self::EDU);
        $prompt->method('getId')->willReturn(900001);
        $prompt->method('getChatId')->willReturn(55);
        $prompt->method('getProviderIndex')->willReturn($channel);
        $prompt->method('getText')->willReturn('What is the capital of France?');
        $prompt->method('getFileText')->willReturn('');
        $prompt->method('getFilePath')->willReturn('');
        $prompt->method('getFileType')->willReturn('');
        $prompt->method('getTopic')->willReturn('CHAT');
        $prompt->method('getLanguage')->willReturn('en');
        $prompt->method('getUnixTimestamp')->willReturn(1_765_000_000);
        $prompt->method('getDateTime')->willReturn('20251206100000');

        return $prompt;
    }

    /** No usable model for the account: every default of the installation is null. */
    private function noUsableModel(): ModelConfigService
    {
        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(null);
        $modelConfig->method('resolveUsableModelId')->willReturnCallback(static fn (?int $modelId): ?int => $modelId);

        return $modelConfig;
    }

    private function sorter(AiFacade $facade): MessageSorter
    {
        $structuredOutput = $this->createStub(StructuredOutputConfig::class);
        $structuredOutput->method('isEnabled')->willReturn(false);

        $sortingPrompt = $this->createStub(Prompt::class);
        $sortingPrompt->method('getPrompt')->willReturn('Sort the message into one of [KEYLIST].');
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('findByTopic')->willReturn($sortingPrompt);
        $prompts->method('getAllTopics')->willReturn(['general']);
        $prompts->method('getTopicsWithDescriptions')->willReturn([['topic' => 'general', 'description' => 'Everything else']]);

        return new MessageSorter(
            $facade,
            $prompts,
            $this->noUsableModel(),
            $this->createStub(PromptService::class),
            $this->createStub(RateLimitService::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            $this->createStub(DiscordNotificationService::class),
            $structuredOutput,
        );
    }

    private function handler(AiFacade $facade): ChatHandler
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::EDU);
        $user->method('isMemoriesEnabled')->willReturn(false);
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($user);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($userRepository);

        $memories = $this->createStub(UserMemoryService::class);
        $memories->method('isAvailable')->willReturn(false);
        $memories->method('searchRelevantMemories')->willReturn([]);

        $configRepository = $this->createStub(ConfigRepository::class);
        $configRepository->method('getValue')->willReturn(null);
        $digestConfig = new MessageDigestConfig($configRepository);
        $digestSearch = new DigestSearchService(
            $this->createStub(QdrantClientInterface::class),
            $this->createStub(MessageRepository::class),
            $this->createStub(MessageDigestRepository::class),
            $digestConfig,
            new NullLogger(),
            $this->createStub(OtherChatTailRepository::class),
        );
        $perfFlag = $this->createStub(PerfPipelineFlag::class);
        $perfFlag->method('isEnabled')->willReturn(true);

        return ChatHandlerFactory::create(
            $facade,
            $this->createStub(PromptRepository::class),
            $this->createStub(PromptService::class),
            $this->noUsableModel(),
            $this->createStub(ModelRepository::class),
            new NullLogger(),
            $this->createStub(VectorSearchService::class),
            $em,
            '/tmp/uploads',
            new UserUploadPathBuilder(),
            $memories,
            new FeedbackConfigService($this->createStub(ConfigRepository::class)),
            $this->createStub(RateLimitService::class),
            $this->createStub(MemoryExtractionDispatcher::class),
            $perfFlag,
            $this->createStub(DocumentGeneratorService::class),
            $this->createStub(DocumentImageReferenceResolver::class),
            $this->createStub(DocumentImageCatalog::class),
            new TimeContextBuilder(),
            new KnowledgeContextFormatter(),
            $this->createStub(VisionModelResolver::class),
            $digestSearch,
            $digestConfig,
            $this->createStub(ConversationFileCatalog::class),
            $this->createStub(GeneratedImageVisionFlag::class),
            $this->createStub(StructuredOutputConfig::class),
            new ToolCallingTranslator(new ToolCallingCapability()),
            new ToolCallParser(),
            new RoutingToolset(new SystemCapabilityRegistry()),
            wall: ProjectWallStub::open(),
        );
    }
}
