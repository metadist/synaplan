<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261217170000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The backfill of BUSER.BORIGIN places every kind of existing account, the
 * first rule wins, a placed account stays as it is, an account created after
 * the backfill started stays unknown, and a second run changes nothing. The columns are already in the test schema; the ALTER
 * statements are left out here because MariaDB commits them on their own
 * and would end the test's transaction.
 */
final class Version20261217170000Test extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        require_once \dirname(__DIR__, 2).'/migrations/Version20261217170000.php';
    }

    public function testEveryRulePlacesItsAccountsAndASecondRunChangesNothing(): void
    {
        $oidc = $this->account('keycloak');
        $this->identity($oidc, 'oidc:https://idp.example/realms/school');
        $this->identity($oidc, 'nextcloud');
        $oidcWithoutIdentity = $this->account('keycloak');
        $google = $this->account('google');
        $github = $this->account('github');
        $apple = $this->account('apple');
        $guest = $this->account('guest');
        $mailByProvider = $this->account('email', 'MAIL');
        $mailByType = $this->account('local', 'MAIL');
        $whatsAppByProvider = $this->account('whatsapp', 'WHATSAPP');
        $whatsAppByType = $this->account('local', 'WHATSAPP');
        $provisioned = $this->account('external', 'WEB', ['external_source' => 'nextcloud', 'external_id' => 'x']);
        $provisionedWithoutSource = $this->account('external');
        $adminMade = $this->account('local');
        $this->audit(4242, 'user.create', 'user', (string) $adminMade);
        $adminMadeAdmin = $this->account('local');
        $this->audit(4343, 'user.create', 'user', (string) $adminMadeAdmin);
        $this->grant($adminMadeAdmin, 'bootstrap');
        $firstAdmin = $this->account('local');
        $this->grant($firstAdmin, 'bootstrap');
        $byCode = $this->account('local');
        $this->codeUse($byCode);
        $bySelf = $this->account('local');
        $this->audit(4242, 'user.update', 'user', (string) $bySelf);
        $this->audit(4242, 'user.create', 'group', (string) $bySelf);
        $this->audit(4242, 'user.create', 'user', 'not-a-number');
        $strange = $this->account('telegram');
        $alreadyPlaced = $this->account('google', 'WEB', [], 'admin', '7');
        $cutoff = $this->highestId();
        $madeDuringTheUpdate = $this->account('local');
        $this->audit(4242, 'user.create', 'user', (string) $madeDuringTheUpdate);

        $this->backfill($cutoff);
        $first = $this->origins();
        $this->backfill($cutoff);

        self::assertSame($first, $this->origins(), 'A second run changes nothing.');
        self::assertSame([
            $oidc => ['oidc', 'https://idp.example/realms/school'],
            $oidcWithoutIdentity => ['oidc', null],
            $google => ['signup', 'google'],
            $github => ['signup', 'github'],
            $apple => ['signup', 'apple'],
            $guest => ['channel', 'guest'],
            $mailByProvider => ['channel', 'email'],
            $mailByType => ['channel', 'email'],
            $whatsAppByProvider => ['channel', 'whatsapp'],
            $whatsAppByType => ['channel', 'whatsapp'],
            $provisioned => ['provisioned', 'nextcloud'],
            $provisionedWithoutSource => ['provisioned', null],
            $adminMade => ['admin', '4242'],
            $adminMadeAdmin => ['admin', '4343'],
            $firstAdmin => ['setup', 'backfill'],
            $byCode => ['signup', 'code'],
            $bySelf => ['signup', 'backfill'],
            $strange => ['unknown', null],
            $alreadyPlaced => ['admin', '7'],
            $madeDuringTheUpdate => ['unknown', null],
        ], $first, 'An account created after the backfill started stays unknown.');
    }

    public function testTheMigrationRunsTheBackfillAfterAddingTheColumns(): void
    {
        $migration = new Version20261217170000($this->connection, new NullLogger());
        $migration->up(new Schema());
        $queries = $migration->getSql();
        $statements = array_map(static fn ($query): string => $query->getStatement(), $queries);

        self::assertStringContainsString('ADD COLUMN IF NOT EXISTS BORIGIN ', $statements[0]);
        self::assertStringContainsString('ADD COLUMN IF NOT EXISTS BORIGINREF ', $statements[1]);
        self::assertSame(Version20261217170000::backfill(), \array_slice($statements, 3));
        foreach (\array_slice($queries, 3) as $query) {
            self::assertSame(['cutoff' => $this->highestId()], $query->getParameters());
        }
    }

    /**
     * @param array<string, string> $details
     */
    private function account(string $provider, string $type = 'WEB', array $details = [], string $origin = 'unknown', ?string $ref = null): int
    {
        $this->connection->executeStatement(
            'INSERT INTO BUSER (BCREATED, BINTYPE, BMAIL, BPROVIDERID, BORIGIN, BORIGINREF, BUSERDETAILS, BPAYMENTDETAILS)
             VALUES (:created, :type, :mail, :provider, :origin, :ref, :details, :payment)',
            [
                'created' => '2026-01-01 00:00:00',
                'type' => $type,
                'mail' => 'origin-backfill-'.bin2hex(random_bytes(6)).'@example.test',
                'provider' => $provider,
                'origin' => $origin,
                'ref' => $ref,
                'details' => json_encode((object) $details, JSON_THROW_ON_ERROR),
                'payment' => '[]',
            ],
        );

        return (int) $this->connection->lastInsertId();
    }

    private function identity(int $userId, string $source): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BEXTERNALIDENTITIES (BUSERID, BSOURCE, BEXTERNALID, BCREATED) VALUES (?, ?, ?, ?)',
            [$userId, $source, 'sub-'.bin2hex(random_bytes(4)), time()],
        );
    }

    private function audit(int $actorId, string $action, string $kind, string $resourceId): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BAUDITLOG (BACTORID, BACTION, BRESOURCEKIND, BRESOURCEID, BCREATED) VALUES (?, ?, ?, ?, ?)',
            [$actorId, $action, $kind, $resourceId, time()],
        );
    }

    private function grant(int $userId, string $source): void
    {
        $this->connection->executeStatement(
            "INSERT INTO BUSER_LEVEL_GRANTS (BUSERID, BSOURCE, BLEVEL, BCREATED) VALUES (?, ?, 'ADMIN', ?)",
            [$userId, $source, time()],
        );
    }

    private function codeUse(int $userId): void
    {
        $this->connection->executeStatement(
            "INSERT INTO BSIGNUP_CODE_USES (BCODEID, BUSERID, BLEVEL, BUSEDAT) VALUES (1, ?, 'EDU', ?)",
            [$userId, time()],
        );
    }

    private function backfill(int $cutoff): void
    {
        foreach (Version20261217170000::backfill() as $statement) {
            $this->connection->executeStatement($statement, ['cutoff' => $cutoff], ['cutoff' => ParameterType::INTEGER]);
        }
    }

    private function highestId(): int
    {
        return (int) $this->connection->fetchOne('SELECT COALESCE(MAX(BID), 0) FROM BUSER');
    }

    /**
     * @return array<int, array{string, string|null}>
     */
    private function origins(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT BID, BORIGIN, BORIGINREF FROM BUSER WHERE BMAIL LIKE 'origin-backfill-%' ORDER BY BID",
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['BID']] = [(string) $row['BORIGIN'], null === $row['BORIGINREF'] ? null : (string) $row['BORIGINREF']];
        }

        return $out;
    }
}
