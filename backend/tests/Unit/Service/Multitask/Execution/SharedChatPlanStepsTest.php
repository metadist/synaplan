<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Parallel\MediaNodeDispatcher;
use App\Service\Multitask\Execution\Recovery\SearchRecovery;
use App\Service\Multitask\Execution\ResultAssembler;
use App\Service\Multitask\Execution\RunnerRegistry;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Apps are off in a chat several people write in (§0 #125): a plan runs no
 * step there that acts for the asker or reads from an account of theirs.
 * The answer is for everybody, so their mail would be too.
 */
final class SharedChatPlanStepsTest extends TestCase
{
    private const SHARED = ['shared_chat' => true];

    /** @var list<string> */
    private array $ran = [];

    /** @var array<string, string> what a step finds, when that is more than that it ran */
    private array $says = [];

    #[DataProviderExternal(IncognitoPlanStepsTest::class, 'stepsThatWriteForThePersonOrKeepSomething')]
    public function testAStepThatNeedsAnAppDoesNotRun(Capability $capability): void
    {
        $this->assertRefused($capability, self::SHARED);
    }

    /** Whatever else the turn asks for: saved knowledge on, a scheduled run, an approval given before. */
    public function testNobodysMailIsSearched(): void
    {
        $this->assertRefused(Capability::EmailSearch, self::SHARED);
        $this->assertRefused(Capability::EmailSearch, self::SHARED + ['allow_unattended' => true, 'search_user_knowledge' => true]);
    }

    #[DataProviderExternal(IncognitoPlanStepsTest::class, 'stepsThatStayInTheTurn')]
    public function testAStepThatStaysInTheChatRuns(Capability $capability): void
    {
        self::assertSame('done', $this->run_($capability, self::SHARED)[0]);
    }

    /** Which folder it reads is decided where it is read: only the one of the project. */
    public function testTheFilesOfTheProjectAreSearched(): void
    {
        self::assertSame('done', $this->run_(Capability::RagQuery, self::SHARED)[0]);
    }

    #[DataProviderExternal(IncognitoPlanStepsTest::class, 'stepsThatWriteForThePersonOrKeepSomething')]
    public function testAChatOfOnePersonRunsTheStep(Capability $capability): void
    {
        self::assertSame('done', $this->run_($capability, [])[0]);
    }

    public function testThePersonIsToldWhyInTheirLanguage(): void
    {
        $sentences = [];
        foreach (['en', 'de', 'es', 'fr', 'tr', 'it'] as $language) {
            $sentences[$language] = $this->run_(Capability::EmailMe, self::SHARED, $language)[1];
            // The step's card cuts its error at 240 characters.
            self::assertLessThanOrEqual(240, mb_strlen($sentences[$language]), $sentences[$language]);
        }

        self::assertCount(5, array_unique($sentences));
        self::assertSame($sentences['en'], $sentences['it']);
        self::assertStringContainsString('several people', $sentences['en']);
    }

    /** "An answer that is still being worked on ends with its current step": also a step that uses nobody's account. */
    public function testAPlanEndsWithTheStepDuringWhichItsPersonLostTheRight(): void
    {
        $result = $this->execute([Capability::Chat, Capability::Summarize, Capability::ComposeReply], self::SHARED, writers: $this->rightThatEndsAfter(1));

        self::assertSame(['n1'], $this->ran);
        self::assertSame(['n1' => 'done', 'n2' => 'failed', 'n3' => 'failed'], $result['node_statuses']);
        self::assertStringContainsString('Done: chat', $result['content'], 'what was written for everybody stays');
        self::assertStringContainsString('who can write in this chat has changed since you asked', $result['content']);
    }

    /** What a mail, a folder or the library said was read for one person, and the others came in since. */
    public function testWhatWasReadForOnePersonIsNotInTheAnswerOfAPlanThatEnded(): void
    {
        $this->says[Capability::EmailSearch->value] = 'From: bank. Your loan.';
        $result = $this->execute([Capability::Chat, Capability::EmailSearch, Capability::ComposeReply], [], writers: $this->rightThatEndsAfter(2));

        self::assertSame(['n1', 'n2'], $this->ran);
        self::assertStringContainsString('Done: chat', $result['content']);
        self::assertStringNotContainsString('loan', $result['content']);
        self::assertStringContainsString('who can write in this chat has changed', $result['content']);
    }

    public function testAPictureIsNotOrderedAfterThePlanEnded(): void
    {
        $media = $this->createMock(MediaNodeDispatcher::class);
        $media->expects(self::never())->method('dispatch');

        $result = $this->execute([Capability::ImageGeneration], self::SHARED, writers: $this->rightThatEndsAfter(0), media: $media);

        self::assertSame(['n1' => 'failed'], $result['node_statuses']);
    }

    /** Allows this many steps and none after them. */
    private function rightThatEndsAfter(int $steps): ChatWriters
    {
        $writers = $this->createStub(ChatWriters::class);
        $writers->method('mayGoOnWith')->willReturnCallback(static function () use (&$steps): bool {
            return $steps-- > 0;
        });

        return $writers;
    }

    /**
     * @param array<string, bool> $options
     */
    private function assertRefused(Capability $capability, array $options): void
    {
        [$status, $said] = $this->run_($capability, $options);

        self::assertSame([], $this->ran);
        self::assertSame('failed', $status);
        self::assertStringContainsString('several people', $said);
    }

    /**
     * A plan of this one step: how it ended, and what the reply says.
     *
     * @param array<string, bool> $options
     *
     * @return array{string, string}
     */
    private function run_(Capability $capability, array $options, string $language = 'en'): array
    {
        $result = $this->execute([$capability], $options, $language);

        return [$result['node_statuses']['n1'], $result['content']];
    }

    /**
     * A plan of these steps, each after the one before it; the last one is the reply.
     *
     * @param non-empty-list<Capability> $steps
     * @param array<string, bool>        $options
     *
     * @return array<string, mixed>
     */
    private function execute(array $steps, array $options, string $language = 'en', ?ChatWriters $writers = null, ?MediaNodeDispatcher $media = null): array
    {
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn('Put this in my calendar and mail it to me');
        $message->method('getFileText')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection());
        $config = $this->createStub(MultitaskRoutingConfig::class);
        $config->method('isParallelEnabled')->willReturn(null !== $media);
        $config->method('maxParallel')->willReturn(2);
        $recovery = $this->createStub(SearchRecovery::class);
        $recovery->method('recover')->willReturnArgument(3);
        $executor = new DagExecutor(new RunnerRegistry([$this->runner()]), new ResultAssembler(), $media ?? $this->createStub(MediaNodeDispatcher::class), $config, new NullLogger(), $recovery, writers: $writers);
        $tasks = [];
        foreach ($steps as $at => $capability) {
            $tasks[] = ['id' => 'n'.($at + 1), 'capability' => $capability->value, 'depends_on' => 0 === $at ? [] : ['n'.$at]];
        }

        return $executor->execute(
            TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n'.\count($steps), 'tasks' => $tasks]),
            new NodeContext($message, [], 1, ['language' => $language], $options),
        );
    }

    /** Records every step it runs and answers each with a short text. */
    private function runner(): TaskRunner
    {
        $record = function (TaskNode $node): NodeResult {
            $this->ran[] = $node->id;

            return NodeResult::ok($this->says[$node->capability->value] ?? 'Done: '.$node->capability->value);
        };

        return new class($record) implements TaskRunner {
            /** @param \Closure(TaskNode): NodeResult $record */
            public function __construct(private \Closure $record)
            {
            }

            public function supportedCapabilities(): array
            {
                return Capability::cases();
            }

            public function describe(): array
            {
                return [];
            }

            public function run(TaskNode $node, NodeContext $context): NodeResult
            {
                return ($this->record)($node);
            }
        };
    }
}
