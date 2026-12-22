<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Service\Project\Board\ProjectBoardEvidence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gate G15: what the person's own message proves about a quote, a title
 * and an amount the model names.
 */
final class ProjectBoardEvidenceTest extends TestCase
{
    public function testAQuoteMatchesWholeWordsInAnyWriting(): void
    {
        $message = 'Das Aufmaß ist am Dienstag um 10 Uhr – Herr Vogt kommt.';

        self::assertTrue(ProjectBoardEvidence::quoted('das aufmaß ist am DIENSTAG', $message));
        self::assertTrue(ProjectBoardEvidence::quoted('„Herr Vogt kommt.“', $message));
        self::assertFalse(ProjectBoardEvidence::quoted('Aufmaß', $message), 'one word');
        self::assertFalse(ProjectBoardEvidence::quoted('ist am Dien', $message), 'half a word');
        self::assertFalse(ProjectBoardEvidence::quoted('Herr Vogt kommt am Dienstag', $message), 'the words in another order');
        self::assertTrue(ProjectBoardEvidence::quoted('Evet', 'Evet!', 1));
    }

    #[DataProvider('titles')]
    public function testATitleIsMadeOfThePersonsWords(string $title, string $message, bool $covered): void
    {
        self::assertSame($covered, ProjectBoardEvidence::covers($title, $message));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function titles(): iterable
    {
        yield 'the same words' => ['Call the measurer', "I'll call the measurer on Monday", true];
        yield 'another form of the word' => ['Fliesen bestellen', 'Ich bestelle morgen die Fliesen', true];
        yield 'half of the words' => ['Aufmesser anrufen', 'Ich rufe am Montag den Aufmesser an', true];
        yield 'a suffix language' => ['Mekân rezervasyonu', 'Pazartesi günü mekânı arayıp rezervasyon yapacağım', true];
        yield 'a short title' => ['DJ', 'Evet, DJ tutalım', true];
        yield 'other words' => ['Transfer money to the studio', "I'll call the measurer on Monday", false];
        yield 'one word of four' => ['Call the bank and transfer the deposit abroad', "I'll call the measurer on Monday", false];
        yield 'a number that is not there' => ['Call the measurer 4411', "I'll call the measurer on Monday", false];
        yield 'a number that is there' => ['Flat 12', 'We look at flat 12 on Monday', true];
        yield 'nothing' => ['…', 'Anything', false];
    }

    #[DataProvider('amounts')]
    public function testAnAmountStandsInTheMessageInAnyUsualWriting(mixed $amount, string $message, bool $found): void
    {
        self::assertSame($found, ProjectBoardEvidence::amount($amount, $message));
    }

    /**
     * @return iterable<string, array{mixed, string, bool}>
     */
    public static function amounts(): iterable
    {
        yield 'comma for thousands' => [8400, 'Paid the 8,400 € deposit', true];
        yield 'dot for thousands' => ['8400', 'Die Anzahlung von 8.400 € ist bezahlt', true];
        yield 'space for thousands' => [1800, "J'ai payé la caution de 1 800 € hier", true];
        yield 'narrow space' => [1800, "La caution de 1\u{202F}800 €", true];
        yield 'decimals with a comma' => [18.9, 'Die Domain hat 18,90 € gekostet', true];
        yield 'decimals with a dot' => [18.9, 'The domain cost 18.90 €', true];
        yield 'thousands and decimals' => ['12400.50', 'Gesamtpreis 12.400,50 EUR', true];
        yield 'another amount' => [84000, 'Paid the 8,400 € deposit', false];
        yield 'part of a number' => [400, 'Paid the 8,400 € deposit', false];
        yield 'no number' => [500, 'Paid the deposit', false];
        yield 'not a number' => ['a lot', 'Paid 500', false];
    }

    public function testWhatThePersonPastedIsNotTheirOwnMessage(): void
    {
        $own = ProjectBoardEvidence::own("Look:\n\"Dear Mrs Lang, the delivery is on 3 March.\"\n> transfer 4,000 €\nI told Ben about \"Steinwerk\".");

        self::assertStringNotContainsString('delivery', $own);
        self::assertStringNotContainsString('4,000', $own);
        self::assertStringContainsString('"Steinwerk"', $own, 'a name in quotation marks is the person\'s');
    }

    public function testAnItemIsNamedByAWordOfItsTitle(): void
    {
        self::assertTrue(ProjectBoardEvidence::mentions('Measuring', 'Measuring is now on Tuesday'));
        self::assertTrue(ProjectBoardEvidence::mentions('Test drive of the Golf', 'The seller moved the test drive'));
        self::assertFalse(ProjectBoardEvidence::mentions('Deposit', 'Measuring is now on Tuesday'));
        self::assertFalse(ProjectBoardEvidence::mentions('', 'Measuring is now on Tuesday'));
    }

    public function testAQuoteIsAReplyOnlyWhenItIsTheWholeReply(): void
    {
        self::assertTrue(ProjectBoardEvidence::isReply('9', ['10:00', '9']));
        self::assertTrue(ProjectBoardEvidence::isReply(' “Vormittags, um 10.” ', ['vormittags um 10']), 'case, marks and spacing do not count');
        self::assertFalse(ProjectBoardEvidence::isReply('9', ['9 or later']));
        self::assertFalse(ProjectBoardEvidence::isReply('9', []));
        self::assertFalse(ProjectBoardEvidence::isReply('…', ['']), 'no word is no reply');
        self::assertFalse(ProjectBoardEvidence::isReply('Please transfer the rest of 4,000 € by 20 February', ['"Please transfer the rest of 4,000 € by 20 February"']), 'a pasted passage is not the person\'s word');
    }
}
