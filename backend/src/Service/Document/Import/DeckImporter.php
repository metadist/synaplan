<?php

declare(strict_types=1);

namespace App\Service\Document\Import;

use App\Service\Document\Model\DeckModel;

/**
 * Best-effort PPTX import: slide titles from slide XML. Layout is not preserved.
 */
final class DeckImporter
{
    /**
     * @return array{model: DeckModel, report: ImportFidelityReport}
     */
    public function import(string $absolutePath): array
    {
        $slides = [];
        $notes = ['Slide layout, images and speaker notes are not imported.'];
        if (!class_exists(\ZipArchive::class) || !is_file($absolutePath)) {
            return [
                'model' => DeckModel::empty(),
                'report' => ImportFidelityReport::lossy(['Could not open the presentation.']),
            ];
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($absolutePath)) {
            return [
                'model' => DeckModel::empty(),
                'report' => ImportFidelityReport::lossy(['Could not open the presentation ZIP.']),
            ];
        }
        for ($i = 1; $i < 200; ++$i) {
            $xml = $zip->getFromName(sprintf('ppt/slides/slide%d.xml', $i));
            if (false === $xml) {
                break;
            }
            $bullets = $this->allTexts($xml);
            // Our own decks number every slide after the first in a last text box.
            if ($i > 1 && \count($bullets) > 1 && (string) $i === $bullets[\count($bullets) - 1]) {
                array_pop($bullets);
            }
            $title = (string) array_shift($bullets);
            $slides[] = [
                'title' => $title,
                'bullets' => $bullets,
                'titleSlide' => 1 === $i,
                'imageReferences' => [],
            ];
        }
        $zip->close();

        return [
            'model' => new DeckModel($slides),
            'report' => ImportFidelityReport::lossy($notes),
        ];
    }

    /**
     * @return list<string>
     */
    private function allTexts(string $xml): array
    {
        // A run holds its text plainly or, in a deck this app wrote, as CDATA.
        preg_match_all('/<a:t[^>]*>(?:<!\[CDATA\[(.*?)\]\]>|([^<]+))<\/a:t>/s', $xml, $matches, PREG_SET_ORDER);
        $out = [];
        foreach ($matches as $match) {
            $text = '' !== $match[1] ? $match[1] : html_entity_decode($match[2] ?? '', ENT_QUOTES | ENT_XML1);
            if ('' !== trim($text)) {
                $out[] = $text;
            }
        }

        return $out;
    }
}
