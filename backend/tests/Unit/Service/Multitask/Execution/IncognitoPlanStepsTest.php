<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\IncognitoPlanSteps;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Parallel\MediaNodeDispatcher;
use App\Service\Multitask\Execution\Recovery\SearchRecovery;
use App\Service\Multitask\Execution\ResultAssembler;
use App\Service\Multitask\Execution\Runner\ComposeReplyRunner;
use App\Service\Multitask\Execution\Runner\SaveToFolderRunner;
use App\Service\Multitask\Execution\RunnerRegistry;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An incognito chat that does not run on the loop runs its plan through the
 * DAG. A step the loop leaves out of an incognito run does not run there
 * either; its card and the reply say why.
 */
final class IncognitoPlanStepsTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    /**
     * @return iterable<string, array{Capability}>
     */
    public static function stepsThatWriteForThePersonOrKeepSomething(): iterable
    {
        foreach ([
            Capability::CalendarEvent,
            Capability::EmailMe,
            Capability::SaveToNotion,
            Capability::SaveToFolder,
            Capability::McpAction,
            Capability::McpFetch,
            Capability::ToolCall,
            Capability::OutboundWebhook,
            Capability::FolderFetch,
            Capability::Research,
        ] as $capability) {
            yield $capability->value => [$capability];
        }
    }

    /**
     * @return iterable<string, array{Capability}>
     */
    public static function stepsThatReadWhatThePersonSaved(): iterable
    {
        foreach ([Capability::RagQuery, Capability::EmailSearch] as $capability) {
            yield $capability->value => [$capability];
        }
    }

    /**
     * @return iterable<string, array{Capability}>
     */
    public static function stepsThatStayInTheTurn(): iterable
    {
        foreach ([
            Capability::Chat,
            Capability::Summarize,
            Capability::Translate,
            Capability::ExtractText,
            Capability::FileAnalysis,
            Capability::WebSearch,
            Capability::UrlFetch,
            Capability::DocumentGeneration,
            Capability::DocumentExport,
            Capability::DocumentCombine,
            Capability::CodeRun,
            Capability::Condition,
            Capability::AskUser,
            Capability::ComposeReply,
        ] as $capability) {
            yield $capability->value => [$capability];
        }
    }

    #[DataProvider('stepsThatWriteForThePersonOrKeepSomething')]
    public function testAnIncognitoChatDoesNotRunTheStep(Capability $capability): void
    {
        $updates = [];
        $context = $this->context(['incognito' => true]);

        $result = $this->executor()->execute($this->plan($capability), $context, function (array $e) use (&$updates): void {
            if ('task_update' === $e['status']) {
                $updates[] = $e['metadata'];
            }
        });

        self::assertSame([], $this->ran);
        self::assertFalse(IncognitoPlanSteps::allows($capability));
        $sentence = Capability::SaveToFolder === $capability ? SaveToFolderRunner::inIncognito('en') : IncognitoPlanSteps::sentence('en');
        $step = $context->getResult('n1');
        self::assertNotNull($step);
        self::assertSame('failed', $result['node_statuses']['n1']);
        self::assertTrue($step->isExplainedFailure());
        self::assertSame($sentence, $step->error);
        self::assertSame($sentence, $result['content']);
        self::assertSame(['n1' => 'failed'], array_column($updates, 'state', 'node_id'));
        self::assertSame($sentence, $updates[0]['error'] ?? null);
    }

    #[DataProvider('stepsThatWriteForThePersonOrKeepSomething')]
    public function testANormalChatRunsTheStep(Capability $capability): void
    {
        $result = $this->executor()->execute($this->plan($capability), $this->context([]));

        self::assertSame(['n1'], $this->ran);
        self::assertSame('done', $result['node_statuses']['n1']);
    }

    #[DataProvider('stepsThatReadWhatThePersonSaved')]
    public function testAnIncognitoChatReadsWhatThePersonSavedWhileTheSwitchIsOn(Capability $capability): void
    {
        $result = $this->executor()->execute($this->plan($capability), $this->context(['incognito' => true]));

        self::assertSame(['n1'], $this->ran);
        self::assertSame('done', $result['node_statuses']['n1']);
    }

    #[DataProvider('stepsThatReadWhatThePersonSaved')]
    public function testAnIncognitoChatWithSavedMemoriesAndKnowledgeOffDoesNotRead(Capability $capability): void
    {
        $context = $this->context(['incognito' => true, 'disable_memories' => true, 'disable_knowledge' => true], 'de');

        $result = $this->executor()->execute($this->plan($capability), $context);

        self::assertSame([], $this->ran);
        self::assertSame('failed', $result['node_statuses']['n1']);
        self::assertTrue($context->getResult('n1')?->isExplainedFailure());
        self::assertSame(IncognitoPlanSteps::savedOff('de'), $result['content']);
    }

    public function testTheSwitchIsOnOnlyWhileNeitherSavedContextIsTurnedOff(): void
    {
        self::assertTrue(IncognitoPlanSteps::readsSaved(['incognito' => true]));
        self::assertFalse(IncognitoPlanSteps::readsSaved(['incognito' => true, 'disable_knowledge' => true]));
        self::assertFalse(IncognitoPlanSteps::readsSaved(['incognito' => true, 'disable_memories' => true]));
    }

    #[DataProvider('stepsThatStayInTheTurn')]
    public function testAnIncognitoChatRunsAStepThatStaysInTheTurn(Capability $capability): void
    {
        $result = $this->executor()->execute($this->plan($capability), $this->context(['incognito' => true]));

        self::assertTrue(IncognitoPlanSteps::allows($capability));
        self::assertSame(['n1'], $this->ran);
        self::assertSame('done', $result['node_statuses']['n1']);
    }

    /** A parallel run hands media steps to their own job; they must stay allowed. */
    public function testMediaStepsStayAllowedInIncognito(): void
    {
        foreach ([Capability::ImageGeneration, Capability::VideoGeneration, Capability::Text2Sound] as $capability) {
            self::assertTrue(IncognitoPlanSteps::allows($capability), $capability->value);
        }
    }

    public function testTheAnswerStepStillRunsAndTheReplySaysWhyInThePersonsLanguage(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'de', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'chat'],
                ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $context = $this->context(['incognito' => true], 'de');

        $result = $this->executor(new ComposeReplyRunner())->execute($plan, $context);

        self::assertSame(['n1'], $this->ran);
        self::assertSame('done', $result['node_statuses']['n3']);
        self::assertSame(IncognitoPlanSteps::sentence('de'), $context->getResult('n2')?->error);
        self::assertSame("Done: chat\n\n".IncognitoPlanSteps::sentence('de'), $result['content']);
    }

    /**
     * An incognito chat stores no message, so no answer could continue a
     * plan that waits on a question: its plan has none.
     */
    public function testAnIncognitoPlanHasNoQuestionStep(): void
    {
        $all = Capability::values();

        self::assertContains('ask_user', $all);
        self::assertSame(array_values(array_diff($all, ['ask_user'])), IncognitoPlanSteps::plannable(null, ['incognito' => true]));
        self::assertSame(['chat', 'web_search'], IncognitoPlanSteps::plannable(['chat', 'ask_user', 'web_search'], ['incognito' => true]));
        self::assertNull(IncognitoPlanSteps::plannable(null, []));
        self::assertSame(['chat', 'ask_user'], IncognitoPlanSteps::plannable(['chat', 'ask_user'], ['incognito' => false]));
    }

    public function testAQuestionNoStepReadsIsLeftOutOfAnIncognitoPlan(): void
    {
        $plan = [
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n_ask', 'capability' => 'ask_user', 'params' => ['question' => 'Image edit or file work?']],
                ['id' => 'n1', 'capability' => 'image_generation', 'depends_on' => ['n_ask'], 'inputs' => ['prompt' => 'half size']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n_ask'], 'inputs' => ['text' => '$n1.text']],
            ],
        ];

        $out = IncognitoPlanSteps::withoutQuestions($plan, ['incognito' => true]);

        self::assertSame(['n1', 'n2'], array_column($out['tasks'], 'id'));
        self::assertSame([[], ['n1']], array_column($out['tasks'], 'depends_on'));
        self::assertSame($plan, IncognitoPlanSteps::withoutQuestions($plan, []));
    }

    public function testAQuestionAStepReadsOrTheReplyIsStaysForThePlannerToRefuse(): void
    {
        $read = [
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'ask_user', 'params' => ['question' => 'Which city?']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => 'Weather in $n1.text']],
            ],
        ];
        $reply = [
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'ask_user', 'params' => ['question' => 'Which city?']]],
        ];

        self::assertSame($read, IncognitoPlanSteps::withoutQuestions($read, ['incognito' => true]));
        self::assertSame($reply, IncognitoPlanSteps::withoutQuestions($reply, ['incognito' => true]));
    }

    public function testEveryLanguageHasItsOwnSentence(): void
    {
        $languages = ['en', 'de', 'es', 'fr', 'tr'];
        $sentences = [...array_map(IncognitoPlanSteps::sentence(...), $languages), ...array_map(IncognitoPlanSteps::savedOff(...), $languages)];

        self::assertCount(10, array_unique($sentences));
        foreach ($sentences as $sentence) {
            // The step's card cuts its error at 240 characters.
            self::assertLessThanOrEqual(240, mb_strlen($sentence), $sentence);
        }
        self::assertSame(IncognitoPlanSteps::sentence('en'), IncognitoPlanSteps::sentence('it'));
        self::assertSame(IncognitoPlanSteps::sentence('en'), IncognitoPlanSteps::sentence(null));
        self::assertSame(IncognitoPlanSteps::savedOff('en'), IncognitoPlanSteps::savedOff('it'));
        self::assertSame(IncognitoPlanSteps::savedOff('en'), IncognitoPlanSteps::savedOff(null));
    }

    private function plan(Capability $capability): TaskPlan
    {
        return TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => $capability->value]],
        ]);
    }

    private function executor(?TaskRunner $composer = null): DagExecutor
    {
        $config = $this->createStub(MultitaskRoutingConfig::class);
        $config->method('isParallelEnabled')->willReturn(false);
        $recovery = $this->createStub(SearchRecovery::class);
        $recovery->method('recover')->willReturnArgument(3);

        return new DagExecutor(
            new RunnerRegistry(null === $composer ? [$this->runner()] : [$this->runner(), $composer]),
            new ResultAssembler(),
            $this->createStub(MediaNodeDispatcher::class),
            $config,
            new NullLogger(),
            $recovery,
        );
    }

    /** Records every step it runs and answers each with a short text. */
    private function runner(): TaskRunner
    {
        $record = function (TaskNode $node): NodeResult {
            $this->ran[] = $node->id;

            return NodeResult::ok('Done: '.$node->capability->value);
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

    /**
     * @param array<string, mixed> $options
     */
    private function context(array $options, string $language = 'en'): NodeContext
    {
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn('Put this in my calendar and mail it to me');
        $message->method('getFileText')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection());

        return new NodeContext($message, [], 1, ['language' => $language], $options);
    }
}
