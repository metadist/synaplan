<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\RAG\VectorStorage;

use App\Service\RAG\VectorStorage\DTO\RagScope;
use App\Service\RAG\VectorStorage\DTO\SearchQuery;
use App\Service\RAG\VectorStorage\RagScopeFilter;
use PHPUnit\Framework\TestCase;

/**
 * A library slice leaves the folders it names out, in MariaDB and in Qdrant.
 * A slice that names its own folder is not narrowed.
 */
final class RagScopeFilterProjectFoldersTest extends TestCase
{
    private const A = 'project:11111111-1111-1111-1111-111111111111';
    private const B = 'project:22222222-2222-2222-2222-222222222222';

    public function testMariaDbLeavesTheNamedFoldersOutAndKeepsFilesWithNoFolder(): void
    {
        $filter = RagScopeFilter::mariaDbWhere($this->query([new RagScope(7, null, [], [self::A, self::B])]));

        self::assertSame(
            '((r.BUID = :u0 AND (r.BGROUPKEY IS NULL OR r.BGROUPKEY NOT IN (:x0_0, :x0_1))))',
            $filter['sql'],
        );
        self::assertSame(['u0' => 7, 'x0_0' => self::A, 'x0_1' => self::B], $filter['params']);
    }

    public function testQdrantLeavesTheNamedFoldersOut(): void
    {
        $filter = RagScopeFilter::qdrant($this->query([new RagScope(7, null, [], [self::A])]));

        self::assertSame(
            ['should' => [[
                'must' => [['key' => 'user_id', 'match' => ['value' => 7]]],
                'must_not' => [['key' => 'group_key', 'match' => ['any' => [self::A]]]],
            ]]],
            $filter,
        );
    }

    public function testOnlyTheLibrarySliceIsNarrowed(): void
    {
        $query = $this->query([
            new RagScope(7, null, [], [self::A]),
            new RagScope(9, 'sales'),
        ]);

        $sql = RagScopeFilter::mariaDbWhere($query)['sql'];
        self::assertStringContainsString('(r.BUID = :u1 AND r.BGROUPKEY = :g1)', $sql);
        self::assertSame(1, substr_count($sql, 'NOT IN'));

        $qdrant = RagScopeFilter::qdrant($query);
        self::assertArrayHasKey('must_not', $qdrant['should'][0]);
        self::assertArrayNotHasKey('must_not', $qdrant['should'][1]);
    }

    public function testASliceThatNamesItsFolderIgnoresTheList(): void
    {
        $query = $this->query([new RagScope(7, self::A, [], [self::A])]);

        self::assertStringNotContainsString('NOT IN', RagScopeFilter::mariaDbWhere($query)['sql']);
        self::assertArrayNotHasKey('must_not', RagScopeFilter::qdrant($query)['should'][0]);
    }

    public function testAnAccountWithNoProjectKeepsTheOldFilter(): void
    {
        $query = $this->query([new RagScope(7, null)]);

        self::assertTrue($query->isLegacyOwnFilter());
        self::assertSame('r.BUID = :userId', RagScopeFilter::mariaDbWhere($query)['sql']);
        self::assertSame(['must' => [['key' => 'user_id', 'match' => ['value' => 7]]]], RagScopeFilter::qdrant($query));
    }

    public function testASliceTellsWhichFoldersItLeavesOut(): void
    {
        $library = new RagScope(7, null, [], [self::A]);
        self::assertTrue($library->leavesOut(self::A));
        self::assertFalse($library->leavesOut(self::B));
        self::assertFalse($library->leavesOut(null));
        self::assertFalse($library->leavesOut('notes'));

        $project = new RagScope(7, self::A);
        self::assertFalse($project->leavesOut(self::A));
        self::assertTrue($project->leavesOut(null));
        self::assertTrue($project->leavesOut('notes'));
    }

    /**
     * @param list<RagScope> $scopes
     */
    private function query(array $scopes): SearchQuery
    {
        return new SearchQuery(userId: 7, vector: [0.1], scopes: $scopes);
    }
}
