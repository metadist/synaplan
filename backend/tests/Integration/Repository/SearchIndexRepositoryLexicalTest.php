<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Repository\SearchIndexRepository;
use App\Service\SmartSearch\Index\FulltextQuery;
use App\Service\SmartSearch\Index\SearchDocument;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * InnoDB applies FULLTEXT changes at commit, so these tests commit for real
 * and delete their rows afterwards.
 */
#[SkipDatabaseRollback]
final class SearchIndexRepositoryLexicalTest extends KernelTestCase
{
    private const USER_ID = 987_654_330;

    private SearchIndexRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = static::getContainer()->get(SearchIndexRepository::class);
        $this->repository->deleteByUser(self::USER_ID);
    }

    protected function tearDown(): void
    {
        $this->repository->deleteByUser(self::USER_ID);
        parent::tearDown();
    }

    public function testCapitalDottedIFindsTheSameRowsAsPlainI(): void
    {
        $this->store('1', 'İnvoice March', 'Total due for the plumber.');
        $this->store('2', 'invoice april', 'Kitchen tiles.');
        $this->store('3', 'Holiday photos', 'Beach and mountains.');

        self::assertSame(['1', '2'], $this->find('invoice'));
        self::assertSame(['1', '2'], $this->find('İnvoice'));
        self::assertSame(['1', '2'], $this->find('İNVOİCE'));
    }

    public function testTurkishWordsWithCapitalDottedIFindTheirDocuments(): void
    {
        $this->store('4', 'İstanbul gezisi', 'Otel ve uçak biletleri, İZMİR aktarması.');
        $this->store('5', 'istanbul notları', 'Toplantı özeti.');
        $this->store('6', 'Ankara', 'Başka bir şehir.');

        self::assertSame(['4', '5'], $this->find('İstanbul'));
        self::assertSame(['4', '5'], $this->find('istanbul'));
        self::assertSame(['4'], $this->find('izmir aktarması'));
    }

    public function testGermanAndEnglishQueriesAreUnchanged(): void
    {
        $this->store('7', 'Rechnung März', 'Umsätze der Straße im ersten Quartal.');
        $this->store('8', 'Quarterly report', 'Revenue grew in Lisbon.');

        self::assertSame(['7'], $this->find('Rechnung März'));
        self::assertSame(['7'], $this->find('Umsätze'));
        self::assertSame(['8'], $this->find('lisbon revenue'));
    }

    private function store(string $refId, string $title, string $body): void
    {
        $this->repository->upsert(new SearchDocument(self::USER_ID, 'file', $refId, $title, $body, time()));
    }

    /**
     * @return list<string>
     */
    private function find(string $query): array
    {
        $refIds = array_column($this->repository->searchLexical(self::USER_ID, new FulltextQuery($query), ['file'], 10), 'refId');
        sort($refIds);

        return $refIds;
    }
}
