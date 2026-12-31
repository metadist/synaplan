<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Service\Research\Run\Ledger\EvidenceCard;
use App\Service\Research\Run\Ledger\EvidenceLedger;
use App\Service\Research\Run\Ledger\Source;
use App\Service\Research\Run\ResearchOutcome;
use App\Service\Research\Run\ResearchRunState;
use App\Service\Research\Run\ResearchRunView;
use App\Service\Research\Run\ResearchStatus;

/**
 * The run view goes to the client as JSON, and the contract calls
 * `outcome.params` and `models` objects. An empty one must not become `[]`.
 */
final class ResearchRunViewTest extends ResearchUnitCase
{
    public function testAnOutcomeWithoutParamsSendsAnEmptyObject(): void
    {
        foreach ([
            [ResearchStatus::Stopped, ResearchOutcome::STOPPED_BY_USER],
            [ResearchStatus::Failed, ResearchOutcome::FAILED_NOTHING_FOUND],
        ] as [$status, $code]) {
            $state = $this->openRun();
            $state->finish($status, new ResearchOutcome($code));

            $json = $this->encode($state);

            self::assertStringContainsString('"params":{}', $json, $code);
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            self::assertIsObject($decoded);
            self::assertInstanceOf(\stdClass::class, $decoded->outcome->params, $code);
        }
    }

    public function testARunWithoutAModelYetSendsAnEmptyModelsObject(): void
    {
        $json = $this->encode($this->openRun());

        self::assertStringContainsString('"models":{}', $json);
        self::assertStringContainsString('"outcome":null', $json);
    }

    public function testFilledParamsAndModelsKeepTheirValues(): void
    {
        $state = $this->openRun();
        $state->ledger->setModel('sorter', 'groq:openai/gpt-oss-120b');
        $state->finish(ResearchStatus::Complete, new ResearchOutcome(ResearchOutcome::COMPLETE, [
            'statements' => 35,
            'supported' => 33,
        ]));

        $view = ResearchRunView::one($state, false, false, null);

        self::assertSame(['sorter' => 'groq:openai/gpt-oss-120b'], $view['models']);
        self::assertIsArray($view['outcome']);
        self::assertSame(['statements' => 35, 'supported' => 33], $view['outcome']['params']);
        self::assertSame(ResearchOutcome::COMPLETE, $view['outcome']['code']);
        self::assertNotSame('', $view['outcome']['text']);
    }

    public function testTheWordsOfAPageStayWithTheRunAndOutOfTheView(): void
    {
        $state = $this->openRun();
        $state->ledger->addPoint('Unit price');
        $source = $state->ledger->addSource(Source::web('https://maker.example/price', 'Price list'));
        $state->ledger->addEvidence(new EvidenceCard('', $source, 'p1', 'It costs 12.40 EUR.', ['§1'], [], cited: 'The whole passage.'));

        $stored = EvidenceLedger::fromArray($state->ledger->toArray());

        self::assertSame('The whole passage.', $stored->evidenceForWriter()['p1'][0]['cited']);
        self::assertStringNotContainsString('The whole passage.', $this->encode($state));
        self::assertStringContainsString('It costs 12.40 EUR.', $this->encode($state));
    }

    private function encode(ResearchRunState $state): string
    {
        return json_encode(ResearchRunView::one($state, false, false, null), JSON_THROW_ON_ERROR);
    }
}
