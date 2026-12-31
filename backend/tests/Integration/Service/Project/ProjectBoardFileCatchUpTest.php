<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Message\ReadProjectFileForBoard;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectItemRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Project\Board\ProjectBoardFileCatchUp;
use App\Service\Project\Board\ProjectBoardFileDispatcher;
use App\Service\Project\Board\ProjectBoardFileWriter;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemLimit;
use App\Service\Project\ProjectCurrency;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectFileSight;
use App\Service\Project\Sharing\ProjectPrivacy;
use App\Service\RateLimitService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Opening a project brings every file its board has not read into the
 * queue, once, and says what is still open.
 */
final class ProjectBoardFileCatchUpTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private ProjectFileRepository $rows;
    private User $owner;
    private Project $project;

    /** @var list<int> the IDs of the files that were queued */
    private array $queued = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->rows = static::getContainer()->get(ProjectFileRepository::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('board-catch-up');
        $this->project = $this->newProject($this->owner);
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testFilesFromBeforeTheBoardAreQueuedOnceTheNewestFirst(): void
    {
        $old = $this->newProjectFile($this->project, 'old.pdf');
        $withoutRow = $this->newProjectFile($this->project, 'from-a-mail.pdf', withRow: false);
        $read = $this->newProjectFile($this->project, 'read.pdf');
        $this->row($read)->finishBoardRead('abc');
        $notIndexed = $this->newProjectFile($this->project, 'broken.pdf');
        $notIndexed->setVectorState(File::VECTOR_STATE_FAILED, 'down');
        $made = $this->newProjectFile($this->project, 'made.pdf', withRow: false);
        $this->em->persist(new ProjectFile((int) $made->getId(), (int) $this->project->getId(), ProjectFile::ORIGIN_MADE, (int) $this->owner->getId()));
        $this->newProjectFile($this->newProject($this->owner, 'Garden'), 'elsewhere.pdf');
        $this->em->flush();

        self::assertSame(['reading' => 2, 'waiting' => 0, 'waitsFor' => null], $this->open());
        self::assertSame([$withoutRow->getId(), $old->getId()], $this->queued);
        self::assertSame((int) $this->owner->getId(), $this->row($withoutRow)->getAddedBy());

        self::assertSame(['reading' => 2, 'waiting' => 0, 'waitsFor' => null], $this->open());
        self::assertSame([], $this->queued, 'what is queued is not queued again');
    }

    public function testNothingIsQueuedWhileTheBoardIsOffForThePersonWhoAddedTheFile(): void
    {
        $this->newProjectFile($this->project, 'old.pdf');

        self::assertSame(['reading' => 0, 'waiting' => 0, 'waitsFor' => null], $this->open(boardOn: false));
        self::assertSame([], $this->queued);
    }

    public function testAMessageThatGotLostIsSentAgain(): void
    {
        $file = $this->newProjectFile($this->project, 'old.pdf');
        $this->row($file)->setBoardQueued(time() - 13 * 3600);

        $this->open();

        self::assertSame([$file->getId()], $this->queued);
    }

    public function testAFileSaysWhatItWaitsForAndGoesOnOnceTheObstacleIsGone(): void
    {
        $budget = $this->newProjectFile($this->project, 'a.pdf');
        $this->row($budget)->setBoardQueued(time(), 'budget');
        $model = $this->newProjectFile($this->project, 'b.pdf');
        $this->row($model)->setBoardQueued(time(), 'model');
        $this->em->flush();

        self::assertSame(['reading' => 0, 'waiting' => 2, 'waitsFor' => 'budget'], $this->open(budget: false));
        self::assertSame([], $this->queued);

        self::assertSame(['reading' => 1, 'waiting' => 1, 'waitsFor' => 'model'], $this->open());
        self::assertSame([$budget->getId()], $this->queued);
    }

    public function testRemovingAnItemOfAFullProjectBringsItsFilesBack(): void
    {
        $file = $this->newProjectFile($this->project, 'a.pdf');
        $this->row($file)->setBoardQueued(time(), 'full');
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $this->project->getId(), 'note', 'open', 'One', 'manual', (int) $this->owner->getId());
        $this->em->persist($item);
        $this->em->flush();

        self::assertSame(['reading' => 0, 'waiting' => 1, 'waitsFor' => 'full'], $this->open(maxItems: 1));
        self::assertSame([], $this->queued);

        $item->setState(ProjectItem::STATE_DROPPED);
        $this->em->flush();
        self::assertSame(['reading' => 1, 'waiting' => 0, 'waitsFor' => null], $this->open(maxItems: 1));
        self::assertSame([$file->getId()], $this->queued);
    }

    /** @return array{reading: int, waiting: int, waitsFor: string|null} */
    private function open(bool $boardOn = true, bool $budget = true, int $maxItems = 1000): array
    {
        $this->queued = [];
        $container = static::getContainer();
        $access = $this->createStub(ProjectsAccess::class);
        $access->method('allowsBoardOwner')->willReturn($boardOn);
        $rates = $this->createStub(RateLimitService::class);
        $rates->method('checkCostBudget')->willReturn(['allowed' => $budget]);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => 'MAX_ITEMS' === $setting ? (string) $maxItems : null);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            self::assertInstanceOf(ReadProjectFileForBoard::class, $message);
            $this->queued[] = $message->fileId;

            return new Envelope($message);
        });
        $items = $container->get(ProjectItemRepository::class);

        return (new ProjectBoardFileCatchUp(
            $this->rows,
            $container->get(FileRepository::class),
            $container->get(UserRepository::class),
            $container->get(ProjectFileRows::class),
            $access,
            $rates,
            new ProjectBoardFileWriter($items, new ProjectItemInput(), new ProjectItemChanger($items), new ProjectItemLimit($items, new ProjectsConfig($config)), $this->em, $container->get(ProjectCurrency::class), $container->get(ProjectPrivacy::class)),
            new ProjectBoardFileDispatcher($access, $this->rows, $bus, $this->em, new NullLogger(), $container->get(ProjectRepository::class)),
            new LockFactory(new InMemoryStore()),
            $container->get(ProjectFileSight::class),
        ))->opened($this->project, (int) $this->owner->getId());
    }

    private function row(File $file): ProjectFile
    {
        $row = $this->rows->findInProject((int) $this->project->getId(), (int) $file->getId());
        self::assertInstanceOf(ProjectFile::class, $row);

        return $row;
    }
}
