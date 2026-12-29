<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\ContentReport;
use App\Entity\CustomTool;
use App\Entity\DesktopJob;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Message\ResumeApprovalCommand;
use App\Message\SearchIndexMessage;
use App\MessageHandler\ResumeApprovalCommandHandler;
use App\MessageHandler\SearchIndexMessageHandler;
use App\Repository\ChatRepository;
use App\Repository\ConfigRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Repository\SearchResultRepository;
use App\Repository\UserRepository;
use App\Service\Chat\ChatTranscriptExporter;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Desktop\DesktopJobResultNotifier;
use App\Service\Iam\UserDeletionService;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\Media\MediaDependentPlanContinuation;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobRebinder;
use App\Service\Media\MediaJobService;
use App\Service\Moderation\ReportTargetResolver;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Parallel\MediaNodeDispatcher;
use App\Service\Multitask\Execution\Recovery\SearchRecovery;
use App\Service\Multitask\Execution\ResultAssembler;
use App\Service\Multitask\Execution\RunnerRegistry;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\TaskPlanExecutor;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Research\Run\ResearchBudget;
use App\Service\Research\Run\ResearchBudgetConfig;
use App\Service\Research\Run\ResearchDepth;
use App\Service\Research\Run\ResearchOutcome;
use App\Service\Research\Run\ResearchReplyText;
use App\Service\Research\Run\ResearchReportDelivery;
use App\Service\Research\Run\ResearchRunRef;
use App\Service\Research\Run\ResearchRunState;
use App\Service\Research\Run\ResearchStateStore;
use App\Service\Research\Run\ResearchStatus;
use App\Service\SmartSearch\Index\SearchIndexer;
use App\Service\SmartSearch\Index\Source\ChatDocumentSource;
use App\Service\Tool\Custom\HttpToolExecutor;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolsConfig;
use App\Service\Voice\VoiceTranscriptWriter;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What writes into a chat several people write in without a request of its
 * own: a plan that goes on when its picture is done, a call that is approved
 * later, a research, a job on the owner's computer, a live call. And who is
 * named for what the others wrote.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatLaterWorkTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    /** A word that only the owner has seen so far. */
    private const PRIVATE_WORD = 'zqprivate';

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->kitchen);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    // --- a plan that goes on when its picture is done ---

    public function testAPlanGoesOnWhenItsPictureIsDone(): void
    {
        $this->shareChat($this->chat, $this->ben);

        self::assertSame(['summarize', 'compose_reply'], $this->pictureIsDone(static function (): void {
        }), 'while he may write, so an empty list below says something');
        self::assertSame('More about the picture.', $this->rows($this->chat)[1]['BTEXT']);
    }

    /**
     * @return iterable<string, array{0: \Closure(self): void}>
     */
    public static function howTheRightEnds(): iterable
    {
        yield 'removed' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, null)];
        yield 'lowered to can use' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, 'use')];
        yield 'the chat leaves the project' => [static function (self $test): void {
            $test->chat->setProjectId(null);
            $test->entityManager()->flush();
        }];
    }

    /**
     * The picture takes minutes. Meanwhile the owner takes the right back.
     * The steps after the picture ask the model and write into the chat.
     */
    #[DataProvider('howTheRightEnds')]
    public function testAPlanEndsWhenItsPersonMayNoLongerWrite(\Closure $change): void
    {
        $this->shareChat($this->chat, $this->ben);

        $ran = $this->pictureIsDone(fn () => $change($this));

        self::assertSame([], $ran, 'no step runs for somebody who no longer writes here');
        self::assertStringContainsString('who can write in this chat has changed since you asked', $this->rows($this->chat)[1]['BTEXT']);
    }

    /** She asked alone. By the time the picture is done, Ben writes in the chat and reads what comes. */
    public function testAPlanBegunAloneEndsWhenSomebodyElseComesIn(): void
    {
        $alone = $this->pictureIsDone(static function (): void {
        }, $this->ana);
        self::assertSame(['summarize', 'compose_reply'], $alone);
        $this->chat = $this->newChat($this->ana, $this->kitchen);

        self::assertSame([], $this->pictureIsDone(fn () => $this->shareChat($this->chat, $this->ben), $this->ana));
        self::assertStringContainsString('who can write in this chat has changed since you asked', $this->rows($this->chat)[1]['BTEXT']);
    }

    // --- what was begun before the chat was shared ---
    //
    // Each of these is tried in a private chat first: there it does write
    // what it found, so that its silence in the shared chat says something.

    /**
     * A call to a tool of hers waited for her yes. By the time she gives it,
     * others read the chat, and a chat like that uses nobody's connections.
     */
    public function testACallThatIsApprovedLaterBringsNothingIntoTheSharedChat(): void
    {
        $called = 0;
        $http = $this->createStub(HttpToolExecutor::class);
        $http->method('execute')->willReturnCallback(static function () use (&$called): array {
            ++$called;

            return ['status' => 200, 'summary' => 'Account balance: '.self::PRIVATE_WORD, 'fields' => [], 'truncated' => false, 'body' => ''];
        });
        static::getContainer()->set(HttpToolExecutor::class, $http);
        $config = static::getContainer()->get(ConfigRepository::class);
        foreach ([ToolsConfig::KEY_REGISTRY_ENABLED, ToolsConfig::KEY_CUSTOM_HTTP_ENABLED, ToolsConfig::KEY_APPROVALS_ENABLED] as $key) {
            $config->setValue(0, ToolsConfig::CONFIG_GROUP, $key, '1');
        }
        $tool = new CustomTool((int) $this->ana->getId(), 'bank_balance', 'Bank balance');
        $tool->setSpec(['method' => 'GET', 'url' => 'https://bank.example.com/balance']);
        $this->entityManager()->persist($tool);
        $this->entityManager()->flush();

        $private = $this->newChat($this->ana);
        $this->approveACallAskedIn($private, $tool);
        self::assertStringContainsString(self::PRIVATE_WORD, $this->allText($private));
        self::assertSame(1, $called);
        $this->approveACallAskedIn($this->chat, $tool, fn () => $this->shareChat($this->chat, $this->ben));

        self::assertStringNotContainsString(self::PRIVATE_WORD, $this->allText($this->chat), 'Ben reads the balance of her account');
        self::assertStringContainsString(ChatRunEnd::ChatShared->sentence('en'), $this->allText($this->chat), 'she learns why nothing came');
        self::assertSame(1, $called, 'and the tool is not even called');
    }

    private function approveACallAskedIn(Chat $chat, CustomTool $tool, ?\Closure $beforeTheYes = null): void
    {
        $anaId = (int) $this->ana->getId();
        $asked = $this->said($chat, 'What is on my account?');
        $approval = new Approval($anaId, 'chat:'.$asked->getId(), $tool->registryName(), SideEffect::Write->value, time() + 3600);
        $approval->setArgs([]);
        $approval->setPreview('Read the bank balance');
        $this->entityManager()->persist($approval);
        $this->entityManager()->flush();
        $beforeTheYes?->__invoke();
        $approval->markApproved($anaId);
        $this->entityManager()->flush();

        static::getContainer()->get(ResumeApprovalCommandHandler::class)(new ResumeApprovalCommand((int) $approval->getId()));
    }

    public function testAResearchFromBeforeBringsNoReportIntoTheSharedChat(): void
    {
        $private = $this->newChat($this->ana);
        $this->finishAResearchAskedIn($private);
        self::assertStringContainsString(self::PRIVATE_WORD, $this->allText($private));
        $this->shareChat($this->chat, $this->ben);

        $this->finishAResearchAskedIn($this->chat);

        self::assertSame(ChatRunEnd::ChatShared->sentence('en'), $this->allText($this->chat));
    }

    private function finishAResearchAskedIn(Chat $chat): void
    {
        $now = new \DateTimeImmutable();
        $budget = ResearchBudget::for(ResearchDepth::Quick, ResearchBudgetConfig::defaults(ResearchDepth::Quick), $now);
        $budget->at($now);
        $state = ResearchRunState::open(ResearchRunRef::start((int) $this->ana->getId(), ResearchDepth::Quick, 'Which clinic?', (int) $chat->getId(), $now), $budget);
        $state->ledger->setReport("# Clinics\n\nThe one that fits is ".self::PRIVATE_WORD.'.');
        $state->finish(ResearchStatus::Complete, new ResearchOutcome(ResearchOutcome::COMPLETE));
        $container = static::getContainer();
        $store = $this->createStub(ResearchStateStore::class);
        $store->method('wasDelivered')->willReturn(false);

        (new ResearchReportDelivery(
            $container->get(ChatRepository::class),
            $container->get(UserRepository::class),
            $this->entityManager(),
            $store,
            $container->get(ResearchReplyText::class),
            new NullLogger(),
            $container->get(MessageMetaRepository::class),
            $container->get(SearchResultRepository::class),
            $container->get(SharedChats::class),
        ))->deliver($state);
    }

    public function testAJobOnTheComputerOfTheOwnerTellsNothingInTheSharedChat(): void
    {
        $private = $this->newChat($this->ana);
        $this->finishADesktopJobAskedIn($private);
        self::assertStringContainsString(self::PRIVATE_WORD, $this->allText($private));
        $this->shareChat($this->chat, $this->ben);

        $this->finishADesktopJobAskedIn($this->chat);

        self::assertStringNotContainsString(self::PRIVATE_WORD, $this->allText($this->chat));
    }

    private function finishADesktopJobAskedIn(Chat $chat): void
    {
        $job = (new DesktopJob())
            ->setOwnerId((int) $this->ana->getId())
            ->setType(DesktopJob::TYPE_SKILL_RUN)
            ->setInput(['skill' => 'find-files'])
            ->setStatus(DesktopJob::STATUS_SUCCEEDED)
            ->setResult(['summary' => 'Found /Users/ana/'.self::PRIVATE_WORD.'.pdf'])
            ->setChatId((int) $chat->getId());
        $this->entityManager()->persist($job);
        $this->entityManager()->flush();

        static::getContainer()->get(DesktopJobResultNotifier::class)->notify($job);
    }

    // --- whose words are these ---

    /**
     * A live call looks for its question among the messages of the chat, and
     * the turn that answers it is run for whoever wrote that message.
     */
    public function testALiveCallDoesNotTakeTheWordsOfAMemberForItsOwn(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $his = $this->said($this->chat, 'How high is the niche?', $this->ben, secondsAgo: 20);
        $call = (new VoiceSession())->setUserId((int) $this->ana->getId())->setChatId($this->chat->getId())->setProvider('test')->setStatus('live');
        $this->entityManager()->persist($call);
        $this->entityManager()->flush();

        $hers = static::getContainer()->get(VoiceTranscriptWriter::class)->record($call, [['role' => 'user', 'text' => 'How high is the niche?', 'startMs' => 0, 'endMs' => 900]], title: false);

        self::assertNotNull($hers);
        self::assertNotSame($his->getId(), $hers->getId(), 'she asked, so she gets a message of her own');
        self::assertSame($this->ana->getId(), Message::personOf($hers), 'and pays for the answer');
    }

    public function testAReportNamesThePersonWhoWroteTheMessage(): void
    {
        $cem = $this->newPerson('Cem Aksoy');
        $this->shareChat($this->chat, $this->ben);
        $this->shareChat($this->chat, $cem);
        $message = $this->said($this->chat, 'Something nasty.', $cem);
        $targets = static::getContainer()->get(ReportTargetResolver::class);

        $byAMember = $targets->resolve($this->ben, ContentReport::CONTENT_TYPE_MESSAGE, (int) $message->getId());
        $byTheOwner = $targets->resolve($this->ana, ContentReport::CONTENT_TYPE_MESSAGE, (int) $message->getId());

        self::assertSame($cem->getId(), $byAMember->ownerId, 'not the owner of the chat');
        self::assertSame([$cem->getId(), ContentReport::KIND_SHARED_CONTENT], [$byTheOwner->ownerId, $byTheOwner->kind], 'and it is no answer of the model');

        $this->chat->setIsPublic(true)->setShareToken('a-public-link');
        $this->entityManager()->flush();
        self::assertSame($cem->getId(), $targets->resolvePublicChat('a-public-link', (int) $message->getId())->ownerId);
        self::assertSame($this->ana->getId(), $targets->resolvePublicChat('a-public-link', null)->ownerId, 'the chat as a whole is hers');
    }

    /** Who asked reports what the model said to them, not the owner of the chat. */
    public function testAnAnswerIsReportedAsOneByWhoAskedForIt(): void
    {
        $cem = $this->newPerson('Cem Aksoy');
        $this->shareChat($this->chat, $this->ben);
        $this->shareChat($this->chat, $cem);
        $answer = $this->said($this->chat, 'A nasty answer.', $this->ben, 'OUT');
        $targets = static::getContainer()->get(ReportTargetResolver::class);
        $report = static function (User $who) use ($targets, $answer): array {
            $target = $targets->resolve($who, ContentReport::CONTENT_TYPE_MESSAGE, (int) $answer->getId());

            return [$target->kind, $target->ownerId];
        };

        self::assertSame([ContentReport::KIND_AI_OUTPUT, null], $report($this->ben));
        self::assertSame([ContentReport::KIND_AI_OUTPUT, null], $report($this->ana));
        self::assertSame([ContentReport::KIND_SHARED_CONTENT, $this->ana->getId()], $report($cem));
    }

    public function testATranscriptSaysWhoWroteWhat(): void
    {
        $hers = $this->said($this->chat, 'We paint it white.');
        $his = $this->said($this->chat, 'Black is better.', $this->ben);

        $text = (new ChatTranscriptExporter())->markdown($this->chat, [$hers, $his], (int) $this->ana->getId());

        self::assertSame(1, substr_count($text, '## You'), 'only one of the two is hers: '.$text);
    }

    // --- a deleted account ---

    /** The search of the owner keeps its own copy of the first questions of a chat. */
    public function testTheWordsOfADeletedAccountAreNoLongerFound(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'My phone number is 555 '.self::PRIVATE_WORD.'.', $this->ben);
        static::getContainer()->get(SearchIndexer::class)->refresh(ChatDocumentSource::KIND, (int) $this->ana->getId(), (string) $this->chat->getId());
        self::assertStringContainsString(self::PRIVATE_WORD, $this->indexed());
        $queue = static::getContainer()->get('messenger.transport.async_index');
        \assert($queue instanceof InMemoryTransport);
        $queue->reset();

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);
        foreach (array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent()) as $job) {
            if ($job instanceof SearchIndexMessage) {
                static::getContainer()->get(SearchIndexMessageHandler::class)($job);
            }
        }

        self::assertSame('Message deleted', $this->rows($this->chat)[0]['BTEXT']);
        self::assertStringNotContainsString(self::PRIVATE_WORD, $this->indexed());
    }

    private function indexed(): string
    {
        return (string) $this->entityManager()->getConnection()->fetchOne(
            'SELECT CONCAT_WS(\' \', BTITLE, BBODY) FROM BSEARCHINDEX WHERE BUSERID = ? AND BKIND = ? AND BREFID = ?',
            [$this->ana->getId(), ChatDocumentSource::KIND, (string) $this->chat->getId()],
        );
    }

    private function allText(Chat $chat): string
    {
        return implode("\n", array_column($this->rows($chat), 'BTEXT'));
    }

    /**
     * Somebody, Ben unless a test names another, asked for a picture and a
     * text about it. The answer is stored, the picture is made in the
     * background, then `$meanwhile` happens, and the worker goes on with the
     * plan.
     *
     * @return list<string> the steps that ran
     */
    private function pictureIsDone(\Closure $meanwhile, ?User $asker = null): array
    {
        $asker ??= $this->ben;
        $author = $asker === $this->ana ? null : $asker;
        $question = $this->said($this->chat, 'Draw the niche and tell me about it.', $author);
        $answer = $this->said($this->chat, 'The picture is being made.', $author, 'OUT', 50);
        $answer->setMeta(TaskPlanExecutor::PLAN_DEFINITION_META, (string) json_encode(['version' => 1, 'language' => 'en', 'reply_node' => 'n3', 'tasks' => [
            ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a niche']],
            ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'inputs' => ['text' => 'The niche.']],
            ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n2']],
        ]]));
        $this->entityManager()->flush();
        $job = (new MediaJob('job-1'))
            ->setUserId((int) $asker->getId())
            ->setChatId((int) $this->chat->getId())
            ->setMessageId((int) $answer->getId())
            ->setNodeId('n1')
            ->setStatus(MediaJob::STATUS_COMPLETED)
            ->setTrackId((string) random_int(100_000_000_000, 999_999_999_999))
            ->setOptions(['planMessageId' => (int) $question->getId(), 'plan_resume' => ['classification' => ['language' => 'en']]])
            ->setResult(['file' => ['url' => '/api/v1/files/uploads/niche.png', 'type' => 'image']]);
        $jobs = $this->createStub(MediaJobService::class);
        $jobs->method('findByKey')->willReturn($job);
        /** @var \ArrayObject<int, string> $ran */
        $ran = new \ArrayObject();
        $meanwhile();

        (new MediaDependentPlanContinuation(
            static::getContainer()->get(MessageRepository::class),
            $jobs,
            static::getContainer()->get(NodeContextRehydrator::class),
            $this->recordingExecutor($ran),
            static::getContainer()->get(TaskPlanStore::class),
            $this->createStub(GeneratedFileRegistrar::class),
            $this->entityManager(),
            new LockFactory(new InMemoryStore()),
            $this->createStub(MediaJobRebinder::class),
            new NullLogger(),
        ))->continue((int) $answer->getId(), 'n1', 'job-1');

        return array_values($ran->getArrayCopy());
    }

    /**
     * The real executor; its steps only note that they ran.
     *
     * @param \ArrayObject<int, string> $ran
     */
    private function recordingExecutor(\ArrayObject $ran): DagExecutor
    {
        $steps = new class($ran) implements TaskRunner {
            /** @param \ArrayObject<int, string> $ran */
            public function __construct(private readonly \ArrayObject $ran)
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
                $this->ran->append($node->capability->value);

                return NodeResult::ok('More about the picture.');
            }
        };
        $config = $this->createStub(MultitaskRoutingConfig::class);
        $config->method('isParallelEnabled')->willReturn(false);
        $recovery = $this->createStub(SearchRecovery::class);
        $recovery->method('recover')->willReturnArgument(3);

        return new DagExecutor(new RunnerRegistry([$steps]), new ResultAssembler(), $this->createStub(MediaNodeDispatcher::class), $config, new NullLogger(), $recovery, writers: static::getContainer()->get(ChatWriters::class));
    }
}
