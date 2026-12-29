<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportCsv;
use PHPUnit\Framework\TestCase;

final class ProjectExportCsvTest extends TestCase
{
    public function testItIsRfc4180WithTheMarkExcelNeeds(): void
    {
        $csv = new ProjectExportCsv(['title', 'detail']);
        self::assertTrue($csv->isEmpty());
        $csv->row(['Müller, "the" builder', "two\nlines"]);
        $csv->row(['back\\"slash', null]);

        self::assertFalse($csv->isEmpty());
        self::assertSame(
            "\u{FEFF}title,detail\r\n\"Müller, \"\"the\"\" builder\",\"two\nlines\"\r\n\"back\\\"\"slash\",\r\n",
            $this->content($csv),
        );
    }

    public function testACellCannotBeAFormula(): void
    {
        $csv = new ProjectExportCsv(['a']);
        foreach (['=1+1', '+49 30 1234', '-1+cmd|x', '@SUM(A1)', "\t=1", '＝1+1', '-12.50', '+3', '1200.00', 'a=b'] as $cell) {
            $csv->row([$cell]);
        }

        $lines = array_slice(explode("\r\n", $this->content($csv)), 1, -1);
        self::assertSame(["'=1+1", "\"'+49 30 1234\"", "'-1+cmd|x", "'@SUM(A1)", "\"'\t'=1\"", "'＝1+1", '-12.50', '+3', '1200.00', 'a=b'], $lines);
    }

    private function content(ProjectExportCsv $csv): string
    {
        rewind($csv->stream());

        return (string) stream_get_contents($csv->stream());
    }
}
