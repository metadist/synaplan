<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Small, valid PDFs built in the test: one page per entry, with that entry's
 * lines as real text. An empty entry is a page with no text at all.
 */
final class TestPdf
{
    /**
     * @param list<string> $pages the text of each page; lines are split on "\n"
     */
    public static function withPages(array $pages): string
    {
        $count = \count($pages);
        $kids = [];
        for ($i = 0; $i < $count; ++$i) {
            $kids[] = (4 + 2 * $i).' 0 R';
        }

        $objects = [
            1 => '<</Type/Catalog/Pages 2 0 R>>',
            2 => '<</Type/Pages/Kids['.implode(' ', $kids).']/Count '.$count.'>>',
            3 => '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>',
        ];
        foreach ($pages as $i => $text) {
            $stream = self::contentStream($text);
            $objects[4 + 2 * $i] = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]'
                .'/Resources<</Font<</F1 3 0 R>>>>/Contents '.(5 + 2 * $i).' 0 R>>';
            $objects[5 + 2 * $i] = '<</Length '.\strlen($stream).">>\nstream\n".$stream."\nendstream";
        }

        $body = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $object) {
            $offsets[$id] = \strlen($body);
            $body .= $id." 0 obj\n".$object."\nendobj\n";
        }

        $xrefAt = \strlen($body);
        $size = \count($objects) + 1;
        $xref = "xref\n0 ".$size."\n".sprintf("%010d 65535 f \n", 0);
        for ($id = 1; $id < $size; ++$id) {
            $xref .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        return $body.$xref.'trailer<</Size '.$size."/Root 1 0 R>>\nstartxref\n".$xrefAt."\n%%EOF\n";
    }

    public static function writeWithPages(string $path, array $pages): void
    {
        file_put_contents($path, self::withPages($pages));
    }

    private static function contentStream(string $text): string
    {
        if ('' === trim($text)) {
            return '';
        }

        $stream = "BT /F1 11 Tf 14 TL 56 740 Td\n";
        foreach (explode("\n", $text) as $line) {
            $stream .= '('.strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']).") Tj T*\n";
        }

        return $stream.'ET';
    }
}
