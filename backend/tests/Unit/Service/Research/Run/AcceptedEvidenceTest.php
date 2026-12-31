<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Service\Research\Run\Ledger\EvidenceLedger;
use App\Service\Research\Run\Ledger\Passage;
use App\Service\Research\Run\Ledger\PassageMap;
use App\Service\Research\Run\Ledger\PassageVerifier;
use App\Service\Research\Run\Ledger\Source;
use App\Service\Research\Run\Stage\AcceptedEvidence;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AcceptedEvidenceTest extends TestCase
{
    public function testABareNumberCitesTheNumberedPassageAndPoint(): void
    {
        $cards = $this->accept([
            'point' => '1',
            'fact' => 'The unit price is 12.40 EUR.',
            'passages' => ['1'],
            'quote' => null,
            'confidence' => 'high',
        ]);

        self::assertCount(1, $cards);
        self::assertSame('p1', $cards[0]->pointId);
        self::assertSame(['§1'], $cards[0]->passages);
        self::assertSame([], $cards[0]->quotes);
    }

    #[TestWith(['p1 Unit price'])]
    #[TestWith(['p1: Unit price'])]
    #[TestWith(['Unit price'])]
    public function testAPointNamedTheWayThePromptListsItKeepsTheFinding(string $point): void
    {
        $cards = $this->accept([
            'point' => $point,
            'fact' => 'The unit price is 12.40 EUR.',
            'passages' => ['§1'],
            'quote' => ['text' => '12.40 EUR', 'passage' => '§1'],
            'confidence' => 'high',
        ]);

        self::assertCount(1, $cards);
        self::assertSame('p1', $cards[0]->pointId);
        self::assertTrue($cards[0]->quotes[0]->verified);
    }

    public function testTheWordsOfTheCitedPassagesStayWithTheFinding(): void
    {
        $finding = ['point' => 'p1', 'fact' => 'It costs 12.40 EUR.', 'quote' => null, 'confidence' => 'high'];

        self::assertSame('The unit price is 12.40 EUR per unit.', $this->accept(['passages' => ['§1']] + $finding)[0]->cited);

        $ledger = new EvidenceLedger();
        $ledger->addPoint('Unit price');
        $ledger->addSource(Source::web('https://maker.example/price', 'Price list'));
        $passages = array_map(static fn (int $number): Passage => new Passage('§'.$number, str_repeat($number.'234,5 ', 150)), range(1, 9));
        $cited = (new AcceptedEvidence(new PassageVerifier()))->accept('s1', ['findings' => [['passages' => array_column($passages, 'id')] + $finding]], new PassageMap($passages), [], $ledger)['cards'][0]->cited;

        self::assertStringStartsWith('1234,5 1234,5 ', $cited);
        self::assertStringEndsWith(' 3234,5 ', $cited);
        self::assertGreaterThan(2390, mb_strlen($cited));
        self::assertLessThanOrEqual(2400, mb_strlen($cited));
    }

    public function testAFigureKeepsTheLinesAboveItThatSayWhatItBelongsTo(): void
    {
        $texts = ['Fri 1 January', '3° / 0°', str_repeat('Advice for drivers. ', 11), 'Tue 12 January', '10° / 5°', '70 %'];
        $page = new PassageMap(array_map(static fn (int $index, string $text): Passage => new Passage('§'.($index + 1), $text), array_keys($texts), $texts));
        $ledger = new EvidenceLedger();
        $ledger->addPoint('Weather');
        $ledger->addSource(Source::web('https://weather.example/', 'Forecast'));
        $finding = ['point' => 'p1', 'fact' => 'Rain on 1 January: 70 %.', 'passages' => ['§6', '§1'], 'quote' => null, 'confidence' => 'high'];

        $cards = (new AcceptedEvidence(new PassageVerifier()))->accept('s1', ['findings' => [$finding]], $page, [], $ledger)['cards'];

        self::assertSame("Fri 1 January\n[…]\n↥ Tue 12 January\n↥ 10° / 5°\n70 %", $cards[0]->cited);
        self::assertSame(['§6', '§1'], $cards[0]->passages);
    }

    public function testTheLinesAboveNeverPushACitedPassageOut(): void
    {
        $passages = [];
        for ($i = 0; $i < 9; ++$i) {
            $passages[] = new Passage('§a'.$i, str_repeat('label ', 25));
            $passages[] = new Passage('§b'.$i, 'Value '.$i.' '.str_repeat('w', 230));
        }
        $ledger = new EvidenceLedger();
        $ledger->addPoint('Unit price');
        $ledger->addSource(Source::web('https://maker.example/price', 'Price list'));
        $finding = ['point' => 'p1', 'fact' => 'x', 'passages' => array_map(static fn (int $i): string => '§b'.$i, range(0, 8)), 'quote' => null, 'confidence' => 'high'];

        $cited = (new AcceptedEvidence(new PassageVerifier()))->accept('s1', ['findings' => [$finding]], new PassageMap($passages), [], $ledger)['cards'][0]->cited;

        foreach (range(0, 8) as $i) {
            self::assertStringContainsString('Value '.$i.' ', $cited);
        }
        self::assertStringContainsString('↥ label', $cited);
        self::assertLessThanOrEqual(2400, mb_strlen($cited));
    }

    public function testATextWithoutSpacesKeepsItsBeginning(): void
    {
        $ledger = new EvidenceLedger();
        $ledger->addPoint('Unit price');
        $ledger->addSource(Source::web('https://maker.example/price', 'Price list'));
        $map = new PassageMap([new Passage('§1', str_repeat('价格是五欧元。', 500))]);

        $cards = (new AcceptedEvidence(new PassageVerifier()))->accept('s1', [
            'findings' => [['point' => 'p1', 'fact' => 'It costs 5 EUR.', 'passages' => ['§1'], 'quote' => null, 'confidence' => 'high']],
        ], $map, [], $ledger)['cards'];

        self::assertSame(2400, mb_strlen($cards[0]->cited));
    }

    public function testATitleThatStartsLikeAnIdNamesItsOwnPoint(): void
    {
        $cards = $this->accept([
            'point' => 'P1 visa fees',
            'fact' => 'The unit price is 12.40 EUR.',
            'passages' => ['§1'],
            'quote' => null,
            'confidence' => 'high',
        ], 'P1 visa fees');

        self::assertSame('p2', $cards[0]->pointId);
    }

    #[TestWith(['p12 Unit price'])]
    #[TestWith(['1 unit costs 12.40 EUR'])]
    #[TestWith(['Warranty'])]
    public function testAPointThePlanDoesNotHaveDropsTheFinding(string $point): void
    {
        self::assertSame([], $this->accept([
            'point' => $point,
            'fact' => 'The unit price is 12.40 EUR.',
            'passages' => ['§1'],
            'quote' => null,
            'confidence' => 'high',
        ]));
    }

    public function testAQuoteCitedAsABareNumberStaysWithItsPassage(): void
    {
        $cards = $this->accept([
            'point' => 'p1',
            'fact' => 'The unit price is 12.40 EUR.',
            'passages' => ['p1'],
            'quote' => ['text' => '12.40 EUR', 'passage' => '1'],
            'confidence' => 'high',
        ]);

        self::assertCount(1, $cards);
        self::assertSame(['§1'], $cards[0]->passages);
        self::assertCount(1, $cards[0]->quotes);
        self::assertTrue($cards[0]->quotes[0]->verified);
    }

    public function testAnInventedPassageIdIsNotMatchedByHuntingThePage(): void
    {
        $cards = $this->accept([
            'point' => 'p1',
            'fact' => 'The unit price is 12.40 EUR.',
            'passages' => ['§99'],
            'quote' => ['text' => '12.40 EUR', 'passage' => '§99'],
            'confidence' => 'medium',
        ]);

        self::assertSame([], $cards);
    }

    public function testAFactWithNoRealPassageIsDropped(): void
    {
        $cards = $this->accept([
            'point' => 'p1',
            'fact' => 'The fee is waived.',
            'passages' => ['§99'],
            'quote' => null,
            'confidence' => 'low',
        ]);

        self::assertSame([], $cards);
    }

    /**
     * @param array<string, mixed> $finding
     *
     * @return list<\App\Service\Research\Run\Ledger\EvidenceCard>
     */
    private function accept(array $finding, string ...$morePoints): array
    {
        $ledger = new EvidenceLedger();
        foreach (['Unit price', ...$morePoints] as $title) {
            $ledger->addPoint($title);
        }
        $ledger->addSource(Source::web('https://maker.example/price', 'Price list'));
        $map = new PassageMap([new Passage('§1', 'The unit price is 12.40 EUR per unit.')]);

        return (new AcceptedEvidence(new PassageVerifier()))->accept('s1', [
            'findings' => [$finding],
        ], $map, [], $ledger)['cards'];
    }
}
