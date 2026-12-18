<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\StoredDocumentName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoredDocumentNameTest extends TestCase
{
    public function testTheNameKeepsItsReadablePartsAndEndsInARandomSuffix(): void
    {
        self::assertMatchesRegularExpression(
            '/^report_\d{10}_[0-9a-f]{8}\.docx$/',
            StoredDocumentName::build('report.docx', 'docx'),
        );
    }

    public function testNamesBuiltInTheSameSecondDiffer(): void
    {
        $names = [];
        for ($i = 0; $i < 50; ++$i) {
            $names[] = StoredDocumentName::build('report.docx', 'docx');
        }

        self::assertCount(50, array_unique($names));
    }

    #[DataProvider('names')]
    public function testTheNameIsOnePathSegmentOfLettersDigitsDotsAndDashes(string $filename, string $extension, string $expected): void
    {
        self::assertMatchesRegularExpression($expected, StoredDocumentName::build($filename, $extension));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function names(): iterable
    {
        $tail = '_\d{10}_[0-9a-f]{8}';

        yield 'other characters become one underscore' => ['Angebot für Müller & Co.docx', 'docx', '/^Angebot_f_r_M_ller_Co'.$tail.'\.docx$/'];
        yield 'a folder cannot be left' => ['../../etc/passwd', 'pdf', '/^passwd'.$tail.'\.pdf$/'];
        yield 'only dots' => ['..', 'pdf', '/^document'.$tail.'\.pdf$/'];
        yield 'no name' => ['', 'xlsx', '/^document'.$tail.'\.xlsx$/'];
        yield 'no extension in the name' => ['notes', 'md', '/^notes'.$tail.'\.md$/'];
        yield 'extension with a dot and capitals' => ['a.pdf', '.PDF', '/^a'.$tail.'\.pdf$/'];
        yield 'extension that is not letters and digits' => ['a.pdf', 'pdf/../x', '/^a'.$tail.'\.bin$/'];
        yield 'a long name is cut' => [str_repeat('a', 300).'.docx', 'docx', '/^a{100}'.$tail.'\.docx$/'];
    }
}
