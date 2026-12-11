<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Import;

use App\Service\Document\Import\DeckImporter;
use PHPUnit\Framework\TestCase;

final class DeckImporterTest extends TestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        if ('' !== $this->path && is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testADeckThisAppWroteKeepsItsTitlesAndLosesItsPageNumbers(): void
    {
        $deck = $this->imported([
            '<a:t><![CDATA[Quarterly report]]></a:t>',
            '<a:t><![CDATA[Revenue: up 8 % & rising]]></a:t><a:t><![CDATA[North]]></a:t><a:t><![CDATA[2]]></a:t>',
        ]);

        self::assertSame('Quarterly report', $deck[0]['title']);
        self::assertSame([], $deck[0]['bullets']);
        self::assertSame('Revenue: up 8 % & rising', $deck[1]['title']);
        self::assertSame(['North'], $deck[1]['bullets']);
    }

    public function testADeckFromAnotherProgramIsReadAsBefore(): void
    {
        $deck = $this->imported([
            '<a:t>Plan</a:t><a:t>Tom &amp; Ana</a:t>',
            '<a:t>Only a title</a:t>',
        ]);

        self::assertSame('Plan', $deck[0]['title']);
        self::assertSame(['Tom & Ana'], $deck[0]['bullets']);
        self::assertSame('Only a title', $deck[1]['title']);
        self::assertSame([], $deck[1]['bullets']);
    }

    /**
     * @param list<string> $slides the text runs of each slide
     *
     * @return list<array<string, mixed>>
     */
    private function imported(array $slides): array
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'deck');
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::OVERWRITE);
        foreach ($slides as $i => $runs) {
            $zip->addFromString(sprintf('ppt/slides/slide%d.xml', $i + 1), '<p:sld><a:p>'.$runs.'</a:p></p:sld>');
        }
        $zip->close();

        return (new DeckImporter())->import($this->path)['model']->slides;
    }
}
