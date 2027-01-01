<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Model;

use App\Service\Document\Model\FormulaText;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FormulaTextTest extends TestCase
{
    #[TestWith(['=ROUND(B2*0.19,2)'])]
    #[TestWith(['=SUM(A1:A3)*-1'])]
    #[TestWith(['=IF(A1="a;b (","x)","")'])]
    #[TestWith(['=SUM({1,2;3,4})'])]
    #[TestWith(["='Costs (old); new'!B2"])]
    #[TestWith(['="Total: "&TEXT(B2,"#,##0.00")'])]
    #[TestWith(['=IF(A1,,2)'])]
    #[TestWith(['=IF(A1,2,)'])]
    #[TestWith(['=A1<>-1'])]
    #[TestWith(['=IF("a"<>"b",-A1,+A2)'])]
    #[TestWith(["=B2&'Costs 1'!B2"])]
    #[TestWith(['=5%'])]
    #[TestWith(['=""'])]
    #[TestWith(['=[1]Prices!B2&"Stock[Count]"'])]
    public function testAFormulaThatCanBeRead(string $formula): void
    {
        self::assertNull(FormulaText::problem($formula));
    }

    /** One of these in a file, and Excel offers to repair it. */
    #[TestWith(['=ROUND(B2*0,19;2)', 'commas'])]
    #[TestWith(['=SUM(A1:A3', 'bracket'])]
    #[TestWith(['=SUM(A1:A3))', 'bracket'])]
    #[TestWith(['=SUM({1,2)}', 'bracket'])]
    #[TestWith(['=IF(A1,"yes,0)', 'quotation mark'])]
    #[TestWith(['=A1*', 'part'])]
    #[TestWith(['=A1*/2', 'part'])]
    #[TestWith(['=(A1+)', 'part'])]
    #[TestWith(['=SUM(,*A1)', 'part'])]
    #[TestWith(['="a"&', 'part'])]
    #[TestWith(['=SUM(Stock[Count])', 'not a table'])]
    #[TestWith(['=', 'empty'])]
    #[TestWith(['', 'empty'])]
    public function testAFormulaThatCannotBeReadSaysWhy(string $formula, string $why): void
    {
        self::assertStringContainsString($why, (string) FormulaText::problem($formula));
    }

    public function testAFormulaIsNotLongerThanAProgramTakes(): void
    {
        self::assertNotNull(FormulaText::problem('='.str_repeat('A1+', 3000).'1'));
    }

    #[TestWith(['=[1]Prices!B2', true])]
    #[TestWith(["=SUM('C:\\prices\\[2026.xlsx]May'!B2:B9)", true])]
    #[TestWith(['=[1]!Rate*2', true])]
    #[TestWith(['=SUM(Stock[Count])', true])]
    #[TestWith(['="[1]Prices!B2"&A1', false])]
    #[TestWith(["='Prices 2026'!B2", false])]
    #[TestWith(['=SUM(B2:B9)', false])]
    public function testWhatANewFileDoesNotHave(string $formula, bool $isNotKept): void
    {
        self::assertSame($isNotKept, FormulaText::callsWhatIsNotKept($formula));
    }

    public function testAFormulaInAnotherCellCountsFromThere(): void
    {
        self::assertSame('C5*$D$1+E$2', FormulaText::at('B4*$D$1+D$2', 1, 1));
        self::assertSame('=C2', FormulaText::at('=C4', 0, -2));
    }
}
