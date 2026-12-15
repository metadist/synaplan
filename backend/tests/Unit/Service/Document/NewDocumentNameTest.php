<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document;

use App\Service\Document\Model\DeckModel;
use App\Service\Document\Model\SheetModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use App\Service\Document\NewDocumentName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NewDocumentNameTest extends TestCase
{
    #[DataProvider('files')]
    public function testANewFileIsNamedAfterTheRequestOrItsTitle(string $expected, SpreadsheetModel|WordModel|DeckModel $model, string $request): void
    {
        self::assertSame($expected, NewDocumentName::of($model, $request));
    }

    /**
     * @return iterable<string, array{string, SpreadsheetModel|WordModel|DeckModel, string}>
     */
    public static function files(): iterable
    {
        $word = static fn (string $title): WordModel => new WordModel([
            new WordBlock('p', WordBlock::TYPE_PARAGRAPH, ['text' => 'ACME Ltd.']),
            new WordBlock('h', WordBlock::TYPE_HEADING, ['text' => $title]),
        ]);

        yield 'the first heading' => ['Angebot_für_Müller_Söhne.docx', $word('Angebot für Müller & Söhne'), 'Schreibe ein Angebot als Word-Dokument.'];
        yield 'the name asked for' => ['offer-2026.docx', $word('Offer'), 'Write an offer and save it as "offer-2026.docx".'];
        yield 'a source of another kind is not the name' => ['Offer.docx', $word('Offer'), 'Write a Word file from prices.xlsx.'];
        yield 'a link is not the name' => ['Offer.docx', $word('Offer'), 'Write a Word file like https://example.com/sample.docx'];
        yield 'a path in a heading stays a name' => ['etc_passwd.docx', $word('../etc/passwd'), 'Write a Word file.'];
        yield 'a long heading is cut' => [str_repeat('a', 60).'.docx', $word(str_repeat('a', 90)), 'Write a Word file.'];
        yield 'no heading' => ['document.docx', WordModel::empty(), 'Write a Word file.'];
        yield 'the first slide' => ['Consulting.pptx', new DeckModel([['title' => 'Consulting']]), 'Make a PowerPoint.'];
        yield 'a named sheet' => ['Budget.xlsx', new SpreadsheetModel([new SheetModel('Budget')], 'Budget'), 'Make an Excel file.'];
        yield 'the default sheet' => ['workbook.xlsx', SpreadsheetModel::empty(), 'Make an Excel file.'];
    }
}
