<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Narrow the API keys that used to be full access.
 *
 * Until this release a key with an empty scope list, or with only webhook
 * scopes (`webhooks:email`, `webhooks:whatsapp`, `webhooks:*`), reached the
 * whole account: every `/api/*` route, the admin APIs of an admin owner, and
 * the key management routes. A manual key created without ticking a scope was
 * stored as `["webhooks:*"]`, so most manual keys were such keys.
 *
 * Such a key now gets `api` (the model gateway) plus its webhook scopes, or
 * `webhooks:*` when its list was empty, so the instance's mail relay keeps
 * reaching `/api/v1/webhooks/email`. Every other route needs a new key with
 * the scopes it requires, or `*`.
 *
 * Exception: a key owned by an admin whose list is empty or exactly
 * `["webhooks:*"]` (the old form default) becomes `["*"]`. The Nextcloud
 * and ownCloud apps provision their users with such an admin key; narrowing
 * it would stop provisioning on every instance that uses them. `*` still
 * cannot manage keys, and the key list shows it as full access.
 *
 * WordPress plugin keys (`["widgets", "api"]`) lose `api`: it reached no path
 * before, and it names the gateway now. The plugin's `/api.php` calls look
 * the key up themselves and do not depend on scopes.
 *
 * Keys holding `*` or any other scope are left as they are. Each UPDATE
 * matches the scope text it read, so a key edited in between is not
 * overwritten. Idempotent: a narrowed key is no longer webhook-only.
 *
 * Galera-safe: raw SQL, no Schema API access.
 *
 * @see \App\Security\ApiKeyScope
 */
final class Version20261210120000 extends AbstractMigration
{
    private const WEBHOOK_SCOPES = ['webhooks:email', 'webhooks:whatsapp', 'webhooks:*'];

    public function getDescription(): string
    {
        return 'Narrow legacy full-access API keys to the model gateway and their webhook scopes';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT k.BID, k.BSCOPES, u.BUSERLEVEL FROM BAPIKEYS k LEFT JOIN BUSER u ON u.BID = k.BOWNERID',
        );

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

            $narrowed = $this->narrowed($this->normalized($decoded), 'ADMIN' === ($row['BUSERLEVEL'] ?? null));
            if (null === $narrowed) {
                continue;
            }

            $this->addSql(
                null === $stored
                    ? 'UPDATE BAPIKEYS SET BSCOPES = :scopes WHERE BID = :id AND BSCOPES IS NULL'
                    : 'UPDATE BAPIKEYS SET BSCOPES = :scopes WHERE BID = :id AND BSCOPES = :stored',
                ['scopes' => json_encode($narrowed, \JSON_THROW_ON_ERROR), 'id' => (int) $row['BID']] + (null === $stored ? [] : ['stored' => (string) $stored]),
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Widening keys back to full access would reopen
        // the hole this migration closes.
    }

    /**
     * @param list<string> $scopes
     *
     * @return list<string>|null the new list, or null to leave the key alone
     */
    private function narrowed(array $scopes, bool $adminOwner): ?array
    {
        if ($adminOwner && ([] === $scopes || ['webhooks:*'] === $scopes)) {
            return ['*'];
        }

        if ([] === $scopes) {
            return ['api', 'webhooks:*'];
        }

        if ([] === array_diff($scopes, self::WEBHOOK_SCOPES)) {
            return ['api', ...$scopes];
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
