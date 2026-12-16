<?php

declare(strict_types=1);

namespace App\Seed;

use App\Model\ModelCatalog;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Applies {@see ModelCatalog}::RETIREMENTS to BMODELS on every deploy.
 *
 * This is the seeder that replaces the hand-written retirement migration
 * (#1515). Recording a shutdown is now one array entry in the catalog; this
 * turns that entry into the three facts a row has to carry:
 *
 *   - BRETIREDON   — when it died, which is what distinguishes "dead upstream"
 *                    from "an operator switched this off".
 *   - BSUCCESSORID — what replaces it, resolved from the catalog key so the
 *                    registry never stores a BID that drifted.
 *   - BACTIVE / BSELECTABLE / BISDEFAULT = 0 — it cannot serve a request, so it
 *                    must not be offered, chosen or billed.
 *
 * Why this is NOT part of {@see ModelSeeder}: that seeder deliberately treats
 * BACTIVE, BSELECTABLE and BISDEFAULT as operator-owned and never overwrites
 * them, which is correct for a live model and wrong for a dead one. A retirement
 * outranks an operator preference — keeping "please offer this model" on a model
 * the provider has switched off only produces a request that fails. Separating
 * the two keeps that override explicit and auditable instead of punching a hole
 * in ModelSeeder's preservation rules.
 *
 * Idempotence and safety:
 *   - The UPDATE is guarded on BPROVID, so a BID an operator repurposed for a
 *     different model is left alone.
 *   - Only rows that are not already in the target state are written, so a
 *     re-run reports `skipped` and issues no SQL.
 *   - Rows absent from BMODELS are skipped, not inserted: a retired model that
 *     an install never had is nothing to record.
 */
#[AsTaggedItem(priority: 340)]
final readonly class ModelRetirementSeeder implements SeederInterface
{
    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    public function label(): string
    {
        return 'model-retirements';
    }

    public function description(): string
    {
        return 'BMODELS — deactivate models retired upstream';
    }

    public function seed(): SeedResult
    {
        $retirements = ModelCatalog::retirements();
        if ([] === $retirements) {
            return new SeedResult('model-retirements', 0);
        }

        $localIds = [];
        foreach (array_keys($retirements) as $entry) {
            $localIds[$entry] = $this->rowOf($entry);
        }

        $existing = $this->loadRows(array_values(array_filter($localIds, static fn (?int $id): bool => null !== $id)));
        $updated = 0;
        $skipped = 0;

        foreach ($retirements as $entry => $record) {
            $bid = $localIds[$entry];
            $row = null === $bid ? null : ($existing[$bid] ?? null);
            if (null === $row) {
                ++$skipped;
                continue;
            }

            if ($row['BPROVID'] !== $record['providerId']) {
                // The BID now stands for something else than the model we
                // retired. Writing a retirement date onto it would mark a live
                // model dead.
                $this->logger->warning('Model retirement skipped: BID no longer holds the retired model', [
                    'bid' => $bid,
                    'expectedProviderId' => $record['providerId'],
                    'actualProviderId' => $row['BPROVID'],
                ]);
                ++$skipped;
                continue;
            }

            $successorBid = $this->successorId($entry);

            if ($this->isUpToDate($row, $record['retiredOn'], $successorBid)) {
                ++$skipped;
                continue;
            }

            $this->apply($bid, $record['providerId'], $record['retiredOn'], $successorBid);
            ++$updated;

            $this->logger->info('Model retired', [
                'bid' => $bid,
                'providerId' => $row['BPROVID'],
                'retiredOn' => $record['retiredOn'],
                'successorBid' => $successorBid,
                'reason' => $record['reason'],
            ]);
        }

        return new SeedResult('model-retirements', 0, $updated, $skipped);
    }

    /**
     * This install's row for a retired entry. The registry names the entry
     * by the id the catalog gives it, and the row sits wherever its key
     * does. For an entry the catalog dropped, the record keeps the key; a
     * row from before keys carries the entry as its origin mark when it was
     * moved, and otherwise is the row at that id that no live entry claims.
     */
    private function rowOf(int $entry): ?int
    {
        $catalogRow = ModelCatalog::entry($entry);
        if (null !== $catalogRow) {
            return ModelCatalog::localId($this->connection, $catalogRow);
        }

        $key = ModelCatalog::retirement($entry)['key'] ?? null;
        $lookups = [
            null === $key ? null : ['SELECT BID FROM BMODELS WHERE BCATALOGKEY = :key', ['key' => $key], []],
            [
                'SELECT BID FROM BMODELS WHERE BCATALOGKEY IS NULL AND JSON_VALUE(BJSON, :origin) = :entry ORDER BY BID LIMIT 1',
                ['origin' => '$.'.ModelCatalog::ORIGIN_KEY, 'entry' => (string) $entry],
                [],
            ],
            [
                'SELECT BID FROM BMODELS WHERE BID = :id AND (BCATALOGKEY IS NULL OR BCATALOGKEY NOT IN (:keys))',
                ['id' => $entry, 'keys' => array_map(ModelCatalog::key(...), ModelCatalog::all())],
                ['keys' => ArrayParameterType::STRING],
            ],
        ];
        foreach (array_filter($lookups) as [$sql, $params, $types]) {
            $id = $this->connection->fetchOne($sql, $params, $types);
            if (false !== $id && null !== $id) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * The successor's id on this install. The catalog names the successor by
     * key, and its row sits wherever that key does.
     */
    private function successorId(int $retiredEntry): ?int
    {
        $key = ModelCatalog::retirement($retiredEntry)['successor'] ?? null;

        return null === $key ? null : ModelCatalog::localIdByKey($this->connection, $key);
    }

    /**
     * @param int[] $bids
     *
     * @return array<int, array{BPROVID: string, BRETIREDON: string|null, BSUCCESSORID: int|null, BACTIVE: int, BSELECTABLE: int, BISDEFAULT: int}> indexed by BID
     */
    private function loadRows(array $bids): array
    {
        $result = $this->connection->fetchAllAssociative(
            'SELECT BID, BPROVID, BRETIREDON, BSUCCESSORID, BACTIVE, BSELECTABLE, BISDEFAULT'
            .' FROM BMODELS WHERE BID IN (:bids)',
            ['bids' => $bids],
            ['bids' => ArrayParameterType::INTEGER],
        );

        $rows = [];
        foreach ($result as $row) {
            $rows[(int) $row['BID']] = [
                'BPROVID' => (string) $row['BPROVID'],
                'BRETIREDON' => null === $row['BRETIREDON'] ? null : (string) $row['BRETIREDON'],
                'BSUCCESSORID' => null === $row['BSUCCESSORID'] ? null : (int) $row['BSUCCESSORID'],
                'BACTIVE' => (int) $row['BACTIVE'],
                'BSELECTABLE' => (int) $row['BSELECTABLE'],
                'BISDEFAULT' => (int) $row['BISDEFAULT'],
            ];
        }

        return $rows;
    }

    /**
     * @param array{BRETIREDON: string|null, BSUCCESSORID: int|null, BACTIVE: int, BSELECTABLE: int, BISDEFAULT: int} $row
     */
    private function isUpToDate(array $row, string $retiredOn, ?int $successorBid): bool
    {
        return $retiredOn === $row['BRETIREDON']
            && $successorBid === $row['BSUCCESSORID']
            && 0 === $row['BACTIVE']
            && 0 === $row['BSELECTABLE']
            && 0 === $row['BISDEFAULT'];
    }

    /**
     * The BPROVID guard is repeated here even though the caller already checked
     * it against the SELECT. `app:seed` runs on every container start, and
     * production is a three-node Galera cluster sharing one schema, so another
     * node writing between our SELECT and this UPDATE is the normal case rather
     * than a hypothetical. Keying the write on BID alone would let that race
     * stamp a retirement onto a row that has since become a different model.
     */
    private function apply(int $bid, string $providerId, string $retiredOn, ?int $successorBid): void
    {
        $this->connection->executeStatement(<<<'SQL'
            UPDATE BMODELS
               SET BRETIREDON = :retiredOn,
                   BSUCCESSORID = :successorBid,
                   BACTIVE = 0,
                   BSELECTABLE = 0,
                   BISDEFAULT = 0
             WHERE BID = :bid
               AND BPROVID = :providerId
        SQL, [
            'retiredOn' => $retiredOn,
            'successorBid' => $successorBid,
            'bid' => $bid,
            'providerId' => $providerId,
        ]);
    }
}
