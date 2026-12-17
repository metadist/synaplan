<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Where an account came from: BUSER.BORIGIN (what kind of door) and
 * BUSER.BORIGINREF (which door). Every door writes them when it creates an
 * account (App\Model\AccountOrigin). This migration adds the columns and
 * places the accounts that already exist.
 *
 * The backfill touches only rows that are still `unknown`, first rule wins:
 *
 * 1. Provider `keycloak` → `oidc`, ref the issuer of its `oidc:` identity.
 * 2. Provider `google`, `github`, `apple` → `signup`, ref the provider.
 * 3. Provider `guest` → `channel/guest`; provider `email` or type `MAIL` →
 *    `channel/email`; provider `whatsapp` or type `WHATSAPP` →
 *    `channel/whatsapp`.
 * 4. Provider `external` → `provisioned`, ref `external_source` of the
 *    account's details.
 * 5. Provider `local` with an audit row `user.create` for this account →
 *    `admin`, ref the administrator. Before rule 6, because an account an
 *    administrator made can carry a bootstrap grant too.
 * 6. Provider `local` with a `bootstrap` level grant → `setup`, ref
 *    `backfill`: the wizard and BOOTSTRAP_ADMIN_* leave the same trace.
 * 7. Provider `local` with a used sign-up code → `signup/code`.
 * 8. Any other `local` → `signup`, ref `backfill` (shown as estimated).
 *
 * Anything else stays `unknown`. A second run changes nothing.
 *
 * The columns are appended without AFTER, so MariaDB adds them in place
 * while older nodes of a rolling update keep writing BUSER; their new rows
 * get the default `unknown`. Idempotent raw SQL, no foreign keys (Galera).
 */
final class Version20261217170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Account origin: BUSER.BORIGIN and BUSER.BORIGINREF, with a backfill of existing accounts';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE BUSER ADD COLUMN IF NOT EXISTS BORIGIN VARCHAR(16) DEFAULT 'unknown' NOT NULL");
        $this->addSql('ALTER TABLE BUSER ADD COLUMN IF NOT EXISTS BORIGINREF VARCHAR(191) DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS BORIGIN ON BUSER (BORIGIN)');

        foreach (self::backfill() as $statement) {
            $this->addSql($statement);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS BORIGIN ON BUSER');
        $this->addSql('ALTER TABLE BUSER DROP COLUMN IF EXISTS BORIGINREF');
        $this->addSql('ALTER TABLE BUSER DROP COLUMN IF EXISTS BORIGIN');
    }

    /**
     * The UPDATE statements of the backfill, in rule order.
     *
     * @return list<string>
     */
    public static function backfill(): array
    {
        return [
            <<<'SQL'
                UPDATE BUSER u
                   SET u.BORIGIN = 'oidc',
                       u.BORIGINREF = (
                           SELECT LEFT(SUBSTRING(MIN(e.BSOURCE), 6), 191)
                             FROM BEXTERNALIDENTITIES e
                            WHERE e.BUSERID = u.BID AND e.BSOURCE LIKE 'oidc:%'
                       )
                 WHERE u.BORIGIN = 'unknown' AND u.BPROVIDERID = 'keycloak'
                SQL,
            <<<'SQL'
                UPDATE BUSER
                   SET BORIGIN = 'signup', BORIGINREF = BPROVIDERID
                 WHERE BORIGIN = 'unknown' AND BPROVIDERID IN ('google', 'github', 'apple')
                SQL,
            <<<'SQL'
                UPDATE BUSER
                   SET BORIGIN = 'channel', BORIGINREF = 'guest'
                 WHERE BORIGIN = 'unknown' AND BPROVIDERID = 'guest'
                SQL,
            <<<'SQL'
                UPDATE BUSER
                   SET BORIGIN = 'channel', BORIGINREF = 'email'
                 WHERE BORIGIN = 'unknown' AND (BPROVIDERID = 'email' OR BINTYPE = 'MAIL')
                SQL,
            <<<'SQL'
                UPDATE BUSER
                   SET BORIGIN = 'channel', BORIGINREF = 'whatsapp'
                 WHERE BORIGIN = 'unknown' AND (BPROVIDERID = 'whatsapp' OR BINTYPE = 'WHATSAPP')
                SQL,
            <<<'SQL'
                UPDATE BUSER
                   SET BORIGIN = 'provisioned',
                       BORIGINREF = NULLIF(LEFT(TRIM(COALESCE(JSON_VALUE(BUSERDETAILS, '$.external_source'), '')), 191), '')
                 WHERE BORIGIN = 'unknown' AND BPROVIDERID = 'external'
                SQL,
            // Only numeric resource ids are cast, so strict mode never meets
            // a truncated value, and the join compares integers, not strings
            // of two collations.
            <<<'SQL'
                UPDATE BUSER u
                  JOIN (
                       SELECT CAST(a.BRESOURCEID AS UNSIGNED) AS USERID, MIN(a.BACTORID) AS ACTORID
                         FROM BAUDITLOG a
                        WHERE a.BACTION = 'user.create' AND a.BRESOURCEKIND = 'user'
                          AND a.BRESOURCEID REGEXP '^[0-9]{1,19}$'
                        GROUP BY a.BRESOURCEID
                  ) created ON created.USERID = u.BID
                   SET u.BORIGIN = 'admin', u.BORIGINREF = CAST(created.ACTORID AS CHAR)
                 WHERE u.BORIGIN = 'unknown' AND u.BPROVIDERID = 'local'
                SQL,
            <<<'SQL'
                UPDATE BUSER u
                   SET u.BORIGIN = 'setup', u.BORIGINREF = 'backfill'
                 WHERE u.BORIGIN = 'unknown' AND u.BPROVIDERID = 'local'
                   AND EXISTS (SELECT 1 FROM BUSER_LEVEL_GRANTS g WHERE g.BUSERID = u.BID AND g.BSOURCE = 'bootstrap')
                SQL,
            <<<'SQL'
                UPDATE BUSER u
                   SET u.BORIGIN = 'signup', u.BORIGINREF = 'code'
                 WHERE u.BORIGIN = 'unknown' AND u.BPROVIDERID = 'local'
                   AND EXISTS (SELECT 1 FROM BSIGNUP_CODE_USES c WHERE c.BUSERID = u.BID)
                SQL,
            <<<'SQL'
                UPDATE BUSER
                   SET BORIGIN = 'signup', BORIGINREF = 'backfill'
                 WHERE BORIGIN = 'unknown' AND BPROVIDERID = 'local'
                SQL,
        ];
    }
}
