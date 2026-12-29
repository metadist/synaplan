<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Model\ProjectItemPlace;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemList;
use App\Service\Project\Item\ProjectItemPart;
use App\Service\Project\ProjectException;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The items of a project in parts, because a project has no limit
 * (§0 #219): every item a person may see comes once, and what is still
 * ahead comes first.
 */
final class ProjectItemListTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const NOW = '2026-12-28 12:00:00';
    private const PART = ProjectItemList::PART;

    private EntityManagerInterface $em;
    private ProjectItemRepository $items;
    private ProjectItemList $list;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->items = static::getContainer()->get(ProjectItemRepository::class);
        $this->list = new ProjectItemList($this->items, new MockClock(self::NOW, 'UTC'));
        $this->owner = $this->newUser('project-item-list');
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

    public function testEveryItemComesOnceAndWhatIsAheadComesFirst(): void
    {
        $ahead = [['BSTATE' => 'proposed'], ['BSTATE' => 'open'], $this->date('2027-01-04 09:00:00')];
        $behind = [['BSTATE' => 'done'], $this->date('2026-03-02 09:00:00'), ['BKIND' => 'note']];
        // Mixed, so that no part is right only because of the order of writing.
        $ids = $this->newProjectItems($this->project, array_map(static fn (int $i): array => 0 === $i % 2 ? $ahead[$i % 3] : $behind[$i % 3], range(0, 2 * self::PART + 299)));
        $isAhead = static fn (int $id): bool => 0 === array_search($id, $ids, true) % 2;

        [$first, $second, $third] = $parts = $this->allParts();

        self::assertCount(3, $parts);
        self::assertSame([self::PART, self::PART, 300], array_map(static fn (ProjectItemPart $part): int => \count($part->items), $parts));
        self::assertSame([true, false, false], array_map(static fn (ProjectItemPart $part): bool => $part->openLeft, $parts));
        self::assertNull($third->next);
        $seen = array_merge(...array_map($this->ids(...), $parts));
        self::assertCount(\count($ids), array_unique($seen));
        self::assertEqualsCanonicalizing($ids, $seen);
        self::assertSame([], array_filter($this->ids($first), static fn (int $id): bool => !$isAhead($id)), 'the first part holds only what is ahead');
        self::assertCount(150, array_filter($this->ids($second), $isAhead), 'and the second the rest of it');
        self::assertGreaterThan(max(array_filter($this->ids($second), $isAhead)), min($this->ids($first)), 'the newest first');
    }

    public function testAPartIsInBoardOrder(): void
    {
        $this->newProjectItems($this->project, [
            ['BTITLE' => 'No day'],
            ['BTITLE' => 'Friday', 'BENDAT' => '2027-01-01 09:00:00'],
            ['BTITLE' => 'Over', ...$this->date('2026-03-02 09:00:00')],
            ['BTITLE' => 'Monday', 'BENDAT' => '2026-12-28 09:00:00'],
        ]);

        $part = $this->list->part($this->project, $this->ownerId());

        self::assertSame(['Over', 'Monday', 'Friday', 'No day'], array_map(static fn (ProjectItem $item): string => $item->getTitle(), $part->items));
        self::assertNull($part->next);
        self::assertFalse($part->openLeft);
    }

    /**
     * @param array<string, string|null> $item
     */
    #[DataProvider('halves')]
    public function testWhatIsStillAhead(int $half, array $item): void
    {
        $this->newProjectItems($this->project, [$item]);

        $places = $this->items->placesVisible((int) $this->project->getId(), $this->ownerId(), null, null, false, new \DateTimeImmutable('2026-12-26 12:00:00', new \DateTimeZone('UTC')), null, 5);

        self::assertSame([$half], array_column($places, 'half'));
    }

    /**
     * @return iterable<string, array{int, array<string, string|null>}>
     */
    public static function halves(): iterable
    {
        $change = '{"fields":{"state":"done"},"stage":2,"messageId":1}';
        yield 'a proposed note' => [ProjectItemPlace::AHEAD, ['BKIND' => 'note', 'BSTATE' => 'proposed']];
        yield 'a proposed date that is over' => [ProjectItemPlace::AHEAD, ['BKIND' => 'date', 'BSTATE' => 'proposed', 'BSTARTAT' => '2020-01-01 09:00:00']];
        yield 'an open task' => [ProjectItemPlace::AHEAD, []];
        yield 'an open task that was due long ago' => [ProjectItemPlace::AHEAD, ['BENDAT' => '2020-01-01 09:00:00']];
        yield 'a done task a change is proposed for' => [ProjectItemPlace::AHEAD, ['BSTATE' => 'done', 'BPROPOSAL' => $change]];
        yield 'a decision a change is proposed for' => [ProjectItemPlace::AHEAD, ['BKIND' => 'decision', 'BPROPOSAL' => $change]];
        yield 'a date to come' => [ProjectItemPlace::AHEAD, ['BKIND' => 'date', 'BSTARTAT' => '2027-01-04 09:00:00']];
        yield 'a date that may still be today somewhere' => [ProjectItemPlace::AHEAD, ['BKIND' => 'date', 'BSTARTAT' => '2026-12-26 12:00:00']];
        yield 'a date that began long ago and has not ended' => [ProjectItemPlace::AHEAD, ['BKIND' => 'date', 'BSTARTAT' => '2026-11-01 09:00:00', 'BENDAT' => '2027-01-31 09:00:00']];
        yield 'a date that repeats' => [ProjectItemPlace::AHEAD, ['BKIND' => 'date', 'BSTARTAT' => '2020-01-01 09:00:00', 'BRRULE' => 'FREQ=WEEKLY']];
        yield 'a date that is over' => [ProjectItemPlace::BEHIND, ['BKIND' => 'date', 'BSTARTAT' => '2026-12-26 11:59:59']];
        yield 'a date that has ended' => [ProjectItemPlace::BEHIND, ['BKIND' => 'date', 'BSTARTAT' => '2026-11-01 09:00:00', 'BENDAT' => '2026-11-03 09:00:00']];
        yield 'a done task' => [ProjectItemPlace::BEHIND, ['BSTATE' => 'done', 'BENDAT' => '2027-01-04 09:00:00']];
        yield 'a decision' => [ProjectItemPlace::BEHIND, ['BKIND' => 'decision']];
        yield 'a cost' => [ProjectItemPlace::BEHIND, ['BKIND' => 'cost']];
        yield 'a note' => [ProjectItemPlace::BEHIND, ['BKIND' => 'note']];
    }

    public function testExactlyOnePartIsTheLast(): void
    {
        $this->newProjectItems($this->project, array_fill(0, self::PART, []));

        $part = $this->list->part($this->project, $this->ownerId());

        self::assertCount(self::PART, $part->items);
        self::assertSame([null, false], [$part->next, $part->openLeft]);
    }

    public function testAPartThatEndsWithTheLastItemAheadLeavesNoneOfThemOpen(): void
    {
        $this->newProjectItems($this->project, [['BSTATE' => 'done'], ...array_fill(0, self::PART, [])]);

        [$first, $second] = $this->allParts();

        self::assertNotNull($first->next);
        self::assertFalse($first->openLeft);
        self::assertSame(['done'], array_map(static fn (ProjectItem $item): string => $item->getState(), $second->items));
    }

    public function testAPlaceHoldsWhenItsItemIsGoneAndWhenItemsAreAdded(): void
    {
        $ids = $this->newProjectItems($this->project, array_fill(0, self::PART + 2, []));
        $first = $this->list->part($this->project, $this->ownerId());
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM BPROJECTITEMS WHERE BID = ?', [$ids[2]]);
        $this->newProjectItems($this->project, [[]]);

        $second = $this->list->part($this->project, $this->ownerId(), after: $first->next);

        self::assertSame((string) new ProjectItemPlace(ProjectItemPlace::AHEAD, $ids[2]), $first->next);
        self::assertSame([$ids[0], $ids[1]], $this->ids($second));
    }

    public function testAPersonSeesTheirOwnPrivateItemsInEveryPartAndNoneOfAnother(): void
    {
        $other = $this->newUser('project-item-list-other');
        $private = ['BVISIBILITY' => ProjectItem::VISIBILITY_PRIVATE];
        $rows = array_map(fn (int $i): array => match ($i % 3) {
            0 => [],
            1 => $private,
            default => [...$private, 'BCREATEDBY' => (int) $other->getId()],
        }, range(0, 2 * self::PART - 1));
        $ids = $this->newProjectItems($this->project, $rows);
        $of = static fn (int $rest): array => array_values(array_filter($ids, static fn (int $i): bool => $i % 3 === $rest, \ARRAY_FILTER_USE_KEY));

        $mine = array_merge(...array_map($this->ids(...), $this->allParts()));
        self::assertEqualsCanonicalizing([...$of(0), ...$of(1)], $mine);

        // A place names a position, not a right: with one of the owner, the other still sees only their own.
        $theirs = $this->ids($this->list->part($this->project, (int) $other->getId(), after: (string) new ProjectItemPlace(ProjectItemPlace::AHEAD, $of(1)[0])));
        self::assertSame([$ids[0]], $theirs);
    }

    public function testAPlaceOfAnotherProjectShowsNothingOfIt(): void
    {
        $foreign = $this->newProject($this->newUser('project-item-list-foreign'));
        $this->newProjectItems($foreign, array_fill(0, 3, []));
        $own = $this->newProjectItems($this->project, [[]]);
        $last = $this->newProjectItems($foreign, [[]])[0];

        self::assertSame($own, $this->ids($this->list->part($this->project, $this->ownerId(), after: '0-'.$last)));
    }

    public function testTheFiltersHoldInEveryPart(): void
    {
        $waiting = ['BWAITINGSINCE' => '2026-12-01 09:00:00'];
        $rows = array_map(static fn (int $i): array => match ($i % 4) {
            0 => ['BKIND' => 'note'],
            1 => $waiting,
            2 => ['BSTATE' => 'done'],
            default => ['BSTATE' => 'dropped'],
        }, range(0, 4 * self::PART + 39));
        $ids = $this->newProjectItems($this->project, $rows);
        $of = static fn (int $rest): array => array_values(array_filter($ids, static fn (int $i): bool => $i % 4 === $rest, \ARRAY_FILTER_USE_KEY));

        self::assertEqualsCanonicalizing($of(0), $this->filtered(kind: 'note'));
        self::assertEqualsCanonicalizing($of(1), $this->filtered(waitingOnly: true));
        self::assertEqualsCanonicalizing([...$of(1), ...$of(2)], $this->filtered(kind: 'task'));
        self::assertEqualsCanonicalizing($of(3), $this->filtered(state: 'dropped'));
    }

    #[DataProvider('noPlaces')]
    public function testAnythingElseThanAPlaceIsRefused(string $after): void
    {
        $this->expectException(ProjectException::class);
        $this->expectExceptionCode(ProjectException::INVALID);

        $this->list->part($this->project, $this->ownerId(), after: $after);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noPlaces(): iterable
    {
        yield 'nothing' => [''];
        yield 'a word' => ['next'];
        yield 'no half' => ['5'];
        yield 'an unknown half' => ['2-5'];
        yield 'no item' => ['0-0'];
        yield 'a negative item' => ['0--1'];
        yield 'more than a number' => ['0-5 OR 1=1'];
        yield 'a line break' => ["0-5\n"];
        yield 'a number too long to be one' => ['0-9999999999999999999'];
    }

    /**
     * @return array<string, string>
     */
    private function date(string $start): array
    {
        return ['BKIND' => ProjectItem::KIND_DATE, 'BSTARTAT' => $start];
    }

    /**
     * @return list<int>
     */
    private function filtered(?string $kind = null, ?string $state = null, bool $waitingOnly = false): array
    {
        return array_merge(...array_map($this->ids(...), $this->allParts($kind, $state, $waitingOnly)));
    }

    /**
     * @return list<ProjectItemPart>
     */
    private function allParts(?string $kind = null, ?string $state = null, bool $waitingOnly = false): array
    {
        $parts = [];
        do {
            $parts[] = $part = $this->list->part($this->project, $this->ownerId(), $kind, $state, $waitingOnly, $part->next ?? null);
        } while (null !== $part->next && \count($parts) < 10);

        return $parts;
    }

    /**
     * @return list<int>
     */
    private function ids(ProjectItemPart $part): array
    {
        return array_map(static fn (ProjectItem $item): int => (int) $item->getId(), $part->items);
    }

    private function ownerId(): int
    {
        return (int) $this->owner->getId();
    }
}
