<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A workbook as Excel writes it, with what our own model does not know: two
 * sheets, one of them named like a number, with a look for every second row, a
 * shared formula, a chart, a comment, a table, rules and names that point at cells.
 * The table is named from the top of the file, as some programs do. PhpSpreadsheet
 * does not find it there.
 */
final class WorkbookFixture
{
    private const HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";
    private const S = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    private const RELATION = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
    private const TYPE = 'application/vnd.openxmlformats-officedocument.';

    /** The looks of the cells, by what they are for. */
    public const TITLE = 1;
    public const HEADING = 2;
    public const DAY = 3;
    public const MONEY = 4;
    public const DAY_BLUE = 5;
    public const MONEY_BLUE = 6;

    /** @param array<string, string|null> $parts other parts, or null to leave one out */
    public static function create(string $dir, array $parts = []): string
    {
        $path = $dir.'/workbook-'.bin2hex(random_bytes(4)).'.xlsx';

        return OfficeFileFixture::archive($path, array_filter($parts + self::parts(), static fn (?string $part): bool => null !== $part));
    }

    /**
     * Row 1 is the title over four columns, row 3 the headings. The rows 4 to 6
     * have a thing, a day, a price and the price with tax; row 7 has the sums.
     */
    public static function offer(string $cells = '', string $around = ''): string
    {
        $day = static fn (string $at, int $value, int $look): string => '<c r="'.$at.'" s="'.$look.'"><v>'.$value.'</v></c>';
        $cells = '' !== $cells ? $cells : '<row r="1" spans="1:4" ht="30" customHeight="1"><c r="A1" s="1" t="s"><v>0</v></c><c r="B1" s="1"/><c r="C1" s="1"/><c r="D1" s="1"/></row>'
            .'<row r="3" spans="1:4"><c r="A3" s="2" t="s"><v>1</v></c><c r="B3" s="2" t="s"><v>2</v></c><c r="C3" s="2" t="s"><v>3</v></c><c r="D3" s="2" t="s"><v>4</v></c></row>'
            .'<row r="4" spans="1:4"><c r="A4" t="s"><v>5</v></c>'.$day('B4', 46398, self::DAY).'<c r="C4" s="4"><v>100</v></c><c r="D4" s="4"><f t="shared" ref="D4:D6" si="0">C4*1.2</f><v>120</v></c></row>'
            .'<row r="5" spans="1:4"><c r="A5" t="s"><v>6</v></c>'.$day('B5', 46399, self::DAY_BLUE).'<c r="C5" s="6"><v>20</v></c><c r="D5" s="6"><f t="shared" si="0"/><v>24</v></c></row>'
            .'<row r="6" spans="1:4"><c r="A6" t="s"><v>7</v></c>'.$day('B6', 46400, self::DAY).'<c r="C6" s="4"><v>30</v></c><c r="D6" s="4"><f t="shared" si="0"/><v>36</v></c></row>'
            .'<row r="7" spans="1:4"><c r="A7" t="s"><v>8</v></c><c r="C7" s="4"><f>SUM(C4:C6)</f><v>150</v></c><c r="D7" s="4"><f>SUM(D4:D6)</f><v>180</v></c></row>';
        $around = '' !== $around ? $around : '<mergeCells count="1"><mergeCell ref="A1:D1"/></mergeCells>'
            .'<conditionalFormatting sqref="C4:C6"><cfRule type="expression" dxfId="0" priority="1"><formula>C4&gt;$C$7/2</formula></cfRule></conditionalFormatting>'
            .'<dataValidations count="1"><dataValidation type="whole" sqref="C4:C6"><formula1>0</formula1><formula2>$C$7</formula2></dataValidation></dataValidations>'
            .'<pageMargins left="0.7" right="0.7" top="0.7" bottom="0.7" header="0.3" footer="0.3"/><drawing r:id="rId1"/><legacyDrawing r:id="rId2"/>';

        return self::HEAD.'<worksheet '.self::S.'><dimension ref="A1:D7"/><cols><col min="1" max="1" width="28" customWidth="1"/><col min="2" max="4" width="12" customWidth="1"/></cols><sheetData>'.$cells.'</sheetData>'.$around.'</worksheet>';
    }

