<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command\Eval;

use App\Command\Eval\ProjectBoardBench;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Board\ProjectBoardCall;
use App\Service\Project\Board\ProjectBoardUndo;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bench behind the board eval (Gate G14 to Gate G17): a turn of the
 * corpus goes through the real writer and the real undo, and the database
 * is as it was afterwards.
 */
final class ProjectBoardBenchTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const TURN = [
        'id' => 'bench-1',
        'board' => [
            ['kind' => 'date', 'state' => 'open', 'title' => 'Measuring', 'start' => '2026-12-22T10:00'],
            ['kind' => 'task', 'state' => 'open', 'title' => 'Order the tiles', 'due' => '2026-12-21'],
        ],
        'message' => "The measuring is now on Wednesday at 9. I'll call the painter on Monday. The tiles are ordered, I think.",
        'answer' => 'Good.',
    ];

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testATurnGoesThroughTheWriterAndTheUndoAndLeavesNothingBehind(): void
    {
        $userId = (int) $this->newUser('board-bench')->getId();
        $rows = $this->rows();
        $reply = json_encode(['items' => [
            ['op' => 'update', 'kind' => 'date', 'ref' => 1, 'said' => 'stated', 'from' => 'message', 'quote' => 'The measuring is now on Wednesday at 9', 'start' => '2026-12-23T09:00'],
            ['op' => 'add', 'kind' => 'task', 'ref' => null, 'said' => 'stated', 'from' => 'message', 'quote' => "I'll call the painter on Monday", 'title' => 'Call the painter', 'due' => '2026-12-21'],
            ['op' => 'done', 'kind' => 'task', 'ref' => 2, 'said' => 'hedged', 'from' => 'message', 'quote' => 'The tiles are ordered, I think'],
        ]], \JSON_THROW_ON_ERROR);

        $result = $this->bench()->apply($userId, 'New kitchen', self::TURN, new \DateTimeZone('Europe/Berlin'), $reply);

        self::assertSame(['updated', 'added', 'suggested'], array_column($result['found'], 'action'));
        self::assertSame([1, null, 2], array_column($result['found'], 'ref'));
        self::assertSame(['2026-12-23', '09:00'], [$result['found'][0]['day'], $result['found'][0]['time']]);
        self::assertSame(['Call the painter', '2026-12-21', null], [$result['found'][1]['title'], $result['found'][1]['day'], $result['found'][1]['time']]);
        self::assertTrue($result['undone'], 'Undo puts the board of the turn back exactly');
        self::assertSame($rows, $this->rows(), 'the bench leaves no project, item or log row');
    }

    public function testAnAnswerThatChangesNothingHasNothingToUndo(): void
    {
        $userId = (int) $this->newUser('board-bench')->getId();

        self::assertSame(['found' => [], 'undone' => null], $this->bench()->apply($userId, 'New kitchen', self::TURN, new \DateTimeZone('Europe/Berlin'), '{"items": []}'));
        self::assertSame(['found' => [], 'undone' => null], $this->bench()->apply($userId, 'New kitchen', self::TURN, new \DateTimeZone('Europe/Berlin'), null));
    }

    public function testTheModelIsAskedWithThePromptOfAProjectChatAtTheCorpusTime(): void
    {
        $owner = $this->newUser('board-bench');
        $call = $this->createMock(ProjectBoardCall::class);
        $call->expects(self::once())->method('priced')->willReturnCallback(function ($user, string $instruction, string $prompt, ?int $modelId): array {
            self::assertStringContainsString('Today: Friday, 2026-12-18, 13:00 (Europe/Berlin)', $prompt);
            self::assertStringContainsString('#1 · date', $prompt);
            self::assertStringContainsString('#2 · task', $prompt);
            self::assertStringContainsString("I'll call the painter on Monday", $prompt);
            self::assertSame(42, $modelId);

            return ['content' => '{"items": []}', 'cost' => 0.0004];
        });

        $asked = $this->bench($call)->ask($owner, 'New kitchen', self::TURN, new \DateTimeImmutable('2026-12-18T12:00:00+00:00'), new \DateTimeZone('Europe/Berlin'), 42);

        self::assertSame(['reply' => '{"items": []}', 'cost' => 0.0004], $asked);
    }

    private function bench(?ProjectBoardCall $call = null): ProjectBoardBench
    {
        $container = static::getContainer();

        return new ProjectBoardBench(
            $call ?? $container->get(ProjectBoardCall::class),
            $container->get(ProjectBoardWriter::class),
            $container->get(ProjectBoardUndo::class),
            $container->get(ProjectItemRepository::class),
            $container->get(ProjectItemInput::class),
            $container->get(ProjectItemChanger::class),
            $this->em,
        );
    }

    /**
     * @return list<int>
     */
    private function rows(): array
    {
        return array_map(
            fn (string $table): int => (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table),
            ['BPROJECTS', 'BPROJECTITEMS', 'BPROJECTITEMLOG'],
        );
    }
}
