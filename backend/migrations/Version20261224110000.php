<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bring the two xAI speech rows back: Grok TTS (`grok-tts`) and Grok STT
 * (`grok-stt`), retired on 2026-08-20 (#4078).
 *
 * They were retired because `GET /v1/models/{id}` answers 404 for both names
 * ({@see Version20260820120000}, #1514). The names are xAI's documentation
 * names of `POST /v1/tts` and `POST /v1/stt` and no ids the API knows; the
 * endpoints are called without one and serve. Called on 2026-12-23 and
 * 2026-12-24 with a valid key: `GET /v1/tts/voices` 200, `POST /v1/tts` 200
 * with `audio/mpeg`, `POST /v1/stt` 200 with the spoken sentence.
 *
 * Taking the two entries out of ModelCatalog::RETIREMENTS reaches a fresh
 * install only. ModelRetirementSeeder stamps BRETIREDON, BACTIVE and
 * BSELECTABLE and never clears them, so an existing install keeps the rows
 * retired without this migration.
 *
 * A row is found by what it is (service, tag, provider id), not by a fixed
 * BID, and is written only while it still carries this retirement: the date
 * 2026-08-20, which only the retirement seeder wrote. A row at one of the two
 * ids that holds another model, a row retired on another date, and a row an
 * administrator added for the same endpoint are not touched.
 *
 * The retirement set BACTIVE and BSELECTABLE to 0 whatever they were, so
 * what an administrator had chosen before 2026-08-20 is not known any more.
 * Both go back to 1, the value of the catalog row. BISDEFAULT stays 0, and
 * the DEFAULTMODEL bindings the August migration deleted are not restored:
 * each install chooses its speech model again.
 *
 * A health record of such a row is deleted. It can only say what the 404
 * said, and it would keep the row offline after it is back.
 *
 * An install that upgrades in one step from a release before 2026-08-20 has
 * no such date. {@see Version20260820120000} switches rows 320 and 321 off,
 * {@see Version20260820150000} adds BRETIREDON empty and leaves the dates to
 * the retirement seeder, and the seeders run after all migrations, with a
 * catalog that no longer records the retirement. Both rows would stay off
 * for good. So the two rows are also switched on where they are as the
 * August migration left them (its ids, off, not selectable, no default, no
 * date) on a database the retirement seeder has never written to. That is
 * read from the other rows: after its first run dozens of them carry a date,
 * and before it only the two rows {@see Version20260923190000} dates itself.
 * On every other database a row without a date that is off was switched off
 * by an administrator, and stays off.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 * @see \App\Seed\ModelRetirementSeeder
 */
final class Version20261224110000 extends AbstractMigration
{
    private const SERVICE = 'xAI';

    /** The date ModelRetirementSeeder stamped on the two rows. */
    private const RETIRED_ON = '2026-08-20';

    /**
     * Tag => provider id of the two rows.
     *
     * @var array<string, string>
     */
    private const RESTORED_MODELS = [
        'text2sound' => 'grok-tts',
        'sound2text' => 'grok-stt',
    ];

    /**
     * Provider id => the id Version20260820120000 switched off.
     *
     * @var array<string, int>
     */
    private const SWITCHED_OFF_IN_AUGUST = [
        'grok-tts' => 320,
        'grok-stt' => 321,
    ];

    /**
     * True on a database with a retirement date the retirement seeder wrote.
     * Version20260923190000 writes this one date on these two rows itself,
     * so they say nothing. The inner LIMIT keeps the list a table of its
     * own: the statement around it writes to BMODELS.
     */
    private const SEEDER_HAS_RUN = <<<'SQL'
        EXISTS (
            SELECT 1
              FROM (
                    SELECT BID
                      FROM BMODELS
                     WHERE BRETIREDON IS NOT NULL
                       AND NOT (BID IN (190, 228) AND BRETIREDON = '2026-06-25')
                     LIMIT 1
                   ) AS dated_by_the_seeder
        )
        SQL;

    public function getDescription(): string
    {
        return 'Bring the xAI speech rows back (grok-tts, grok-stt): clear the retirement of 2026-08-20 '
            .'and set them active and selectable again (#4078).';
    }

    public function up(Schema $schema): void
    {
        foreach (self::RESTORED_MODELS as $tag => $providerId) {
            $row = [
                'service' => self::SERVICE,
                'tag' => $tag,
                'providerId' => $providerId,
                'retiredOn' => self::RETIRED_ON,
            ];

            $this->addSql(<<<'SQL'
                DELETE h
                  FROM BMODELHEALTH h
                 INNER JOIN BMODELS m ON m.BID = h.BMODELID
                 WHERE m.BSERVICE = :service
                   AND m.BTAG = :tag
                   AND BINARY m.BPROVID = :providerId
                   AND m.BRETIREDON = :retiredOn
                SQL, $row);

            $this->addSql(<<<'SQL'
                UPDATE BMODELS
                   SET BRETIREDON = NULL,
                       BACTIVE = 1,
                       BSELECTABLE = 1
                 WHERE BSERVICE = :service
                   AND BTAG = :tag
                   AND BINARY BPROVID = :providerId
                   AND BRETIREDON = :retiredOn
                SQL, $row);

            $this->restoreWithoutADate($tag, $providerId);
        }
    }

    /**
     * The upgrade in one step from before 2026-08-20: the row as
     * Version20260820120000 left it, on a database the retirement seeder
     * has never written to. Queued after the statements above, which leave
     * a row they restored switched on, so it is not matched here.
     */
    private function restoreWithoutADate(string $tag, string $providerId): void
    {
        $row = [
            'id' => self::SWITCHED_OFF_IN_AUGUST[$providerId],
            'service' => self::SERVICE,
            'tag' => $tag,
            'providerId' => $providerId,
        ];
        $asAugustLeftIt = <<<'SQL'
            m.BID = :id
               AND m.BSERVICE = :service
               AND m.BTAG = :tag
               AND BINARY m.BPROVID = :providerId
               AND m.BRETIREDON IS NULL
               AND m.BACTIVE = 0
               AND m.BSELECTABLE = 0
               AND m.BISDEFAULT = 0
            SQL;

        $this->addSql(
            'DELETE h FROM BMODELHEALTH h INNER JOIN BMODELS m ON m.BID = h.BMODELID WHERE '
            .$asAugustLeftIt.' AND NOT '.self::SEEDER_HAS_RUN,
            $row,
        );
        $this->addSql(
            'UPDATE BMODELS m SET m.BACTIVE = 1, m.BSELECTABLE = 1 WHERE '
            .$asAugustLeftIt.' AND NOT '.self::SEEDER_HAS_RUN,
            $row,
        );
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. The release before this one holds the two
        // entries in ModelCatalog::RETIREMENTS, and its retirement seeder
        // stamps the rows again on its next seed. Writing the date here would
        // leave this release with a retired row its catalog does not know.
    }
}
