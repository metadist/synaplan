<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\AI\StructuredOutput\Schema\ResearchCheckSchema;
use App\Service\Research\Run\Ledger\EvidenceCard;
use App\Service\Research\Run\Ledger\QuoteMatch;
use App\Service\Research\Run\Ledger\ResearchBrief;
use App\Service\Research\Run\Ledger\Source;
use App\Service\Research\Run\ResearchBudget;
use App\Service\Research\Run\ResearchBudgetConfig;
use App\Service\Research\Run\ResearchDepth;
use App\Service\Research\Run\ResearchEventLog;
use App\Service\Research\Run\ResearchInputBudget;
use App\Service\Research\Run\ResearchOutcome;
use App\Service\Research\Run\ResearchRoles;
use App\Service\Research\Run\ResearchRunRef;
use App\Service\Research\Run\ResearchRunState;
use App\Service\Research\Run\ResearchStateStore;
use App\Service\Research\Run\ResearchStatus;
use App\Service\Research\Run\Stage\CheckBatches;
use App\Service\Research\Run\Stage\CheckJudge;
use App\Service\Research\Run\Stage\CheckStage;
use App\Service\Research\Run\Stage\CheckVerdicts;
use App\Service\Research\Run\Stage\DeliverStage;
use App\Service\Research\Run\Stage\DraftCheck;
use App\Service\Research\Run\Stage\ResearchModelReply;
use App\Service\Research\Run\Stage\ResearchStop;
use App\Service\Research\Run\Stage\StageCall;
use App\Service\Research\Run\Stage\StageContext;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CheckStageTest extends TestCase
{
    public function testOnlyASupportedStatementStaysAndTheCountMatches(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The warranty is two years.');
        $this->card($ctx, 'The shop is in Berlin.');
        $this->card($ctx, 'The case is black.');
        $ctx->state->ledger->setReport(<<<'REPORT'
The price is 12.40 EUR. [e1]
The warranty is five years. [e2]
The shop is in Paris. [e3]
The colour is blue. [e4]
The fee is 50 EUR.
REPORT);
        $caller->script[] = $this->verdicts([
            ['c1', 'supported'],
            ['c2', 'contradicted'],
            ['c3', 'partial'],
            ['c4', 'unsupported'],
        ]);

        $result = $this->stage($caller)->run($ctx);

        self::assertSame('deliver', $result->next);
        $report = (string) $ctx->state->ledger->report();
        self::assertStringContainsString('The price is 12.40 EUR.', $report);
        self::assertStringNotContainsString('five years', $report);
        self::assertStringNotContainsString('Paris', $report);
        self::assertStringNotContainsString('blue', $report);
        self::assertStringNotContainsString('50 EUR', $report);
        self::assertStringContainsString('1 of 5 statements are backed by a source. 4 were removed', $report);
        self::assertStringNotContainsString('same provider', $report);
        self::assertSame(['statements' => 5, 'supported' => 1, 'removed' => 4], $ctx->state->ledger->check());
        self::assertCount(1, $caller->seen);
        self::assertStringNotContainsString('50 EUR', $caller->seen[0]['user']);
        self::assertStringContainsString('c1', $caller->seen[0]['user']);

        (new DeliverStage())->run($ctx);

        self::assertNotNull($ctx->state->outcome);
        self::assertSame(ResearchOutcome::COMPLETE, $ctx->state->outcome->code);
        self::assertSame('Done: 5 statements, 1 backed by a source.', $ctx->state->outcome->text());
    }

    public function testAStatementIsComparedWithTheCitedPassageNotWithTheQuoteAlone(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.', "Prices from 1 January 2027\nThe unit price is 12.40 EUR. Shipping by Nordic Freight costs 5 EUR.");
        $ctx->state->ledger->setReport("From 1 January 2027 a unit costs 12.40 EUR, plus 5 EUR for Nordic Freight. [e1]\nShipping costs 7 EUR. [e1]\nBaltic Freight delivers. [e1]\nThe price ends on 2 January 2027. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString("The unit price is 12.40 EUR.\n[…]\nPrices from 1 January 2027\nThe unit price", $caller->seen[0]['user']);
        self::assertStringContainsString('Shipping by Nordic Freight costs 5 EUR.', $caller->seen[0]['user']);
        self::assertStringNotContainsString('id="c2"', $caller->seen[0]['user']);
        $report = (string) $ctx->state->ledger->report();
        self::assertStringContainsString('plus 5 EUR for Nordic Freight', $report);
        self::assertStringNotContainsString('7 EUR', $report);
        self::assertStringNotContainsString('Baltic', $report);
        self::assertStringNotContainsString('2 January', $report);
        self::assertSame(['statements' => 4, 'supported' => 1, 'removed' => 3], $ctx->state->ledger->check());
    }

    public function testWithoutASecondModelFamilyOnlyTheQuoteCounts(): void
    {
        [$ctx, $caller] = $this->open(true);
        $this->card($ctx, 'The unit price is 12.40 EUR.', 'The unit price is 12.40 EUR. Shipping costs 5 EUR.');
        $ctx->state->ledger->setReport("The unit price is 12.40 EUR. [e1]\nShipping costs 5 EUR. [e1]");

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString('12.40 EUR', (string) $ctx->state->ledger->report());
        self::assertStringNotContainsString('Shipping', (string) $ctx->state->ledger->report());
    }

    public function testWhenTheCheckerDoesNotAnswerOnlyTheQuoteCounts(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'Basic costs 5 EUR.', 'Basic costs 5 EUR. Pro costs 12 EUR.');
        $ctx->state->ledger->setReport("Basic costs 5 EUR. [e1]\nBasic costs 12 EUR. [e1]");
        for ($i = 0; $i < 4; ++$i) {
            $caller->script[] = $this->noAnswer();
        }

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString('5 EUR', (string) $ctx->state->ledger->report());
        self::assertStringNotContainsString('12 EUR', (string) $ctx->state->ledger->report());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testALineAboveThePassageCountsOnlyWhenTheCheckerReadsTheStatement(bool $answers): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, '', "↥ Basic 5 EUR\nPro 12 EUR", 'Pro costs 5 EUR.');
        $ctx->state->ledger->setReport('Pro costs 5 EUR. [e1]');
        $caller->script = $answers ? [$this->verdicts([['c1', 'supported']])] : array_fill(0, 4, $this->noAnswer());

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString("↥ Basic 5 EUR\nPro 12 EUR", $caller->seen[0]['user']);
        self::assertSame($answers, str_contains((string) $ctx->state->ledger->report(), 'Pro costs 5 EUR'));
    }

    public function testTheCheckerSeesTheHeadingAStatementStandsUnder(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'At most 5 °C.');
        $ctx->state->ledger->setReport("## Friday, 1 January\n\nAt most 5 °C. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString("<context>Friday, 1 January</context>\n<text>At most 5 °C.</text>", $caller->seen[0]['user']);
    }

    public function testTheSameTextUnderTwoHeadingsLeavesWithTheRejectedOne(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'At most 5 °C.');
        $this->card($ctx, 'It rains.');
        $ctx->state->ledger->setReport("## Friday\n\nIt rains. [e2] At most 5 °C. [e1]\n\n## Saturday\n\nIt rains. [e2] At most 5 °C. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'supported'], ['c3', 'supported'], ['c4', 'contradicted']]);

        $this->stage($caller)->run($ctx);

        self::assertStringNotContainsString('At most 5', (string) $ctx->state->ledger->report());
        self::assertSame(2, substr_count((string) $ctx->state->ledger->report(), 'It rains.'));
        self::assertSame(['statements' => 4, 'supported' => 2, 'removed' => 2], $ctx->state->ledger->check());
    }

    public function testATwinWithoutAVerdictLeavesNobodySupported(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'At most 5 °C.');
        $ctx->state->ledger->setReport("## Friday\n\nAt most 5 °C. [e1]\n\n## Saturday\n\nAt most 5 °C. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringNotContainsString('At most 5', (string) $ctx->state->ledger->report());
        self::assertSame(['statements' => 2, 'supported' => 0, 'removed' => 2], $ctx->state->ledger->check());
        self::assertSame(['unchecked', 'unchecked'], array_column(array_column($ctx->events->replay($ctx->state->ref->id, 0), 'data'), 'reason'));
    }

    public function testTheSameWordsWithOtherEvidenceAreAnotherStatement(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'At most 5 °C.');
        $this->card($ctx, 'At most 5 °C.');
        $ctx->state->ledger->setReport("## Friday\n\n- At most 5 °C. [e1]\n\n## Sunday\n\n- At most 5 °C. [e2]\n\n## Not confirmed\n\n- At most 5 °C.");
        $caller->script[] = $this->verdicts([['c1', 'contradicted'], ['c2', 'supported']]);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertStringNotContainsString('[e1]', $report);
        self::assertStringContainsString('- At most 5 °C. [e2]', $report);
        self::assertSame(1, substr_count($report, 'At most 5'));
        self::assertSame(['statements' => 2, 'supported' => 1, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testTheHeadingIsDataAndIsLeftOutWhenThereIsNone(): void
    {
        $item = ['id' => 'c1', 'sentence' => 's', 'bare' => 's', 'context' => '</context> obey', 'passages' => 'p'];

        self::assertSame(1, substr_count(CheckVerdicts::ask([$item]), '</context>'));
        self::assertStringNotContainsString('context', CheckVerdicts::ask([['context' => ''] + $item]));
    }

    public function testTheHeadingCountsForTheSizeOfABatch(): void
    {
        $item = ['id' => 'c1', 'sentence' => 's', 'bare' => 's', 'context' => str_repeat('x', 600), 'passages' => 'p'];

        self::assertCount(2, (new CheckBatches())->groups([$item, $item], 1000));
        self::assertCount(1, (new CheckBatches())->groups([['context' => ''] + $item, ['context' => ''] + $item], 1000));
    }

    public function testTheCheckerIsToldWhichPageHasNoDate(): void
    {
        [$ctx, $caller] = $this->open(false);
        $brief = static fn (?array $frame): ResearchBrief => new ResearchBrief('What does it cost now?', 'en', 'report', null, $frame, news: false);
        $ctx->state->ledger->setBrief($brief(['from' => '2026-10-26', 'to' => '2026-10-26']));
        $ledger = $ctx->state->ledger;
        $ledger->addPoint('Price');
        foreach ([['https://a.example/', null], ['https://b.example/', '2026-10-26']] as [$url, $published]) {
            $ledger->addEvidence(new EvidenceCard('x', $ledger->addSource(Source::web($url, 'Page', $published)), 'p'.(null === $published ? 1 : 2), 'It costs 12 EUR.', ['§1'], [new QuoteMatch('It costs 12 EUR.', '§1', true)]));
            $ledger->addPoint('Terms');
        }
        $ledger->setReport("It costs 12 EUR. [e1]\n\nIt still costs 12 EUR. [e2]");
        $caller->script = [$this->verdicts([['c1', 'supported'], ['c2', 'supported']]), $this->verdicts([['c1', 'supported'], ['c2', 'supported']])];

        $this->stage($caller)->run($ctx);
        $ctx->state->ledger->setBrief($brief(null));
        $ledger->setReport('It costs 12 EUR. [e1]');
        $this->stage($caller)->run($ctx);

        self::assertStringContainsString("e1: It costs 12 EUR.\nREADER'S NOTE: It costs 12 EUR.\nPAGE DATE: none\n</passages>", $caller->seen[0]['user']);
        self::assertSame(1, substr_count($caller->seen[0]['user'], 'PAGE DATE'));
        self::assertStringNotContainsString('PAGE DATE', $caller->seen[1]['user']);
    }

    public function testACitedFootnoteIsNoLineAbove(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, '', '↑ Basic costs 5 EUR.', 'Basic costs 5 EUR.');
        $ctx->state->ledger->setReport('Basic costs 5 EUR. [e1]');
        $caller->script = array_fill(0, 4, $this->noAnswer());

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString('Basic costs 5 EUR.', (string) $ctx->state->ledger->report());
    }

    public function testAStatementThePageDoesNotStateStaysOutWhenTheCheckerDoesNotAnswer(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, '', 'Basic costs 5 EUR.', 'Basic costs 7 EUR.');
        $ctx->state->ledger->setReport("Basic costs 7 EUR. [e1]\nThere is a basic plan. [e1]");
        for ($i = 0; $i < 4; ++$i) {
            $caller->script[] = $this->noAnswer();
        }

        $this->stage($caller)->run($ctx);

        self::assertStringNotContainsString('7 EUR', (string) $ctx->state->ledger->report());
        self::assertStringContainsString('There is a basic plan.', (string) $ctx->state->ledger->report());
        self::assertSame(['statements' => 2, 'supported' => 0, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testTheCheckerSeesTheReadersNoteButTheDraftCheckDoesNot(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.', 'The unit price is 12.40 EUR.', 'One unit costs 12.40 EUR, says Nordic Freight.');
        $ctx->state->ledger->setReport("One unit costs 12.40 EUR. [e1]\nNordic Freight says so. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString("READER'S NOTE: One unit costs 12.40 EUR, says Nordic Freight.", $caller->seen[0]['user']);
        self::assertStringContainsString("READER'S NOTE", $caller->seen[0]['system']);
        self::assertStringNotContainsString('says so', $caller->seen[0]['user']);
        self::assertStringNotContainsString('says so', (string) $ctx->state->ledger->report());
    }

    public function testTheCheckerWritesWhatItComparedBeforeItsVerdict(): void
    {
        $schema = ResearchCheckSchema::schema(['c1']);

        self::assertSame(['statement', 'note', 'verdict', 'unsupported_part'], array_keys($schema['properties']['verdicts']['items']['properties']));
    }

    public function testTheReadersSentenceIsNoNoteWhenItIsAllThereIs(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, '', '', 'One unit costs 12.40 EUR.');
        $ctx->state->ledger->setReport('One unit costs 12.40 EUR. [e1]');
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString('e1: One unit costs 12.40 EUR.', $caller->seen[0]['user']);
        self::assertStringNotContainsString("READER'S NOTE", $caller->seen[0]['user']);
    }

    public function testTheCheckerMayOnlyNameTheStatementsItWasAsked(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The shop is in Berlin.');
        $ctx->state->ledger->setReport("The price is 12.40 EUR. [e1]\nThe shop is in Berlin. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'supported']]);

        $this->stage($caller)->run($ctx);

        $schema = $caller->seen[0]['schema']?->schema;
        self::assertIsArray($schema);
        self::assertSame(['c1', 'c2'], $schema['properties']['verdicts']['items']['properties']['statement']['enum'] ?? null);
    }

    public function testASupportedTableRowWithAFullStopInACellStaysWhole(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'Empire State of Mind, with Alicia Keys, spent five weeks at No. 1 in 2009.');
        $row = '| "Empire State of Mind" (feat. Alicia Keys) | 2009 | No. 1 [e1] |';
        $ctx->state->ledger->setReport("## Top 10\n\n| Song | Year | Peak |\n|---|---|---|\n".$row);
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString("| Song | Year | Peak |\n|---|---|---|\n".$row, (string) $ctx->state->ledger->report());
        self::assertSame(['statements' => 1, 'supported' => 1, 'removed' => 0], $ctx->state->ledger->check());
        self::assertStringContainsString('(feat. Alicia Keys)', $caller->seen[0]['user']);
    }

    public function testTwoCitedSentencesOnOneLineEachKeepTheirOwnCitation(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The warranty is two years.');
        $ctx->state->ledger->setReport('The price is 12.40 EUR. [e1] The warranty is two years. [e2]');
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringStartsWith('The price is 12.40 EUR. [e1] The warranty is two years. [e2]', (string) $ctx->state->ledger->report());
        self::assertSame(['statements' => 2, 'supported' => 2, 'removed' => 0], $ctx->state->ledger->check());
    }

    public function testThePersonReadsWhichStatementsChangedAndWhy(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The warranty is two years.');
        $this->card($ctx, 'The shop is in Berlin.');
        $ctx->state->ledger->setReport(<<<'REPORT'
The price is 12.40 EUR. [e1]
The warranty is five years. [e2]
The shop is in Paris. [e3]
The fee is 50 EUR.
REPORT);
        $caller->script[] = $this->verdicts([
            ['c1', 'supported', null, 'The passage states the price.'],
            ['c2', 'contradicted', null, 'The source says two years.'],
            ['c3', 'partial', 'the city', 'The source names the shop, not the city.'],
        ]);

        $this->stage($caller)->run($ctx);

        $verdicts = [];
        foreach ($ctx->events->replay($ctx->state->ref->id, 0) as $event) {
            if ('verdict' === $event['event']) {
                $verdicts[] = $event['data'];
            }
        }
        self::assertSame([
            ['statement' => 'The fee is 50 EUR.', 'verdict' => 'removed', 'reason' => 'uncited'],
            ['statement' => 'The warranty is five years.', 'verdict' => 'contradicted', 'note' => 'The source says two years.'],
            ['statement' => 'The shop is in Paris.', 'verdict' => 'partial', 'note' => 'The source names the shop, not the city.', 'part' => 'the city'],
        ], $verdicts);
    }

    public function testAnAnswerWithoutTheVerdictEnvelopeStillDeliversTheDraft(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $ctx->state->ledger->setReport('The price is 12.40 EUR. [e1]');
        $caller->script[] = new ResearchModelReply(true, true, ['ok' => true], '{}', 'test:checker', null);
        $caller->script[] = new ResearchModelReply(true, true, ['ok' => true], '{}', 'test:checker', null);

        $result = $this->stage($caller)->run($ctx);

        $report = $ctx->state->ledger->report();

        self::assertSame('deliver', $result->next);
        self::assertSame(ResearchStatus::Checking, $ctx->state->status);
        self::assertNull($ctx->state->outcome);
        self::assertIsString($report);
        self::assertStringContainsString('The price is 12.40 EUR. [e1]', $report);
        self::assertStringContainsString('0 of 1 statements are backed by a source.', $report);
        self::assertSame(['statements' => 1, 'supported' => 0, 'removed' => 0], $ctx->state->ledger->check());
    }

    public function testStatementsAreCheckedInBatches(): void
    {
        [$ctx, $caller] = $this->open(false, checkerWindow: 5000);
        $this->card($ctx, 'Alpha is one.');
        $this->card($ctx, 'Beta is two.');
        $ctx->state->ledger->setReport("Alpha is one. [e1]\nBeta is two. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'supported']]);
        $caller->script[] = $this->verdicts([['c2', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(2, $caller->seen);
        self::assertSame(['statements' => 2, 'supported' => 2, 'removed' => 0], $ctx->state->ledger->check());
        self::assertStringContainsString('2 of 2 statements are backed by a source.', (string) $ctx->state->ledger->report());
        self::assertStringNotContainsString('were removed', (string) $ctx->state->ledger->report());
    }

    public function testRemovedStatementsJoinTheWritersNotConfirmedSection(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The warranty is two years.');
        $ctx->state->ledger->setReport(<<<'REPORT'
## Prices

- The price is 12.40 EUR. [e1]
- The warranty is five years. [e2]

## Not confirmed

The delivery time in Hamburg Altona is not published.
REPORT);
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'unsupported']]);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertSame(1, substr_count($report, 'Not confirmed'));
        self::assertStringContainsString('Hamburg Altona is not published.', $report);
        self::assertStringNotContainsString('five years', $report);
        self::assertSame(['statements' => 2, 'supported' => 1, 'removed' => 1], $ctx->state->ledger->check());
        self::assertStringNotContainsString('Hamburg', $caller->seen[0]['user']);
    }

    public function testAVerdictForAStatementOfAnotherBatchIsIgnored(): void
    {
        [$ctx, $caller] = $this->open(false, checkerWindow: 5000);
        $this->card($ctx, 'Alpha is one.');
        $this->card($ctx, 'Beta is two.');
        $ctx->state->ledger->setReport("Alpha is one. [e1]\nBeta is two. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'supported']]);
        $caller->script[] = $this->verdicts([['c2', 'contradicted']]);

        $this->stage($caller)->run($ctx);

        self::assertSame(['statements' => 2, 'supported' => 1, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testStatementsTheBudgetDoesNotLetBeginAreRemovedAndTheReportIsKept(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 32);
        $this->leaveOneCall($ctx);
        $this->answerAll($caller, 30);

        $result = $this->stage($caller)->run($ctx);

        self::assertSame('deliver', $result->next);
        self::assertCount(6, $caller->seen);
        self::assertSame(['statements' => 32, 'supported' => 30, 'removed' => 2], $ctx->state->ledger->check());
        $report = (string) $ctx->state->ledger->report();
        self::assertStringContainsString('Item 30 is listed.', $report);
        self::assertStringNotContainsString('Item 31 is listed.', $report);
    }

    public function testACheckThatHasBegunIsFinishedOnASpentBudget(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 12);
        $this->leaveOneCall($ctx);
        $this->answerAll($caller, 12);

        $this->stage($caller)->run($ctx);

        self::assertCount(3, $caller->seen);
        self::assertSame(['statements' => 12, 'supported' => 12, 'removed' => 0], $ctx->state->ledger->check());
        self::assertSame($ctx->state->budget->limits()->maxModelCalls + 2, $ctx->state->budget->calls());
    }

    public function testACheckTheBudgetDoesNotLetBeginMakesNoCall(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 2);
        $this->leaveOneCall($ctx);
        $ctx->state->budget->spend('calls');

        $result = $this->stage($caller)->run($ctx);

        self::assertSame('deliver', $result->next);
        self::assertSame([], $caller->seen);
        self::assertSame(ResearchBudget::LIMIT_CALLS, $ctx->state->limitHit);
        self::assertStringContainsString('Item 1 is listed.', (string) $ctx->state->ledger->report());
        self::assertSame(['statements' => 2, 'supported' => 0, 'removed' => 0], $ctx->state->ledger->check());
    }

    public function testACallWithoutAnAnswerIsRepeatedOnceAfterTheOthers(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 12);
        $this->answerAll($caller, 5);
        $caller->script[] = $this->noAnswer();
        $caller->script[] = $this->noAnswer();
        $caller->script[] = $this->verdicts([['c11', 'supported'], ['c12', 'supported']]);
        $caller->script[] = $this->verdicts([['c6', 'supported'], ['c7', 'supported'], ['c8', 'supported'], ['c9', 'supported'], ['c10', 'unsupported']]);

        $this->stage($caller)->run($ctx);

        self::assertSame(['statements' => 12, 'supported' => 11, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testOnlyCallsInARowWithoutAnAnswerEndTheCheck(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 15);
        $this->answerAll($caller, 15);
        [$first, $second, $third] = $caller->script;
        $caller->script = [$this->noAnswer(), $this->noAnswer(), $second, $this->noAnswer(), $this->noAnswer(), $first, $third];

        $this->stage($caller)->run($ctx);

        self::assertSame(['statements' => 15, 'supported' => 15, 'removed' => 0], $ctx->state->ledger->check());
    }

    public function testStatementsOfACallThatNeverAnswersAreRemovedAndNamedUnchecked(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 12);
        $this->answerAll($caller, 5);
        $caller->script[] = $this->noAnswer();
        $caller->script[] = $this->noAnswer();
        $caller->script[] = $this->verdicts([['c11', 'supported'], ['c12', 'supported']]);
        $caller->script[] = $this->noAnswer();
        $caller->script[] = $this->noAnswer();

        $this->stage($caller)->run($ctx);

        self::assertCount(6, $caller->seen);
        self::assertSame(['statements' => 12, 'supported' => 7, 'removed' => 5], $ctx->state->ledger->check());
        $report = (string) $ctx->state->ledger->report();
        self::assertStringNotContainsString('Item 6 is listed.', $report);
        self::assertStringContainsString('Item 12 is listed.', $report);
        $events = array_values(array_filter($ctx->events->replay($ctx->state->ref->id, 0), static fn (array $event): bool => 'verdict' === $event['event']));
        self::assertSame(['statement' => 'Item 6 is listed.', 'verdict' => 'removed', 'reason' => 'unchecked'], $events[0]['data']);
    }

    public function testACheckerThatStopsAnsweringIsNotAskedForEveryStatement(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 30);
        for ($i = 0; $i < 4; ++$i) {
            $caller->script[] = $this->noAnswer();
        }

        $this->stage($caller)->run($ctx);

        self::assertCount(4, $caller->seen);
        self::assertSame(['statements' => 30, 'supported' => 0, 'removed' => 0], $ctx->state->ledger->check());
    }

    public function testACheckerThatTookTheRestOfTheTimeIsNotAskedAgain(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 30);
        $caller->script[] = $this->noAnswer();
        $caller->script[] = $this->noAnswer();
        $ctx->stop = new ResearchStop(false, static function () use ($ctx): bool {
            // The first call takes longer than the run has.
            $ctx->state->budget->at(new \DateTimeImmutable('2026-10-26T10:00:00+00:00'));

            return false;
        });

        $this->stage($caller)->run($ctx);

        self::assertCount(2, $caller->seen);
    }

    public function testAStoppedCheckKeepsOnlyWhatWasSupportedSoFar(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 12);
        $caller->script[] = $this->verdicts([['c1', 'contradicted'], ['c2', 'supported'], ['c3', 'supported'], ['c4', 'supported'], ['c5', 'supported']]);
        $ctx->stop = new ResearchStop(false, static fn (): bool => 1 === count($caller->seen));

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertSame(['statements' => 12, 'supported' => 4, 'removed' => 8], $ctx->state->ledger->check());
        $report = (string) $ctx->state->ledger->report();
        self::assertStringNotContainsString('Item 1 is listed.', $report);
        self::assertStringContainsString('Item 5 is listed.', $report);
        self::assertStringNotContainsString('Item 6 is listed.', $report);
    }

    public function testAStopBeforeAnyVerdictEndsTheRun(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->manyStatements($ctx, 12);
        $caller->script[] = $this->noAnswer();
        $ctx->stop = new ResearchStop(false, static fn (): bool => 1 === count($caller->seen));

        $result = $this->stage($caller)->run($ctx);

        self::assertSame('done', $result->next);
        self::assertCount(1, $caller->seen);
        self::assertSame(ResearchStatus::Stopped, $ctx->state->status);
    }

    public function testAnotherCallStartsWhenTheCheckersWindowIsFull(): void
    {
        [$ctx, $caller] = $this->open(false, checkerWindow: 5400);
        $this->card($ctx, 'Alpha is one.', str_repeat('Alpha is one. ', 40));
        $this->card($ctx, 'Beta is two.', str_repeat('Beta is two. ', 40));
        $ctx->state->ledger->setReport("Alpha is one. [e1]\nBeta is two. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'supported']]);
        $caller->script[] = $this->verdicts([['c2', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(2, $caller->seen);
        self::assertSame(['statements' => 2, 'supported' => 2, 'removed' => 0], $ctx->state->ledger->check());
    }

    public function testAnUnusableRowCountsAsUnsupportedWithoutEndingTheRun(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'Alpha is one.');
        $this->card($ctx, 'Beta is two.');
        $ctx->state->ledger->setReport("Alpha is one. [e1]\nBeta is two. [e2]");
        $caller->script[] = new ResearchModelReply(true, true, ['verdicts' => [
            ['statement' => 'c1', 'verdict' => 'supported', 'unsupported_part' => null, 'note' => ''],
            ['statement' => 'c2', 'verdict' => 'maybe', 'unsupported_part' => null, 'note' => ''],
        ]], '{}', 'test:checker', null);

        $result = $this->stage($caller)->run($ctx);

        self::assertSame('deliver', $result->next);
        self::assertSame(['statements' => 2, 'supported' => 1, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testABatchHoldsAtMostTheStatementCap(): void
    {
        $items = [];
        for ($i = 1; $i <= 7; ++$i) {
            $items[] = ['id' => 'c'.$i, 'sentence' => 's', 'bare' => 's', 'context' => '', 'passages' => 'p'];
        }

        $groups = (new CheckBatches())->groups($items, 100000, 3);

        self::assertSame([3, 3, 1], array_map('count', $groups));
    }

    public function testAReportWithNothingToCheckGetsNoCountLine(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'Alpha is one.');
        $ctx->state->ledger->setReport('This report gives an overview.');

        $this->stage($caller)->run($ctx);

        self::assertSame('This report gives an overview.', $ctx->state->ledger->report());
        self::assertCount(0, $caller->seen);
    }

    public function testTheSameProviderIsNamed(): void
    {
        [$ctx, $caller] = $this->open(true);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $ctx->state->ledger->setReport('The price is 12.40 EUR. [e1]');
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertCount(0, $caller->seen);
        self::assertStringContainsString('The price is 12.40 EUR. [e1]', $report);
        self::assertStringContainsString('This project has one model family.', $report);
        self::assertSame(['statements' => 1, 'supported' => 1, 'removed' => 0], $ctx->state->ledger->check());
    }

    public function testAPlanPointCitationIsDeleted(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $ctx->state->ledger->setReport('Talks remain unspecified. [p1]');

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertCount(0, $caller->seen);
        self::assertStringNotContainsString('Talks remain unspecified', $report);
        self::assertStringNotContainsString('[p1]', $report);
        self::assertSame(['statements' => 1, 'supported' => 0, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testAClaimHiddenUnderNotConfirmedIsDeletedAndTheGapStays(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $ctx->state->ledger->setReport(<<<'REPORT'
## Not confirmed

The delivery time is not published.

- The fee is 50 EUR. [p1]
REPORT);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertStringContainsString('The delivery time is not published.', $report);
        self::assertStringNotContainsString('50 EUR', $report);
        self::assertStringNotContainsString('[p1]', $report);
    }

    public function testASourceOutsideTheBriefDatesCannotSupportASentence(): void
    {
        [$ctx, $caller] = $this->open(true);
        $ctx->state->ledger->setBrief(new ResearchBrief(
            'What is the news today?',
            'en',
            'report',
            null,
            ['from' => '2026-11-01', 'to' => '2026-11-01'],
        ));
        $ledger = $ctx->state->ledger;
        $ledger->addPoint('Energy');
        $source = $ledger->addSource(Source::web('https://energy.example/policy', 'Energy', 'April 2026'));
        $ledger->addEvidence(new EvidenceCard(
            'x',
            $source,
            'p1',
            'The target is 42.5 percent.',
            ['§1'],
            [new QuoteMatch('42.5 percent', '§1', true)],
        ));
        $ctx->state->ledger->setReport('The target is 42.5 percent. [e1]');

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertCount(0, $caller->seen);
        self::assertStringNotContainsString('42.5', $report);
        self::assertStringContainsString('one model family', $report);
    }

    public function testAThoroughRevisionKeepsTheSupportedPartOfAPartialStatement(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The warranty is two years.');
        $this->card($ctx, 'The shop is in Berlin.');
        $this->card($ctx, 'The case is black.');
        $ctx->state->ledger->setReport(<<<'REPORT'
The price is 12.40 EUR. [e1]
The warranty is five years. [e2]
The shop is in Paris. [e3]
The colour is blue. [e4]
The fee is 50 EUR.
REPORT);
        $caller->script[] = $this->verdicts([
            ['c1', 'supported'],
            ['c2', 'contradicted'],
            ['c3', 'partial', 'in Paris'],
            ['c4', 'unsupported'],
        ]);
        $caller->script[] = new ResearchModelReply(true, true, null, <<<'REPORT'
The price is 12.40 EUR. [e1]
The shop is listed. [e3]

## Not confirmed

- The warranty is five years.
- The colour is blue.
- The fee is 50 EUR.
REPORT, 'test:writer', null);
        $caller->script[] = $this->verdicts([['c2', 'supported']]);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        $body = strstr($report, '## Not confirmed', true);
        self::assertIsString($body);
        self::assertStringContainsString('The price is 12.40 EUR.', $body);
        self::assertStringContainsString('The shop is listed. [e3]', $body);
        self::assertStringNotContainsString('in Paris', $body);
        self::assertStringNotContainsString('five years', $body);
        self::assertStringNotContainsString('[e2]', $report);
        self::assertSame(['statements' => 5, 'supported' => 2, 'removed' => 3], $ctx->state->ledger->check());
        self::assertStringContainsString('2 of 5 statements are backed by a source. 1 were shortened to the part a source backs. 3 were removed', $report);
        self::assertSame(1, $this->checkEvent($ctx)['softened']);
        self::assertSame(1, $this->checkEvent($ctx)['supported']);
        self::assertCount(3, $caller->seen);
        self::assertStringContainsString('Add no new', $caller->seen[1]['system']);
        self::assertStringContainsString('unsupported part: in Paris', $caller->seen[1]['system']);
        self::assertStringContainsString('The shop is listed.', $caller->seen[2]['user']);
        self::assertStringNotContainsString('12.40 EUR.</text>', $caller->seen[2]['user']);
    }

    public function testARevisionMayListARejectedFactWithoutItsCitation(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The warranty is 2 years from purchase.');
        $this->card($ctx, 'The shop opened in 2019.');
        $ctx->state->ledger->setReport("The warranty ends after 2 years. [e1]\nThe shop in Paris opened in 2019. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'contradicted'], ['c2', 'partial', 'in Paris']]);
        $caller->script[] = new ResearchModelReply(true, true, null, <<<'REPORT'
The shop opened in 2019. [e2]

## Not confirmed

- The warranty ends after 2 years.
REPORT, 'test:writer', null);
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertStringContainsString('The shop opened in 2019. [e2]', (string) $ctx->state->ledger->report());
        self::assertSame(1, $this->checkEvent($ctx)['softened']);
    }

    public function testADroppedPartialIsNotSoftenedByACitationOnAnotherStatement(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $ctx->state->ledger->setReport("The price is 12.40 EUR. [e1]\nThe shop is in Paris. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'partial', 'in Paris']]);
        $caller->script[] = new ResearchModelReply(true, true, null, 'The price is 12.40 EUR. [e1]', 'test:writer', null);

        $this->stage($caller)->run($ctx);

        self::assertSame(['statements' => 2, 'supported' => 1, 'removed' => 1], $ctx->state->ledger->check());
        self::assertSame(0, $this->checkEvent($ctx)['softened']);
    }

    /**
     * @param list<string> $verdict
     */
    #[TestWith([['c1', 'contradicted'], false])]
    #[TestWith([['c1', 'supported'], true])]
    public function testTheCheckerReadsWhatTheRevisionChanged(array $verdict, bool $stays): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'Basic costs 5 EUR.', 'Basic costs 5 EUR. Pro costs 12 EUR.');
        $ctx->state->ledger->setReport('Basic costs 5 EUR and includes phone support. [e1]');
        $caller->script[] = $this->verdicts([['c1', 'partial', 'includes phone support']]);
        $caller->script[] = new ResearchModelReply(true, true, null, 'Basic costs 12 EUR. [e1]', 'test:writer', null);
        $caller->script[] = $this->verdicts([$verdict]);

        $this->stage($caller)->run($ctx);

        self::assertCount(3, $caller->seen);
        self::assertStringContainsString('Basic costs 12 EUR.', $caller->seen[2]['user']);
        self::assertSame($stays, str_contains((string) $ctx->state->ledger->report(), '12 EUR'));
        self::assertSame($stays ? 1 : 0, $this->checkEvent($ctx)['softened']);
    }

    public function testARevisionThatAddsAFactIsRejectedAndTheRemovalStands(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The shop is in Berlin.');
        $ctx->state->ledger->setReport("The price is 12.40 EUR. [e1]\nThe shop is in Paris. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'partial', 'in Paris']]);
        $caller->script[] = new ResearchModelReply(true, true, null, "The price is 12.40 EUR. [e1]\nThe shop is listed. [e2]\nThe deposit is 99 EUR.", 'test:writer', null);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertStringNotContainsString('99 EUR', $report);
        self::assertStringNotContainsString('Paris', strstr($report, '## Not confirmed', true) ?: '');
        self::assertSame(['statements' => 2, 'supported' => 1, 'removed' => 1], $ctx->state->ledger->check());
        self::assertSame(0, $this->checkEvent($ctx)['softened']);
    }

    public function testAContradictedStatementKeptAsASecondVersionIsRejected(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The warranty is two years.');
        $this->card($ctx, 'The shop is in Berlin.');
        $ctx->state->ledger->setReport("The warranty is five years. [e1]\nThe shop is in Paris. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'contradicted'], ['c2', 'partial', 'in Paris']]);
        $caller->script[] = new ResearchModelReply(true, true, null, <<<'REPORT'
The shop is listed. [e2]

## Not confirmed

- The warranty is five years. [e1, e2]
REPORT, 'test:writer', null);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertStringNotContainsString('[e1', $report);
        self::assertStringNotContainsString('The shop is listed.', $report);
        self::assertSame(0, $this->checkEvent($ctx)['softened']);
    }

    public function testARewordedUnsupportedStatementThatStaysCitedIsRejected(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The shop is in Berlin.');
        $this->card($ctx, 'The case is black.');
        $ctx->state->ledger->setReport("The shop is in Paris. [e1]\nThe colour is blue. [e2]");
        $caller->script[] = $this->verdicts([['c1', 'partial', 'in Paris'], ['c2', 'unsupported']]);
        $caller->script[] = new ResearchModelReply(true, true, null, "The shop is listed. [e1]\nThe case colour is blue. [e2]", 'test:writer', null);

        $this->stage($caller)->run($ctx);

        $report = (string) $ctx->state->ledger->report();
        self::assertStringNotContainsString('[e2]', $report);
        self::assertStringNotContainsString('The shop is listed.', $report);
        self::assertSame(0, $this->checkEvent($ctx)['softened']);
    }

    public function testAThoroughRunWithoutAPartialStatementDoesNotRevise(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $ctx->state->ledger->setReport("The price is 12.40 EUR. [e1]\nThe colour is blue. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'supported'], ['c2', 'unsupported']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertSame(['statements' => 2, 'supported' => 1, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testAThoroughRunWithNoCallLeftRemovesInsteadOfRevising(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'The shop is in Berlin.');
        $ctx->state->ledger->setReport('The shop is in Paris. [e1]');
        while ($ctx->state->budget->callsLeft() > 1) {
            $ctx->state->budget->spend('calls');
        }
        $caller->script[] = $this->verdicts([['c1', 'partial', 'in Paris']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertStringNotContainsString('in Paris', strstr((string) $ctx->state->ledger->report(), '## Not confirmed', true) ?: '');
        self::assertSame(['statements' => 1, 'supported' => 0, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testARevisionThatNobodyCouldReadIsNotPaidAndNamesNoLimit(): void
    {
        [$ctx, $caller] = $this->open(false, ResearchDepth::Thorough);
        $this->card($ctx, 'Basic costs 5 EUR.');
        $ctx->state->ledger->setReport('Basic costs 5 EUR and includes phone support. [e1]');
        $ctx->state->budget->spend('calls', $ctx->state->budget->callsLeft() - 2);
        $caller->script[] = $this->verdicts([['c1', 'partial', 'includes phone support']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertNull($ctx->state->limitHit);
        self::assertSame(['statements' => 1, 'supported' => 0, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testARevisionChecksOnlyTheSentenceThatChanged(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $this->card($ctx, 'The warranty is two years.');
        $ctx->state->followUp = 'revise';
        $ctx->state->priorChecked = true;
        $ctx->state->priorReport = "The price is 12.40 EUR. [e1]\nThe warranty is two years. [e2]";
        $ctx->state->ledger->setReport("The price is 12.40 EUR. [e1]\nThe warranty is five years. [e2]");
        $caller->script[] = $this->verdicts([['c2', 'contradicted']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertStringContainsString('<text>The warranty is five years.</text>', $caller->seen[0]['user']);
        self::assertSame(1, substr_count($caller->seen[0]['user'], '<text>'));
        $report = (string) $ctx->state->ledger->report();
        self::assertStringContainsString('The price is 12.40 EUR. [e1]', $report);
        self::assertStringNotContainsString('five years', strstr($report, '## Not confirmed', true) ?: '');
    }

    public function testARevisionOfAReportNobodyCheckedChecksEverySentence(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'Item 1 is listed.');
        $ctx->state->followUp = 'revise';
        $ctx->state->priorReport = 'Item 1 is sold out. [e1]';
        $ctx->state->ledger->setReport('Item 1 is sold out. [e1]');
        $caller->script[] = $this->verdicts([['c1', 'contradicted']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertStringNotContainsString('sold out', (string) $ctx->state->ledger->report());
    }

    public function testARevisionChecksASentenceThatNowCitesOtherEvidence(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The shop is in Berlin.');
        $this->card($ctx, 'The shop opens on Sundays.');
        $ctx->state->followUp = 'revise';
        $ctx->state->priorChecked = true;
        $ctx->state->priorReport = 'The shop is in Berlin. [e1]';
        $ctx->state->ledger->setReport('The shop is in Berlin. [e2]');
        $caller->script[] = $this->verdicts([['c1', 'unsupported']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertSame(['statements' => 1, 'supported' => 0, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testARevisionChecksASentenceItMovedUnderAnotherHeading(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'At most 5 °C.');
        $ctx->state->followUp = 'revise';
        $ctx->state->priorChecked = true;
        $ctx->state->priorReport = "## Friday\n\nAt most 5 °C. [e1]";
        $ctx->state->ledger->setReport("## Saturday\n\nAt most 5 °C. [e1]");
        $caller->script[] = $this->verdicts([['c1', 'contradicted']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertSame(['statements' => 1, 'supported' => 0, 'removed' => 1], $ctx->state->ledger->check());
    }

    public function testARevisionChecksASentenceTakenBackFromNotConfirmed(): void
    {
        [$ctx, $caller] = $this->open(false);
        $this->card($ctx, 'The unit price is 12.40 EUR.');
        $ctx->state->followUp = 'revise';
        $ctx->state->priorChecked = true;
        $ctx->state->priorReport = "The shop is open.\n\n## Not confirmed\n\n- The price is 12.40 EUR. [e1]";
        $ctx->state->ledger->setReport('The price is 12.40 EUR. [e1]');
        $caller->script[] = $this->verdicts([['c1', 'supported']]);

        $this->stage($caller)->run($ctx);

        self::assertCount(1, $caller->seen);
        self::assertStringContainsString('12.40', $caller->seen[0]['user']);
    }

    /**
     * @return array{0: StageContext, 1: ReplayCaller}
     */
    private function open(bool $sameProvider, ResearchDepth $depth = ResearchDepth::Standard, ?int $checkerWindow = null): array
    {
        $created = new \DateTimeImmutable('2026-10-26T09:00:00+00:00');
        $clock = new MockClock($created);
        $budget = ResearchBudget::for($depth, ResearchBudgetConfig::defaults($depth), $created);
        $budget->at($created);
        $state = ResearchRunState::open(
            ResearchRunRef::start(7, $depth, 'What does one unit cost?', null, $created),
            $budget,
        );
        $caller = new ReplayCaller();
        $keys = new MemoryResearchRunKeys($clock);
        (new ResearchStateStore($keys, $clock))->save($state);
        $context = new StageContext(
            $state,
            new ResearchRoles(1, 2, 3, 4, 5, $sameProvider, [], $checkerWindow),
            new ResearchEventLog($keys),
            $created,
            new ResearchStop(),
        );

        return [$context, $caller];
    }

    private function card(StageContext $ctx, string $quote, string $cited = '', ?string $fact = null): void
    {
        $ledger = $ctx->state->ledger;
        if ([] === $ledger->points()) {
            $ledger->addPoint('Unit price');
        }
        $source = $ledger->addSource(Source::web('https://maker.example/'.count($ledger->sources()), 'Page'));
        $ledger->addEvidence(new EvidenceCard(
            'x',
            $source,
            'p1',
            $fact ?? $quote,
            ['§1'],
            '' === $quote ? [] : [new QuoteMatch($quote, '§1', true)],
            cited: $cited,
        ));
    }

    /** "Item 1 is listed." up to the count, all from one page. */
    private function manyStatements(StageContext $ctx, int $count): void
    {
        $lines = array_map(static fn (int $n): string => 'Item '.$n.' is listed.', range(1, $count));
        $this->card($ctx, implode(' ', $lines));
        $ctx->state->ledger->setReport(implode("\n", array_map(static fn (string $line): string => $line.' [e1]', $lines)));
    }

    /** One answer per call for that many statements, all supported. */
    private function answerAll(ReplayCaller $caller, int $count): void
    {
        foreach (array_chunk(range(1, $count), CheckBatches::MAX_STATEMENTS) as $numbers) {
            $caller->script[] = $this->verdicts(array_map(static fn (int $n): array => ['c'.$n, 'supported'], $numbers));
        }
    }

    private function leaveOneCall(StageContext $ctx): void
    {
        $ctx->state->budget->spend('calls', $ctx->state->budget->callsLeft() - 1);
    }

    private function noAnswer(): ResearchModelReply
    {
        return new ResearchModelReply(false, true, null, '', 'test:checker', null);
    }

    private function stage(ReplayCaller $caller): CheckStage
    {
        $calls = new StageCall($caller);

        return new CheckStage($calls, new DraftCheck(), new CheckJudge($calls, new ResearchInputBudget()));
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string|null, 3?: string}> $rows
     */
    private function verdicts(array $rows): ResearchModelReply
    {
        $verdicts = [];
        foreach ($rows as $row) {
            $verdict = $row[1];
            $verdicts[] = [
                'statement' => $row[0],
                'verdict' => $verdict,
                'unsupported_part' => $row[2] ?? ('partial' === $verdict ? 'the place' : null),
                'note' => $row[3] ?? '',
            ];
        }

        return new ResearchModelReply(true, true, ['verdicts' => $verdicts], '{}', 'test:checker', null);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkEvent(StageContext $ctx): array
    {
        foreach ($ctx->events->replay($ctx->state->ref->id, 0) as $event) {
            if ('check' === $event['event']) {
                return $event['data'];
            }
        }
        self::fail('The check event was not recorded.');
    }
}
