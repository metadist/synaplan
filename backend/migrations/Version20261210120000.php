<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mark the API keys that used to be full access as `legacy`.
 *
 * Until this release a key with an empty scope list, or with only webhook
 * scopes (`webhooks:email`, `webhooks:whatsapp`, `webhooks:*`), reached the
 * whole account. A manual key created without ticking a scope was stored as
 * `["webhooks:*"]`, so most manual keys are such keys, and integrations
 * (Nextcloud, shops, MCP clients) depend on them.
 *
 * Their list is replaced by `["legacy"]`: the same reach as before, shown
 * as "Legacy" on the key list, and no longer confused with a webhook key.
 * Like every key it can no longer manage keys. New keys cannot be legacy.
 *
 * WordPress plugin keys (`["widgets", "api"]`) lose `api`: it reached no path
 * before, and it names the gateway now. The plugin's `/api.php` calls look
 * the key up themselves and do not depend on scopes.
 *
 * Keys holding `*` or any other scope are left as they are. Each UPDATE
 * matches the scope text it read, so a key edited in between is not
 * overwritten. Idempotent: a legacy key is not webhook-only.
 *
 * Galera-safe: raw SQL, no Schema API access.
 *
 * @see \App\Security\ApiKeyScope::LEGACY
 */
final class Version20261210120000 extends AbstractMigration
{
    private const WEBHOOK_SCOPES = ['webhooks:email', 'webhooks:whatsapp', 'webhooks:*'];

    public function getDescription(): string
    {
        return 'Mark legacy full-access API keys as legacy';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative('SELECT BID, BSCOPES FROM BAPIKEYS');

        foreach ($rows as $row) {
            $stored = $row['BSCOPES'];
            $decoded = null === $stored ? [] : json_decode((string) $stored, true);
            // The entity cannot load a value that is not a JSON array, so such
            // a key never authenticated and is no full-access key. Skip it
            // rather than stop the whole upgrade on one bad row.
            if (!\is_array($decoded)) {
                $this->warnIf(true, sprintf('API key %s has a scope list that is not a JSON array; left unchanged.', (string) $row['BID']));
                continue;
            }

            $replacement = $this->replacement($this->normalized($decoded));
            if (null === $replacement) {
                continue;
            }

            $this->addSql(
                null === $stored
                    ? 'UPDATE BAPIKEYS SET BSCOPES = :scopes WHERE BID = :id AND BSCOPES IS NULL'
                    : 'UPDATE BAPIKEYS SET BSCOPES = :scopes WHERE BID = :id AND BSCOPES = :stored',
                ['scopes' => json_encode($replacement, \JSON_THROW_ON_ERROR), 'id' => (int) $row['BID']] + (null === $stored ? [] : ['stored' => (string) $stored]),
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. The old lists cannot be told apart once marked,
        // and "legacy" keeps the access they had.
    }

    /**
     * @param list<string> $scopes
     *
     * @return list<string>|null the new list, or null to leave the key alone
     */
    private function replacement(array $scopes): ?array
    {
        if ([] === array_diff($scopes, self::WEBHOOK_SCOPES)) {
            return ['legacy'];
        }

        $sorted = $scopes;
        sort($sorted);
        if (['api', 'widgets'] === $sorted) {
            return ['widgets'];
        }

        return null;
    }

    /**
     * @param array<mixed> $scopes
     *
     * @return list<string>
     */
    private function normalized(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $scope) {
            if (\is_string($scope) && '' !== trim($scope)) {
                $out[] = trim($scope);
            }
        }

        return array_values(array_unique($out));
    }
}
