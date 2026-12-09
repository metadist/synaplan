<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\Model;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Message\ContinueSavedTaskAfterResearch;
use App\Repository\ConfigRepository;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Research\Run\MessengerResearchUnitBus;
use App\Service\Research\Run\ResearchConfig;
use App\Service\Research\Run\ResearchStateStore;
use App\Service\Research\Run\ResearchUnitBus;
use App\Service\SavedTask\SavedTaskService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A Saved Task step that starts a research run waits for the report and
 * goes on once the run ends, as it does in production: the task pauses
 * first, the research finishes later in its own units, and the hand-over
 * travels through the queue to the task.
 *
 * The test env runs research steps at once, so they are held until the
 * task has paused. The search, the pages and the model are the fixtures of
 * the research integration tests.
 */
final class ResearchStepHandOverTest extends KernelTestCase
{
    use SavedTaskRunFixtures;

    private const QUESTION = 'eu artificial intelligence act';
    private const FIXTURE_TEXT = 'Article 53 of Regulation 2024/1689';
    private const QUEUE = 'async_ai_high';

    private ?User $owner = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        if (null !== $this->owner) {
            // Research runs live in Redis, outside the rolled-back transaction.
            static::getContainer()->get(ResearchStateStore::class)->deleteUser((int) $this->owner->getId());
        }
        parent::tearDown();
    }

    public function testTheTaskWaitsForTheReportAndRunsTheNextStepOnce(): void
    {
        $this->owner = $this->researchingOwner();
        $units = $this->holdResearchUnits();
        $task = $this->taskWithSteps($this->owner, 'Research and mail', [
            ['id' => 'n1', 'capability' => 'research', 'depends_on' => [], 'inputs' => [], 'params' => ['question' => self::QUESTION, 'depth' => 'quick']],
            ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text'], 'params' => []],
        ], 'n1');

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus(), (string) $run->getError());
        self::assertSame('n1', $run->getWaitingNode());
        self::assertEmailCount(0);
        self::assertGreaterThan(0, $units->held(), 'The research ran inside the task run, so nothing waited for it.');

        $units->release();
        $handOver = $this->queued(ContinueSavedTaskAfterResearch::class);
        self::assertCount(1, $handOver, 'The end of the research did not queue the hand-over to the task.');

        $this->deliver($handOver[0]);
        $run = $this->freshRun($run);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailTextBodyContains($mail, self::FIXTURE_TEXT, 'The step after the research did not get the report.');

        $this->deliver($handOver[0]);
        self::assertEmailCount(1, null, 'A second delivery of the hand-over ran the next step again.');
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->freshRun($run)->getStatus());
    }

    public function testATaskThatMailsItsResultMailsTheReportOnceTheResearchEnds(): void
    {
        $this->owner = $this->researchingOwner();
        $units = $this->holdResearchUnits();
        $task = $this->taskWithSteps($this->owner, 'Research and report', [
            ['id' => 'n1', 'capability' => 'research', 'depends_on' => [], 'inputs' => [], 'params' => ['question' => self::QUESTION, 'depth' => 'quick']],
        ], 'n1');
        static::getContainer()->get(SavedTaskService::class)->update($task, ['delivery' => 'email']);

        $run = $this->runTask($task);
        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus(), (string) $run->getError());
        self::assertEmailCount(0);
        self::assertGreaterThan(0, $units->held());

        $units->release();
        $handOver = $this->queued(ContinueSavedTaskAfterResearch::class);
        self::assertCount(1, $handOver);
        $this->deliver($handOver[0]);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->freshRun($run)->getStatus());
        self::assertEmailCount(1, null, 'The task chose email, but the report did not arrive by mail.');
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', $this->owner->getMail());
        self::assertEmailTextBodyContains($mail, self::FIXTURE_TEXT);

        $this->deliver($handOver[0]);
        self::assertEmailCount(1, null, 'A second delivery of the hand-over mailed the report again.');
    }

    public function testATaskWithoutStepsGoesOnWithTheResearchItsPlanStarted(): void
    {
        $this->owner = $this->researchingOwner();
        $units = $this->holdResearchUnits();
        $task = $this->taskWithoutSteps($this->owner, 'Researchstep: '.self::QUESTION);
        static::getContainer()->get(SavedTaskService::class)->update($task, ['delivery' => 'email']);

        $run = $this->runTask($task);
        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus(), (string) $run->getError());
        self::assertSame('n1', $run->getWaitingNode(), 'The planner did not give the task a research step.');
        self::assertGreaterThan(0, $units->held());

        $units->release();
        $handOver = $this->queued(ContinueSavedTaskAfterResearch::class);
        self::assertCount(1, $handOver);
        $this->deliver($handOver[0]);

        $run = $this->freshRun($run);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertEmailCount(1, null, 'The report of a task without steps did not arrive by mail.');
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailTextBodyContains($mail, self::FIXTURE_TEXT);
    }

    /** Research is on, also for saved tasks, and the test model answers every research step. */
    private function researchingOwner(): User
    {
        $owner = $this->taskOwner('research-step');
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, ResearchConfig::GROUP, ResearchConfig::ENABLED, '1');
        $config->setValue((int) $owner->getId(), MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_RESEARCH_ENABLED, '1');
        $model = (new Model())
            ->setService('test')
            ->setName('test-model-research')
            ->setTag('chat')
            ->setProviderId('test-model')
            ->setSelectable(0)
            ->setActive(1)
            ->setJson([]);
        $this->em->persist($model);
        $this->em->flush();
        foreach (['CHAT', 'SORT'] as $slot) {
            $config->setValue((int) $owner->getId(), 'DEFAULTMODEL', $slot, (string) $model->getId());
        }

        return $owner;
    }

    /** A task with no steps of its own: the planner plans every run from its instruction. */
    private function taskWithoutSteps(User $owner, string $instruction): SavedTask
    {
        $prompt = new Prompt();
        $prompt->setOwnerId((int) $owner->getId());
        $prompt->setLanguage('en');
        $prompt->setTopic('task-'.bin2hex(random_bytes(4)));
        $prompt->setShortDescription('Research by the planner');
        $prompt->setPrompt($instruction);
        $this->em->persist($prompt);
        $this->em->flush();

        $task = new SavedTask((int) $owner->getId(), (int) $prompt->getId(), 'Research by the planner');
        $this->em->persist($task);
        $this->em->flush();

        return $task;
    }

    private function holdResearchUnits(): HeldResearchUnits
    {
        $held = new HeldResearchUnits(new MessengerResearchUnitBus(static::getContainer()->get(MessageBusInterface::class)));
        static::getContainer()->set(ResearchUnitBus::class, $held);

        return $held;
    }

    /**
     * @param class-string $class
     *
     * @return list<Envelope>
     */
    private function queued(string $class): array
    {
        $transport = static::getContainer()->get('messenger.transport.'.self::QUEUE);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(
            [...$transport->getSent()],
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof $class,
        ));
    }

    /** What the worker does with a message it takes from the queue. */
    private function deliver(Envelope $envelope): void
    {
        static::getContainer()->get(MessageBusInterface::class)->dispatch($envelope->with(new ReceivedStamp(self::QUEUE)));
        $this->em->clear();
    }

    private function freshRun(SavedTaskRun $run): SavedTaskRun
    {
        $this->em->clear();
        $fresh = $this->em->find(SavedTaskRun::class, $run->getId());
        self::assertInstanceOf(SavedTaskRun::class, $fresh);

        return $fresh;
    }
}