    /** The sheet `2027` with a table of parts and two formulas beside it. */
    public static function stock(string $cells = ''): string
    {
        $text = static fn (string $at, string $text): string => '<c r="'.$at.'" t="inlineStr"><is><t>'.$text.'</t></is></c>';
        $cells = '' !== $cells ? $cells : '<row r="1">'.$text('A1', 'Part').$text('B1', 'Count').'<c r="D1"><f>\'Offer 2027\'!D7</f><v>180</v></c></row>'
            .'<row r="2">'.$text('A2', 'Bolt').'<c r="B2"><v>10</v></c><c r="D2"><f>SUM(Stock[Count])</f><v>30</v></c></row>'
            .'<row r="3">'.$text('A3', 'Nut').'<c r="B3"><v>20</v></c></row>';

        return self::HEAD.'<worksheet '.self::S.'><sheetData>'.$cells.'</sheetData><tableParts count="1"><tablePart r:id="rId1"/></tableParts></worksheet>';
    }

    public static function table(string $about = '', string $filter = '<autoFilter ref="A1:B3"/>'): string
    {
        return self::HEAD.'<table '.self::S.' id="1" name="Stock" displayName="Stock" ref="A1:B3"'.$about.'>'.$filter.'<tableColumns count="2"><tableColumn id="1" name="Part"/><tableColumn id="2" name="Count"/></tableColumns></table>';
    }

    public static function book(string $about = '<workbookPr/>', string $names = "<definedName name=\"Total\">'Offer 2027'!\$D\$7</definedName>"): string
    {
        return self::HEAD.'<workbook '.self::S.'>'.$about.'<sheets><sheet name="Offer 2027" sheetId="1" r:id="rId1"/><sheet name="2027" sheetId="4" r:id="rId2"/></sheets>'
            .('' === $names ? '' : '<definedNames>'.$names.'</definedNames>').'<calcPr calcId="191029"/></workbook>';
    }

    public static function types(string $workbook = self::TYPE.'spreadsheetml.sheet.main+xml'): string
    {
        $type = static fn (string $part, string $type): string => '<Override PartName="/xl/'.$part.'" ContentType="'.$type.'"/>';

        return self::HEAD.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="vml" ContentType="application/vnd.openxmlformats-officedocument.vmlDrawing"/>'
            .$type('workbook.xml', $workbook).$type('worksheets/sheet1.xml', self::TYPE.'spreadsheetml.worksheet+xml').$type('worksheets/sheet2.xml', self::TYPE.'spreadsheetml.worksheet+xml')
            .$type('styles.xml', self::TYPE.'spreadsheetml.styles+xml').$type('sharedStrings.xml', self::TYPE.'spreadsheetml.sharedStrings+xml').$type('tables/table1.xml', self::TYPE.'spreadsheetml.table+xml')
            .$type('comments1.xml', self::TYPE.'spreadsheetml.comments+xml').$type('drawings/drawing1.xml', self::TYPE.'drawing+xml').$type('charts/chart1.xml', self::TYPE.'drawingml.chart+xml')
            .$type('calcChain.xml', self::TYPE.'spreadsheetml.calcChain+xml').'</Types>';
    }

    /** @param array<string, array{0: string, 1: string}> $targets type and target by id */
    public static function relations(array $targets): string
    {
        $all = '';
        foreach ($targets as $id => [$type, $target]) {
            $all .= '<Relationship Id="'.$id.'" Type="'.self::RELATION.$type.'" Target="'.$target.'"/>';
        }

        return self::HEAD.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$all.'</Relationships>';
    }

