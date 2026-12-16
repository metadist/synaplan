<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Exception\ProviderException;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Interface\ToolCallingChatProviderInterface;
use App\AI\Service\ProviderRegistry;
use App\AI\ToolCalling\ToolCallingCapability;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Model;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatLoopGate;
use App\Service\Chat\Loop\ChatLoopModels;
use App\Service\Chat\Loop\ChatRunLoopLimits;
use App\Service\Chat\Loop\ChatRunStartBudget;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Vision\VisionModelResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChatLoopGateTest extends TestCase
{
    /** @var list<int> the model ids the gate looked up */
    private array $asked = [];

    private const OWNER = 7;

    public function testAPlainStreamedTurnInTheOwnChatRunsOnTheLoop(): void
    {
        self::assertTrue($this->gate()->forTurn($this->message(), [ChatLoopGate::OPTION => true], []));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function excludingOptions(): iterable
    {
        yield 'not the web chat stream' => [[]];
        yield 'incognito' => [[ChatLoopGate::OPTION => true, 'incognito' => true]];
        yield 'widget' => [[ChatLoopGate::OPTION => true, 'is_widget_mode' => true]];
        yield 'continue' => [[ChatLoopGate::OPTION => true, 'is_continuation' => true]];
        yield 'agent' => [[ChatLoopGate::OPTION => true, 'agentId' => 3]];
        yield 'saved task' => [[ChatLoopGate::OPTION => true, 'saved_task_id' => 4]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('excludingOptions')]
    public function testTurnsThatKeepTodaysPath(array $options): void
    {
        self::assertFalse($this->gate()->forTurn($this->message(), $options, []));
    }

    /** "Again with" another model answers the same question with the same tools. */
    public function testAgainWithAModelThatCallsToolsRunsOnTheLoop(): void
    {
        self::assertTrue($this->gate()->forTurn($this->message(), [ChatLoopGate::OPTION => true, 'is_again' => true, 'model_id' => 249], []));
        self::assertContains(249, $this->asked, 'the picked model decides');
    }

    public function testAGuestTurnInTheGuestChatRunsOnTheLoop(): void
    {
        self::assertTrue($this->gate()->forTurn($this->message(), [ChatLoopGate::OPTION => true, 'is_guest_mode' => true], []));
    }

    public function testATurnWithAFileRunsOnTheLoop(): void
    {
        self::assertTrue($this->gate()->forTurn($this->message()->setFile(1), [ChatLoopGate::OPTION => true], []));
    }

    public function testOnTheLoopTheVisionModelLooksAtPicturesThroughATool(): void
    {
        $set = $this->createStub(VisionModelResolver::class);
        $set->method('isAvailable')->willReturn(true);
        $none = $this->createStub(VisionModelResolver::class);
        $none->method('isAvailable')->willReturn(false);
        $on = [ChatLoopGate::OPTION => true];

        self::assertTrue($this->gate(vision: $set)->picturesByTool($this->message(), $on, []));
        self::assertFalse($this->gate(vision: $none)->picturesByTool($this->message(), $on, []), 'without a vision model the chosen model gets the picture as before');
        self::assertFalse($this->gate(vision: $set)->picturesByTool($this->message(), [], []), 'off the loop nothing changes');
        self::assertFalse($this->gate()->picturesByTool($this->message(), $on, []));
    }

    public function testALoopTurnWithFilesIsAChatTurn(): void
    {
        $forced = ['topic' => 'analyzefile', 'intent' => 'file_analysis', 'language' => 'de', 'skip_sorting' => true];

        $classified = $this->gate()->classified($this->message()->setFile(1), [ChatLoopGate::OPTION => true], $forced);

        self::assertSame('general', $classified['topic']);
        self::assertSame('chat', $classified['intent']);
        self::assertSame('de', $classified['language']);
        self::assertTrue($classified['skip_sorting']);
    }

    public function testATurnWithFilesOffTheLoopKeepsFileAnalysis(): void
    {
        $forced = ['topic' => 'analyzefile', 'intent' => 'file_analysis'];

        self::assertSame($forced, $this->gate('0')->classified($this->message()->setFile(1), [ChatLoopGate::OPTION => true], $forced));
        self::assertSame($forced, $this->gate()->classified($this->message()->setFile(1), [ChatLoopGate::OPTION => true, 'incognito' => true], $forced));
        self::assertSame($forced, $this->gate()->classified($this->message()->setFile(1), [], $forced));
    }

    /** A picture, film or speech turn of the loop is a chat turn: the run makes the file and does the rest that was asked. */
    public function testAMediaTurnOfTheLoopBecomesAChatTurn(): void
    {
        $options = [ChatLoopGate::OPTION => true];
        foreach (['image_generation', 'video_generation', 'text2sound'] as $intent) {
            $media = ['topic' => 'mediamaker', 'intent' => $intent, 'language' => 'de'];

            $classified = $this->gate()->classified($this->message()->setFile(1), $options, $media);
            self::assertSame('general', $classified['topic'], $intent);
            self::assertSame('chat', $classified['intent'], $intent);
            self::assertSame('de', $classified['language'], $intent);
        }
    }

    public function testAMediaTurnOffTheLoopKeepsTheMediaHandler(): void
    {
        $picture = ['topic' => 'mediamaker', 'intent' => 'image_generation'];

        self::assertSame($picture, $this->gate('0')->classified($this->message(), [ChatLoopGate::OPTION => true], $picture));
        self::assertSame($picture, $this->gate()->classified($this->message(), [ChatLoopGate::OPTION => true, 'incognito' => true], $picture));
        self::assertSame($picture, $this->gate()->classified($this->message(), [], $picture));
    }

    /** §0 #186: the run makes the file with its tools, so it reads the chat prompt, never the file envelope's. */
    public function testADocumentTurnOfTheLoopBecomesAChatTurn(): void
    {
        $options = [ChatLoopGate::OPTION => true];
        foreach (['document_generation', 'document_export', 'document_combine'] as $intent) {
            $document = ['topic' => 'officemaker', 'intent' => $intent, 'language' => 'de', 'source' => 'attachment_'.$intent];
            $message = $this->message();

            self::assertTrue($this->gate()->forTurn($message, $options, $document), $intent);
            $classified = $this->gate()->classified($message, $options, $document);
            self::assertSame('general', $classified['topic'], $intent);
            self::assertSame('chat', $classified['intent'], $intent);
            self::assertSame('de', $classified['language'], $intent);
        }
    }

    public function testADocumentTurnOffTheLoopKeepsTheClassicDocumentPath(): void
    {
        $document = ['topic' => 'officemaker', 'intent' => 'document_generation'];

        self::assertSame($document, $this->gate('0')->classified($this->message(), [ChatLoopGate::OPTION => true], $document));
        self::assertSame($document, $this->gate()->classified($this->message(), [ChatLoopGate::OPTION => true, 'incognito' => true], $document));
        self::assertSame($document, $this->gate()->classified($this->message(), [], $document));
    }

    public function testATurnInSomeoneElsesChatKeepsTodaysPath(): void
    {
        $message = $this->message();
        $message->getChat()?->setUserId(self::OWNER + 1);

        self::assertFalse($this->gate()->forTurn($message, [ChatLoopGate::OPTION => true], []));
    }

    public function testADeferredRoutingKeepsTodaysPath(): void
    {
        self::assertFalse($this->gate()->forTurn($this->message(), [ChatLoopGate::OPTION => true], ['defer_routing_to_chat' => true]));
    }

    public function testNothingRunsOnTheLoopWhileItIsOff(): void
    {
        self::assertFalse($this->gate('0')->forTurn($this->message(), [ChatLoopGate::OPTION => true], []));
    }

    public function testAModelOfAProviderWithoutToolsRunsOnTheLoop(): void
    {
        self::assertTrue($this->gate('1', 'ollama')->forTurn($this->message(), [ChatLoopGate::OPTION => true], []));
    }

    public function testAModelOfAnyProviderThatCallsToolsRunsOnTheLoop(): void
    {
        foreach (['mistral', 'xai', 'scaleway'] as $provider) {
            self::assertTrue($this->gate('1', $provider)->forTurn($this->message(), [ChatLoopGate::OPTION => true], []), $provider);
        }
    }

    public function testAModelWithoutTheToolFlagRunsOnTheLoop(): void
    {
        self::assertTrue($this->gate('1', 'scaleway', null, [])->forTurn($this->message(), [ChatLoopGate::OPTION => true], []));
    }

    public function testAModelItsProviderRefusesToolsForRunsOnTheLoop(): void
    {
        self::assertTrue($this->gate('1', 'refuses')->forTurn($this->message(), [ChatLoopGate::OPTION => true], []));
    }

    public function testAProviderThatIsNotAvailableKeepsTodaysPath(): void
    {
        self::assertFalse($this->gate('1', 'missing')->forTurn($this->message(), [ChatLoopGate::OPTION => true], []));
    }

    public function testAChatWithoutAModelKeepsTodaysPath(): void
    {
        self::assertFalse($this->gate('1', null)->forTurn($this->message(), [ChatLoopGate::OPTION => true], []));
    }

    public function testOpenAiAndGoogleModelsRunOnTheLoop(): void
    {
        foreach (['openai', 'google'] as $provider) {
            self::assertTrue($this->gate('1', $provider)->forTurn($this->message(), [ChatLoopGate::OPTION => true], []), $provider);
        }
    }

    public function testTheChosenModelDecidesBeforeTheDefault(): void
    {
        $models = $this->createMock(ModelConfigService::class);
        $models->expects(self::never())->method('getDefaultModel');

        self::assertTrue($this->gate('1', 'anthropic', $models)->forTurn($this->message(), [ChatLoopGate::OPTION => true, 'model_id' => 42], []));
        self::assertSame([42], $this->asked);
    }

    public function testTheAnswerDoesNotChangeWithinATurn(): void
    {
        $gate = $this->gate();
        $message = $this->message();

        self::assertTrue($gate->forTurn($message, [ChatLoopGate::OPTION => true], []));
        self::assertTrue($gate->forTurn($message, ['incognito' => true], []));
        self::assertFalse($gate->forTurn($this->message(), ['incognito' => true], []));
    }

    /**
     * @param list<string> $features the features of the chat model's row
     */
    private function gate(string $env = '1', ?string $provider = 'anthropic', ?ModelConfigService $models = null, array $features = ['tool_use'], ?VisionModelResolver $vision = null): ChatLoopGate
    {
        if (null === $models) {
            $models = $this->createStub(ModelConfigService::class);
            $models->method('getDefaultModel')->willReturn(5);
        }
        $this->asked = [];
        $rows = $this->createStub(ModelRepository::class);
        $rows->method('find')->willReturnCallback(function (int $id) use ($provider, $features): ?Model {
            $this->asked[] = $id;

            return null === $provider ? null : (new Model())->setService(ucfirst($provider))->setProviderId('some-model')->setTag('chat')->setJson(['features' => $features]);
        });
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getChatProvider')->willReturnCallback(function (string $name): ChatProviderInterface {
            if ('missing' === $name) {
                throw new ProviderException('not available', $name);
            }
            if ('ollama' === $name) {
                return $this->createStub(ChatProviderInterface::class);
            }
            $chat = $this->createStub(ToolCallingChatProviderInterface::class);
            $chat->method('supportsToolCalling')->willReturn('refuses' !== $name);

            return $chat;
        });

        $start = new ChatRunStartBudget(new SwitchedChatRunBudget(), $this->createStub(RateLimitService::class), new ChatRunLoopLimits());

        return new ChatLoopGate(new ChatLoopConfig($this->createStub(ConfigRepository::class), $env), $models, new ChatLoopModels(new ToolCallingCapability(), $registry, $rows), $rows, $start, $vision);
    }

    private function message(): Message
    {
        return (new Message())
            ->setUserId(self::OWNER)
            ->setChat((new Chat())->setUserId(self::OWNER))
            ->setDirection('IN')
            ->setText('Hello');
    }
}
