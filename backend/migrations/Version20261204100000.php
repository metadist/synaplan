<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Move the default live voice model from GPT-Live to GPT-Live 1.1.
 *
 * DefaultModelConfigSeeder now binds DEFAULTMODEL.VOICE_LIVE to
 * `openai:gpt-live-1.1:voice2voice` (BID 459), but BCONFIG defaults are
 * bootstrap-only, so an existing install keeps GPT-Live (BID 389). OpenAI
 * marks that model deprecated; 1.1 uses the same endpoint, events and price.
 *
 * Only the install-wide binding (BOWNERID 0) that still points at BID 389 is
 * rewritten. An install that chose Gemini Live or another live voice model
 * is left alone, and so is a model a user picked for their own account.
 * Guarded on BID 459 being the active GPT-Live 1.1 row.
 */
final class Version20261204100000 extends AbstractMigration
{
    private const GPT_LIVE_BID = 389;
    private const GPT_LIVE_1_1_BID = 459;
    private const GPT_LIVE_1_1_PROVID = 'gpt-live-1.1';

    public function getDescription(): string
    {
        return 'Move DEFAULTMODEL.VOICE_LIVE from GPT-Live (389) to GPT-Live 1.1 (459).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BCONFIG
               SET BVALUE = :next
             WHERE BOWNERID = 0
               AND BGROUP = 'DEFAULTMODEL'
               AND BSETTING = 'VOICE_LIVE'
               AND BVALUE = :previous
               AND EXISTS (
                   SELECT 1
                     FROM BMODELS
                    WHERE BID = :nextId
                      AND BPROVID = :providerId
                      AND BTAG = 'voice2voice'
                      AND BACTIVE = 1
               )
        SQL, [
            'next' => (string) self::GPT_LIVE_1_1_BID,
            'previous' => (string) self::GPT_LIVE_BID,
            'nextId' => self::GPT_LIVE_1_1_BID,
            'providerId' => self::GPT_LIVE_1_1_PROVID,
        ], [
            'nextId' => ParameterType::INTEGER,
        ]);
    }

    public function down(Schema $schema): void
    {
        // Not revertible: a binding to GPT-Live 1.1 that an operator chose
        // cannot be told apart from one this migration wrote.
    }
}
