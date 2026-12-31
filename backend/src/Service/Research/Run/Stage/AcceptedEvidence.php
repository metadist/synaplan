<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

use App\Service\Research\Run\Ledger\CanonicalUrl;
use App\Service\Research\Run\Ledger\EvidenceCard;
use App\Service\Research\Run\Ledger\EvidenceLedger;
use App\Service\Research\Run\Ledger\PassageMap;
use App\Service\Research\Run\Ledger\PassageVerifier;
use App\Service\Research\Run\Ledger\QuoteMatch;

/**
 * Drops a finding whose passages do not exist, removes a quote that is not
 * in its passage, and keeps a lead only when it is a link id from the page.
 */
final readonly class AcceptedEvidence
{
    private const MAX_ABOVE_CHARS = 200;
    private const MAX_CITED_CHARS = 2400;
    private const MAX_LEADS = 5;

    public function __construct(private PassageVerifier $verifier)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $links
     *
     * @return array{cards: list<EvidenceCard>, leads: list<array{url: string, point: string}>}
     */
    public function accept(string $sourceId, array $data, PassageMap $map, array $links, EvidenceLedger $ledger): array
    {
        $cards = [];
        foreach (is_array($data['findings'] ?? null) ? $data['findings'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $card = $this->card($sourceId, $row, $map, $ledger);
            if ($card instanceof EvidenceCard) {
                $cards[] = $card;
            }
        }

        return ['cards' => $cards, 'leads' => $this->leads($data['leads'] ?? null, $links, $ledger)];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function card(string $sourceId, array $row, PassageMap $map, EvidenceLedger $ledger): ?EvidenceCard
    {
        $fact = trim((string) ($row['fact'] ?? ''));
        $point = $this->pointId($ledger, (string) ($row['point'] ?? ''));
        if ('' === $fact || null === $ledger->source($sourceId) || '' === $point) {
            return null;
        }
        $passages = $this->passageIds($row['passages'] ?? null, $map);
        if ([] === $passages) {
            return null;
        }

        return new EvidenceCard(
            '',
            $sourceId,
            $point,
            $fact,
            $passages,
            $this->quote($row['quote'] ?? null, $passages, $map),
            (string) ($row['confidence'] ?? 'medium'),
            $this->words($passages, $map),
        );
    }

    /**
     * The cited passages word for word, which the fact-check reads. They come
     * in the order of the page, each with the short lines above it: a heading,
     * a day or the name of a row says what a figure belongs to, and the reader
     * can take the day from one block and the figures from another. A mark
     * stands where the page has more between them. The cited words come first
     * when room is short, and a finding that cites half the page keeps the
     * beginning, up to a whole word where the text has spaces.
     *
     * @param list<string> $passages
     */
    private function words(array $passages, PassageMap $map): string
    {
        $shown = [];
        foreach ($map->passages as $index => $passage) {
            if (in_array($passage->id, $passages, true)) {
                $shown[$index] = $passage->text;
            }
        }
        $free = self::MAX_CITED_CHARS - mb_strlen(implode(EvidenceCard::GAP, $shown));
        foreach (array_keys($shown) as $index) {
            $room = min($free, self::MAX_ABOVE_CHARS);
            for ($above = $index - 1; $above >= 0 && !isset($shown[$above]); --$above) {
                $text = EvidenceCard::ABOVE.str_replace("\n", "\n".EvidenceCard::ABOVE, $map->passages[$above]->text);
                $length = mb_strlen($text.EvidenceCard::GAP);
                if ($length > $room) {
                    break;
                }
                $shown[$above] = $text;
                $room -= $length;
                $free -= $length;
            }
        }
        ksort($shown);
        $words = '';
        foreach ($shown as $index => $text) {
            $words .= match (true) {
                '' === $words => '',
                isset($shown[$index - 1]) => "\n",
                default => EvidenceCard::GAP,
            }.$text;
        }
        if (mb_strlen($words) <= self::MAX_CITED_CHARS) {
            return $words;
        }

        return (string) preg_replace('/(?<=\s)\S{1,100}$/u', '', mb_substr($words, 0, self::MAX_CITED_CHARS));
    }

    /**
     * @param list<string> $passages
     *
     * @return list<QuoteMatch>
     */
    private function quote(mixed $quote, array $passages, PassageMap $map): array
    {
        if (!is_array($quote) || !is_string($quote['text'] ?? null) || !is_string($quote['passage'] ?? null)) {
            return [];
        }
        $passage = $this->passageId($quote['passage'], $map);
        $words = preg_split('/\s+/u', trim($quote['text'])) ?: [];
        if (count($words) > 25 || null === $passage || !in_array($passage, $passages, true)) {
            return [];
        }
        $match = $this->verifier->quoteInPassage($quote['text'], $passage, $map);

        return $match instanceof QuoteMatch ? [$match] : [];
    }

    /**
     * @param list<string> $links
     *
     * @return list<array{url: string, point: string}>
     */
    private function leads(mixed $rows, array $links, EvidenceLedger $ledger): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $kept = [];
        foreach ($rows as $row) {
            if (count($kept) >= self::MAX_LEADS || !is_array($row) || !is_string($row['link'] ?? null)) {
                continue;
            }
            if (1 !== preg_match('/^L(\d+)$/', $row['link'], $match)) {
                continue;
            }
            $url = $links[(int) $match[1] - 1] ?? null;
            $point = $this->pointId($ledger, (string) ($row['point'] ?? ''));
            if (!is_string($url) || '' === $point) {
                continue;
            }
            $key = CanonicalUrl::key($url);
            if (null === $key || isset($kept[$key])) {
                continue;
            }
            $kept[$key] = ['url' => $key, 'point' => $point];
        }

        return array_values($kept);
    }

    /**
     * Models name a point by its id, by the number alone, by its title, or by
     * "p1 Unit price" the way the prompt lists the points. An answer that names
     * a real point is kept.
     */
    private function pointId(EvidenceLedger $ledger, string $point): string
    {
        $point = trim($point);
        if ($this->pointExists($ledger, $point)) {
            return $point;
        }
        foreach ($ledger->points() as $known) {
            if ('' !== $point && 0 === strcasecmp($known->title, $point)) {
                return $known->id;
            }
        }
        if (1 === preg_match('/^(?|p\s*(\d+)\b.*|(\d+))$/is', $point, $match) && $this->pointExists($ledger, 'p'.$match[1])) {
            return 'p'.$match[1];
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function passageIds(mixed $raw, PassageMap $map): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $id) {
            if (!is_string($id)) {
                continue;
            }
            $resolved = $this->passageId($id, $map);
            if (null !== $resolved) {
                $ids[$resolved] = $resolved;
            }
        }

        return array_values($ids);
    }

    private function passageId(string $id, PassageMap $map): ?string
    {
        $id = trim($id, " \t\n\r\0\x0B[]()");
        if ('' !== $id && null !== $map->text($id)) {
            return $id;
        }
        $bare = preg_replace('/^(?:§|section|passage|p)\s*/iu', '', $id) ?? $id;
        if (1 === preg_match('/^(\d+)$/u', trim($bare), $match) && null !== $map->text('§'.$match[1])) {
            return '§'.$match[1];
        }

        return null;
    }

    private function pointExists(EvidenceLedger $ledger, string $point): bool
    {
        foreach ($ledger->points() as $known) {
            if ($known->id === $point) {
                return true;
            }
        }

        return false;
    }
}
