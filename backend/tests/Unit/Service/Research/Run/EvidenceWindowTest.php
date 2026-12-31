<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Service\Research\Run\Ledger\EvidenceCard;
use App\Service\Research\Run\Ledger\EvidenceLedger;
use App\Service\Research\Run\Ledger\QuoteMatch;
use App\Service\Research\Run\Ledger\ResearchBrief;
use App\Service\Research\Run\Ledger\Source;
use App\Service\Research\Run\Stage\EvidenceWindow;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EvidenceWindowTest extends TestCase
{
    public function testAPageFromAnotherMonthCannotAnswerToday(): void
    {
        $today = ['from' => '2026-11-01', 'to' => '2026-11-01'];

        self::assertFalse(EvidenceWindow::covers('April 2026', $today));
        self::assertFalse(EvidenceWindow::covers('2025-12-29', $today));
        self::assertFalse(EvidenceWindow::covers('2026', $today));
        self::assertFalse(EvidenceWindow::covers(null, $today));
        self::assertTrue(EvidenceWindow::covers('2026-11-01', $today));
        self::assertTrue(EvidenceWindow::covers('1 November 2026', $today));
        self::assertTrue(EvidenceWindow::covers('April 2026', null));
    }

    #[TestWith(['31.12.2026'])]
    #[TestWith(['31.12.2026, 13:12 Uhr'])]
    #[TestWith(['31. Dezember 2026'])]
    #[TestWith(['Stand: Donnerstag, 31. Dez. 2026'])]
    #[TestWith(['31 December 2026, 08:42'])]
    #[TestWith(['31-12-2026 12:46'])]
    #[TestWith(['Dec. 31, 2026'])]
    #[TestWith(['31 déc. 2026'])]
    #[TestWith(['31 de diciembre de 2026'])]
    #[TestWith(['31 dic. 2026'])]
    #[TestWith(['31 Ara 2026'])]
    public function testADayIsReadTheWayPagesWriteIt(string $published): void
    {
        self::assertTrue(EvidenceWindow::covers($published, ['from' => '2026-12-31', 'to' => '2026-12-31']));
        self::assertFalse(EvidenceWindow::covers($published, ['from' => '2027-01-01', 'to' => null]));
    }

    #[TestWith(['Dez. 2026', '2026-12-01', '2026-12-31'])]
    #[TestWith(['Stand 31.12. 1530 Uhr, Dezember 2026', '2026-12-01', '2026-12-31'])]
    #[TestWith(['31. Okt. 2026', '2026-10-31'])]
    #[TestWith(['5. Mrz. 2026', '2026-03-05'])]
    #[TestWith(['1. Jänner 2026', '2026-01-01'])]
    public function testAShortenedMonthIsNotTheWholeYear(string $published, string $from, ?string $to = null): void
    {
        self::assertTrue(EvidenceWindow::covers($published, ['from' => $from, 'to' => $to ?? $from]));
    }

    public function testAFileStaysAndAQuoteIsRequiredOnlyForQuoteOnly(): void
    {
        $ledger = new EvidenceLedger();
        $ledger->setBrief(new ResearchBrief('News today', 'en', 'report', null, ['from' => '2026-11-01', 'to' => '2026-11-01']));
        $ledger->addPoint('Notes');
        $ledger->addPoint('Energy');
        $file = $ledger->addSource(Source::file(4, 'Notes.pdf'));
        $old = $ledger->addSource(Source::web('https://energy.example/policy', 'Energy', 'April 2026'));
        $ledger->addEvidence(new EvidenceCard('x', $file, 'p1', 'The note says 4.', ['§1'], []));
        $ledger->addEvidence(new EvidenceCard('x', $old, 'p2', 'The target is 42.5 percent.', ['§1'], [new QuoteMatch('42.5 percent', '§1', true)]));

        self::assertSame(['p1'], array_keys(EvidenceWindow::cards($ledger, false)));
        self::assertSame([], EvidenceWindow::cards($ledger, true));
        self::assertSame(['e1'], EvidenceWindow::freshIds($ledger));
    }
}
