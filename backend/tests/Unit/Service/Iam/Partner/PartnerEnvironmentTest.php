<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Partner;

use App\Entity\Partner;
use App\Service\Iam\Partner\PartnerEntry;
use App\Service\Iam\Partner\PartnerEnvironment;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `PARTNERS`: a broken entry is refused alone, with its reason, and the
 * log never carries an address.
 */
final class PartnerEnvironmentTest extends TestCase
{
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
    }

    public function testAValidListNamesEachPartnerWithItsDefaults(): void
    {
        $entries = $this->entries([
            ['slug' => 'northwind', 'name' => ' Northwind Schools '],
            [
                'slug' => 'contoso',
                'name' => 'Contoso',
                'distributor' => ' Sales@Reseller.Example ',
                'status' => 'paused',
                'affiliateRef' => 'pn_1K2abc',
                'managers' => ['Boss@Contoso.Example', 'boss@contoso.example', 'second@contoso.example'],
            ],
        ]);

        self::assertSame(['northwind', 'contoso'], array_keys($entries));
        $northwind = $entries['northwind'];
        self::assertSame('Northwind Schools', $northwind->name);
        self::assertNull($northwind->distributor, 'Without a distributor the partner sits under the operator.');
        self::assertSame(Partner::STATUS_ACTIVE, $northwind->status);
        self::assertNull($northwind->affiliateRef);
        self::assertSame([], $northwind->managers);

        $contoso = $entries['contoso'];
        self::assertSame('sales@reseller.example', $contoso->distributor, 'An address is compared trimmed and in lower case.');
        self::assertSame(Partner::STATUS_PAUSED, $contoso->status);
        self::assertSame('pn_1K2abc', $contoso->affiliateRef);
        self::assertSame(['boss@contoso.example', 'second@contoso.example'], $contoso->managers, 'An address named twice counts once.');
        self::assertSame([], $this->log->getRecords());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function brokenEntries(): iterable
    {
        $acme = ['slug' => 'acme', 'name' => 'ACME'];

        yield 'not an object' => [['acme'], 'not an object'];
        yield 'an unknown field' => [['payer' => 'partner'] + $acme, 'unknown field: payer'];
        yield 'a slug in capitals' => [['slug' => 'ACME'] + $acme, 'slug must be'];
        yield 'a slug that is too long' => [['slug' => str_repeat('a', 33)] + $acme, 'slug must be'];
        yield 'a reserved slug' => [['slug' => 'keycloak'] + $acme, 'slug is reserved'];
        yield 'a slug named twice' => [['slug' => 'first'] + $acme, 'slug appears more than once'];
        yield 'no name' => [['name' => ' '] + $acme, 'name is required'];
        yield 'a long name' => [['name' => str_repeat('n', 129)] + $acme, 'name is required'];
        yield 'an unknown status' => [['status' => 'closed'] + $acme, 'status must be'];
        yield 'a distributor that is no address' => [['distributor' => 'sales'] + $acme, 'distributor must be'];
        yield 'a distributor by id' => [['distributor' => 42] + $acme, 'distributor must be'];
        yield 'an affiliate reference with a space' => [['affiliateRef' => 'pn 1'] + $acme, 'affiliateRef must be'];
        yield 'the affiliate reference of another partner' => [['affiliateRef' => 'pn_first'] + $acme, 'affiliateRef is the one of first'];
        yield 'managers as text' => [['managers' => 'boss@acme.example'] + $acme, 'managers must be a list'];
        yield 'a manager that is no address' => [['managers' => ['boss@acme.example', 'second']] + $acme, 'managers must hold emails only'];
        yield 'too many managers' => [['managers' => array_map(static fn (int $n): string => "m{$n}@acme.example", range(1, 51))] + $acme, 'managers must be a list'];
    }

    #[DataProvider('brokenEntries')]
    public function testEachRuleRefusesItsEntryAndKeepsTheOthers(mixed $broken, string $reason): void
    {
        $entries = $this->entries([
            ['slug' => 'first', 'name' => 'First', 'affiliateRef' => 'pn_first', 'distributor' => 'secret-address@reseller.example'],
            $broken,
            ['slug' => 'last', 'name' => 'Last'],
        ]);

        self::assertSame(['first', 'last'], array_keys($entries));
        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('Partner entry refused', $records[0]->message);
        self::assertSame(1, $records[0]->context['index']);
        self::assertStringContainsString($reason, (string) $records[0]->context['reason']);
        self::assertStringNotContainsString('@', json_encode($records[0]->context, JSON_THROW_ON_ERROR), 'A log line never carries an address.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'broken JSON' => ['[{"slug": "acme"'];
        yield 'an object' => ['{"slug": "acme", "name": "ACME"}'];
        yield 'a text' => ['"acme"'];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableVariableNamesNoPartner(string $raw): void
    {
        $environment = new PartnerEnvironment($raw, new Logger('test', [$this->log]));

        self::assertSame([], $environment->entries());
        $environment->entries();
        self::assertCount(1, $this->log->getRecords(), 'The variable is read once, so its refusal is logged once.');
    }

    public function testAnEmptyVariableNamesNoPartnerAndLogsNothing(): void
    {
        self::assertSame([], (new PartnerEnvironment('  ', new Logger('test', [$this->log])))->entries());
        self::assertSame([], $this->log->getRecords());
    }

    public function testAnEntryIsFoundBySlug(): void
    {
        $environment = new PartnerEnvironment('[{"slug": "acme", "name": "ACME"}]', new Logger('test', [$this->log]));

        self::assertInstanceOf(PartnerEntry::class, $environment->entry('acme'));
        self::assertNull($environment->entry('ACME'));
        self::assertNull($environment->entry('other'));
    }

    /**
     * @param list<mixed> $list
     *
     * @return array<string, PartnerEntry>
     */
    private function entries(array $list): array
    {
        return (new PartnerEnvironment(json_encode($list, JSON_THROW_ON_ERROR), new Logger('test', [$this->log])))->entries();
    }
}