    /** @return array<string, string> */
    private static function parts(): array
    {
        $texts = array_map(static fn (string $text): string => '<si><t>'.$text.'</t></si>', ['Offer', 'Item', 'Day', 'Price', 'With tax', 'Timber', 'Screws', 'Paint', 'Sum']);
        $font = static fn (string $more, string $color): string => '<font>'.$more.'<sz val="11"/><color '.$color.'/><name val="Georgia"/></font>';
        $fill = static fn (string $color): string => '<fill><patternFill patternType="solid"><fgColor rgb="'.$color.'"/><bgColor indexed="64"/></patternFill></fill>';
        $look = static fn (int $format, int $font, int $fill): string => '<xf numFmtId="'.$format.'" fontId="'.$font.'" fillId="'.$fill.'" borderId="0" xfId="0"/>';
        $chart = 'xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"';

        return [
            '[Content_Types].xml' => self::types(),
            '_rels/.rels' => self::relations(['rId1' => ['officeDocument', 'xl/workbook.xml']]),
            'xl/workbook.xml' => self::book(),
            'xl/_rels/workbook.xml.rels' => self::relations(['rId1' => ['worksheet', 'worksheets/sheet1.xml'], 'rId2' => ['worksheet', '/xl/worksheets/sheet2.xml'], 'rId3' => ['styles', 'styles.xml'], 'rId4' => ['sharedStrings', 'sharedStrings.xml'], 'rId5' => ['calcChain', 'calcChain.xml']]),
            'xl/worksheets/sheet1.xml' => self::offer(),
            'xl/worksheets/sheet2.xml' => self::stock(),
            'xl/worksheets/_rels/sheet1.xml.rels' => self::relations(['rId1' => ['drawing', '../drawings/drawing1.xml'], 'rId2' => ['vmlDrawing', '../drawings/notes.vml'], 'rId3' => ['comments', '../comments1.xml']]),
            'xl/worksheets/_rels/sheet2.xml.rels' => self::relations(['rId1' => ['table', '/xl/tables/table1.xml']]),
            'xl/tables/table1.xml' => self::table(),
            'xl/styles.xml' => self::HEAD.'<styleSheet '.self::S.'><numFmts count="2"><numFmt numFmtId="164" formatCode="dd\.mm\.yyyy"/><numFmt numFmtId="165" formatCode="#,##0.00\ &quot;EUR&quot;"/></numFmts>'
                .'<fonts count="3">'.$font('', 'theme="1"').$font('<b/>', 'rgb="FFFFFFFF"').$font('<b/>', 'theme="1"').'</fonts>'
                .'<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'.$fill('FF1F4E79').$fill('FFDDEBF7').'</fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="7">'.$look(0, 0, 0).$look(0, 1, 2).$look(0, 2, 0).$look(164, 0, 0).$look(165, 0, 0).$look(164, 0, 3).$look(165, 0, 3).'</cellXfs><dxfs count="1"><dxf/></dxfs></styleSheet>',
            'xl/sharedStrings.xml' => self::HEAD.'<sst '.self::S.' count="9" uniqueCount="9">'.implode('', $texts).'</sst>',
            'xl/comments1.xml' => self::HEAD.'<comments '.self::S.'><authors><author>Ann</author></authors><commentList><comment ref="C5" authorId="0"><text><t>Price of last year</t></text></comment></commentList></comments>',
            'xl/drawings/notes.vml' => '<xml xmlns:v="urn:schemas-microsoft-com:vml" xmlns:x="urn:schemas-microsoft-com:office:excel"><v:shape><x:ClientData ObjectType="Note"><x:Anchor>4, 15, 4, 2, 6, 31, 8, 1</x:Anchor><x:Row>4</x:Row><x:Column>2</x:Column></x:ClientData></v:shape></xml>',
            'xl/drawings/drawing1.xml' => self::HEAD.'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" '.$chart.'><xdr:twoCellAnchor><xdr:from><xdr:col>5</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>2</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>9</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>12</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to><xdr:graphicFrame macro=""><xdr:nvGraphicFramePr><xdr:cNvPr id="2" name="Cost"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr><xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:id="rId1"/></a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor></xdr:wsDr>',
            'xl/drawings/_rels/drawing1.xml.rels' => self::relations(['rId1' => ['chart', '../charts/chart1.xml']]),
            'xl/charts/chart1.xml' => self::HEAD.'<c:chartSpace '.$chart.'><c:chart><c:plotArea><c:barChart><c:barDir val="col"/><c:ser><c:idx val="0"/><c:order val="0"/><c:cat><c:strRef><c:f>\'Offer 2027\'!$A$4:$A$6</c:f></c:strRef></c:cat><c:val><c:numRef><c:f>\'Offer 2027\'!$D$4:$D$6</c:f></c:numRef></c:val></c:ser><c:axId val="1"/><c:axId val="2"/></c:barChart><c:catAx><c:axId val="1"/><c:scaling/><c:delete val="0"/><c:axPos val="b"/><c:crossAx val="2"/></c:catAx><c:valAx><c:axId val="2"/><c:scaling/><c:delete val="0"/><c:axPos val="l"/><c:crossAx val="1"/></c:valAx></c:plotArea></c:chart></c:chartSpace>',
            'xl/calcChain.xml' => self::HEAD.'<calcChain '.self::S.'><c r="D4" i="1"/><c r="D7"/></calcChain>',
        ];
    }
}
