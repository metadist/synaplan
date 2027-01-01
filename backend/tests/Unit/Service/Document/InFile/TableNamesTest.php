<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\InFile;

use App\Service\Document\InFile\TableNames;
use App\Tests\Support\WorkbookFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The table `Stock` on the sheet `2027`: the headings in row 2, the parts in the rows 3 to 5, the totals in row 6. */
final class TableNamesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/tables-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[TestWith(['=SUM(Stock[Count])', '=SUM($C$3:$C$5)'])]
    #[TestWith(['=SUM(stock[COUNT])*Stock[[#Totals],[Price]]', '=SUM($C$3:$C$5)*$D$6'])]
    #[TestWith(['=ROWS(Stock[])', '=ROWS($B$3:$D$5)'])]
    #[TestWith(['=ROWS(Stock[#Data])', '=ROWS($B$3:$D$5)'])]
    #[TestWith(['=ROWS(Stock[#All])', '=ROWS($B$2:$D$6)'])]
    #[TestWith(['=SUM(Stock[[Count]:[Price]])', '=SUM($C$3:$D$5)'])]
    #[TestWith(['=SUM(Stock[[#Headers],[#Data],[Count]:[Price]])', '=SUM($C$2:$D$5)'])]
    #[TestWith(['=Stock[[#This Row],[Count]]*Stock[@Price]', '=$C4*$D4'])]
    #[TestWith(['=SUM(Stock[@[Count]:[Price]])', '=SUM($C4:$D4)'])]
    #[TestWith(['=SUM(Stock[@])', '=SUM($B4:$D4)'])]
    // A name in another writing, and what is no name of this file.
    #[TestWith(["=COUNTA(Stock[Part '[new'] no.])", '=COUNTA($B$3:$B$5)'])]
    #[TestWith(['="Stock[Count]"&Stock[[#Headers],[Count]]', '="Stock[Count]"&$C$2'])]
    #[TestWith(["='Stock[Count]'!A1", "='Stock[Count]'!A1"])]
    #[TestWith(['=[1]Prices!B2+[1]!Stock[Count]', '=[1]Prices!B2+[1]!Stock[Count]'])]
    #[TestWith(['=SUM(Other[Count])', '=SUM(Other[Count])'])]
    #[TestWith(['=SUM(Stock[Weight])', '=SUM(Stock[Weight])'])]
    #[TestWith(['=SUM(Stock[[Count],[Price]])', '=SUM(Stock[[Count],[Price]])'])]
    #[TestWith(['=C3*2', '=C3*2'])]
    public function testATableIsTheCellsItStandsFor(string $formula, string $cells): void
    {
        self::assertSame($cells, $this->tables()->resolve($formula, '2027', 'F4'));
    }

    public function testFromAnotherSheetTheCellsHaveTheNameOfTheirs(): void
    {
        self::assertSame("=SUM('2027'!\$C\$3:\$C\$5)", $this->tables()->resolve('=SUM(Stock[Count])', 'Offer 2027', 'A1'));
    }

    /** There is no "this row" below the table. */
    public function testALineTheTableDoesNotHaveStaysAsItIsCalled(): void
    {
        self::assertSame('=Stock[@Count]', $this->tables()->resolve('=Stock[@Count]', '2027', 'F6'));
        self::assertSame('=Stock[[#Totals],[Count]]', $this->tables(' totalsRowCount="0"')->resolve('=Stock[[#Totals],[Count]]', '2027', 'F4'));
    }

    public function testATableWithoutHeadingsBeginsWithItsFirstLine(): void
    {
        self::assertSame('=SUM($C$2:$C$6)', $this->tables(' headerRowCount="0"')->resolve('=SUM(Stock[Count])', '2027', 'F4'));
    }

    public function testAFileWithoutTablesHasNone(): void
    {
        $file = $this->dir.'/list.csv';
        file_put_contents($file, 'a,b');

        self::assertSame('=SUM(Stock[Count])', TableNames::of($file)->resolve('=SUM(Stock[Count])', '2027', 'F4'));
    }

    private function tables(string $about = ' totalsRowCount="1"'): TableNames
    {
        return TableNames::of(WorkbookFixture::create($this->dir, [
            'xl/tables/table1.xml' => str_replace(
                ['ref="A1:B3"', '<tableColumn id="1" name="Part"/><tableColumn id="2" name="Count"/>', 'count="2"'],
                ['ref="B2:D6"', '<tableColumn id="1" name="Part_x000a_[new] no."/><tableColumn id="2" name="Count"/><tableColumn id="3" name="Price"/>', 'count="3"'],
                WorkbookFixture::table($about, ''),
            ),
            // As some programs write it. The library does not find such a table.
            'xl/worksheets/_rels/sheet2.xml.rels' => WorkbookFixture::relations(['rId1' => ['table', '/xl/tables/table1.xml']]),
        ]));
    }
}
