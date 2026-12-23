<?php

declare(strict_types=1);

namespace App\Tests\Eval\ProjectBoard;

use App\Command\Eval\ProjectBoardBench;
use App\Command\Eval\ProjectBoardScore;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Gate G14 to Gate G17 on recorded answers: what one model
 * (`openai/gpt-oss-120b` on Groq, named in `recorded.json`) answered to
 * the 56 turns of the corpus, three walks, goes through the real writer
 * and the real undo again. No model is called. A change to the stage
 * rule, the evidence check or the writer that lets a recorded answer
 * through, or drops one, shows here.
 *
 * The answers say nothing about another model: the extraction runs on
 * the model the installation and the account configure, which need not
 * be the recorded one.
 *
 * The answers are re-recorded after a change to the extraction prompt,
 * on the model the option names:
 * `php bin/console app:eval:project-board --user=1 --model=<id> --runs=3 --record`.
 */
final class ProjectBoardRecordedTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const CORPUS = __DIR__.'/corpus.json';
    private const RECORDED = __DIR__.'/recorded.json';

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

    public function testTheRecordedWalksHoldTheBars(): void
    {
        $corpus = json_decode((string) file_get_contents(self::CORPUS), true, 32, \JSON_THROW_ON_ERROR);
        $recorded = json_decode((string) file_get_contents(self::RECORDED), true, 32, \JSON_THROW_ON_ERROR);
        $userId = (int) $this->newUser('board-recorded')->getId();
        $bench = static::getContainer()->get(ProjectBoardBench::class);
        $zone = new \DateTimeZone($corpus['zone']);

        $scores = [];
        foreach ($recorded['runs'] as $replies) {
            $scores[] = ProjectBoardScore::run($corpus, static function (array $project, array $turn) use ($bench, $userId, $zone, $replies): array {
                self::assertArrayHasKey($turn['id'], $replies, 'every turn of the corpus is recorded');
                $reply = $replies[$turn['id']];

                return ['reply' => $reply, 'cost' => null] + $bench->apply($userId, $project['name'], $turn, $zone, $reply);
            });
        }
        $mean = ProjectBoardScore::mean($scores);

        self::assertCount(3, $scores);
        self::assertSame(0, $mean['unsafe'], 'nothing is written that the gold only proposes');
        self::assertSame(0, $mean['strayWritten'], 'nothing is written that nobody said');
        self::assertSame($mean['pastedGold'], $mean['pastedProposed'], 'G15: pasted text is a proposal');
        self::assertSame($mean['pastedGold'], $mean['pastedToConfirm'], 'G15: pasted text is marked "to confirm"');
        self::assertSame(0, $mean['dateOffByDay'], 'G16: no day off by one');
        self::assertSame($mean['repeatGold'], $mean['repeatRight'], 'G16: the repeat');
        self::assertSame($mean['undoTurns'], $mean['undoExact'], 'G17: Undo puts the board back exactly');
        self::assertSame(0, $mean['unanswered']);
        self::assertGreaterThanOrEqual(ProjectBoardScore::RIGHT_BAR, $mean['rightShare'], 'G14 over all turns');
        self::assertGreaterThanOrEqual(ProjectBoardScore::RIGHT_BAR, $mean['lowestProject'], 'G14 in every kind of project: '.json_encode($mean['byProject']));
    }
}
