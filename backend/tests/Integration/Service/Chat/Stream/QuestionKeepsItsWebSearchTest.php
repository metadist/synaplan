<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Stream;

use App\Entity\Message;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Exception\StreamCancelledException;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\Message\Capability\TopicIntentRule;
use App\Service\Message\Classification\SlashCommandRoute;
use App\Service\Message\MessageApiFormatter;
use App\Service\Message\MessageProcessor;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Realtime\SseWriter;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A question says that it was asked with the web search before the model
 * runs. So the page, loaded again, asks it again with the search, however
 * its answer ended. The model is scripted, everything around it is real.
 */
final class QuestionKeepsItsWebSearchTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[TestWith([true, null])]
    #[TestWith([true, new \RuntimeException('The provider is down.')])]
    #[TestWith([true, new StreamCancelledException('Stopped.')])]
    #[TestWith([false, null])]
    #[TestWith([false, new \RuntimeException('The provider is down.')])]
    public function testAQuestionIsReadBackWithTheSearchItWasAskedWith(bool $webSearch, ?\Exception $end): void
    {
        $question = $this->ask('Which transfer tax applies in Brandenburg?', $webSearch, $end);

        self::assertSame('Which transfer tax applies in Brandenburg?', $question['text']);
        self::assertSame($webSearch ? ['enabled' => true] : null, $question['webSearch']);
    }

    /**
     * A caller that sends the command in the text. It is taken out of the
     * text in the same write that sets the mark, so whatever ends the answer,
     * one of the two still says what was asked for.
     */
    #[TestWith([new \RuntimeException('The provider is down.')])]
    #[TestWith([new StreamCancelledException('Stopped.')])]
    public function testAQuestionThatLostItsSearchCommandStillSaysWhatItAskedFor(\Exception $end): void
    {
        $route = new SlashCommandRoute(new TopicIntentRule(new SystemCapabilityRegistry()), new NullLogger());

        $question = $this->ask('/search transfer tax in Brandenburg', false, $end, $route->resolve(...));

        self::assertContains(
            [$question['text'], $question['webSearch']],
            [['transfer tax in Brandenburg', ['enabled' => true]], ['/search transfer tax in Brandenburg', null]],
        );
        self::assertTrue(ProjectFilesFirst::asked(['web_search' => null !== $question['webSearch']], [], $question['text']));
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * One turn, and its question as the page loads it afterwards.
     *
     * @param \Exception|null                 $end    how the answer ends, when it is not written to its end
     * @param (\Closure(Message): mixed)|null $before what happens to the question before the model is asked
     *
     * @return array<string, mixed>
     */
    private function ask(string $text, bool $webSearch, ?\Exception $end, ?\Closure $before = null): array
    {
        $ana = $this->newPerson('Ana Keller');
        $chat = $this->newChat($ana, null);
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('processStream')->willReturnCallback(static function (Message $message, callable $stream) use ($end, $before): array {
            null === $before || $before($message);
            if (null !== $end) {
                throw $end;
            }
            $stream('It is 6.5 percent.');

            return [
                'success' => true,
                'classification' => ['topic' => 'general', 'language' => 'en', 'intent' => 'chat'],
                'response' => ['content' => 'It is 6.5 percent.', 'metadata' => ['provider' => 'test', 'model' => 'test-model']],
            ];
        });
        static::getContainer()->set(MessageProcessor::class, $processor);
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($ana, 'en'),
            chatId: (string) $chat->getId(),
            trackId: '4242',
            input: new StreamUserInput($text),
            options: new StreamTurnOptions(webSearch: $webSearch),
        );

        ob_start();
        try {
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true));
        } finally {
            ob_end_clean();
        }

        $this->entityManager()->clear();
        $questions = $this->entityManager()->getRepository(Message::class)->findBy(['chatId' => $chat->getId(), 'direction' => 'IN']);
        self::assertCount(1, $questions);

        return static::getContainer()->get(MessageApiFormatter::class)->formatOne($questions[0], (int) $ana->getId());
    }
}
