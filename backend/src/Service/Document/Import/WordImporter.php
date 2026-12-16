<?php

declare(strict_types=1);

namespace App\Service\Document\Import;

use App\Service\Document\Model\WordModel;

final class WordImporter
{
    /**
     * Best-effort DOCX import. The text, the headings and the tables are kept,
     * the formatting beyond that is dropped.
     *
     * @return array{model: WordModel, report: ImportFidelityReport}
     */
    public function import(string $absolutePath): array
    {
        return [
            'model' => new WordModel((new DocxBodyReader())->read($absolutePath)),
            'report' => ImportFidelityReport::lossy(['Images, headers, footers, notes, hidden text and most styles are not imported.']),
        ];
    }
}
