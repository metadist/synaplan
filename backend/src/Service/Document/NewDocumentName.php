<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Service\Document\Model\DeckModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;

/**
 * The file name of an office file the document tools wrote from nothing: the
 * name the person asked for, else the title the file opens with. The tools
 * have no field for a name, and every such file was "document.docx".
 */
final class NewDocumentName
{
    private const int MAX_CHARS = 60;

    public static function of(SpreadsheetModel|WordModel|DeckModel $model, string $request): string
    {
        $extension = $model->kind();
        $asked = [];
        preg_match_all('/[\p{L}\p{N}_][\p{L}\p{N}_.\-]*(?=\.'.$extension.'\b)/ui', (string) preg_replace('#https?://\S+#i', ' ', $request), $asked);
        $name = self::clean((string) (end($asked[0]) ?: self::title($model)));

        return ('' !== $name ? $name : self::fallback($extension)).'.'.$extension;
    }

    private static function title(SpreadsheetModel|WordModel|DeckModel $model): string
    {
        if ($model instanceof WordModel) {
            foreach ($model->blocks as $block) {
                if (WordBlock::TYPE_HEADING === $block->type) {
                    return (string) ($block->payload['text'] ?? '');
                }
            }

            return '';
        }
        if ($model instanceof DeckModel) {
            return (string) ($model->slides[0]['title'] ?? '');
        }
        $sheet = $model->sheets[0]->name ?? '';

        return 'Sheet1' === $sheet ? '' : $sheet;
    }

    private static function clean(string $name): string
    {
        $safe = (string) preg_replace('/[^\p{L}\p{N}.\-]+/u', '_', $name);

        return trim(mb_substr($safe, 0, self::MAX_CHARS), '_.-');
    }

    private static function fallback(string $extension): string
    {
        return match ($extension) {
            DocumentKind::DOCX => 'document',
            DocumentKind::PPTX => 'presentation',
            default => 'workbook',
        };
    }
}
