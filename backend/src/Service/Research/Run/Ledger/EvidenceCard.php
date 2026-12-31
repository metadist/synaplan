<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Ledger;

final readonly class EvidenceCard
{
    /** Stands between two texts of a page that do not follow each other there. The prompt of the check explains it. */
    public const GAP = "\n[…]\n";

    /** Starts a line that the reader did not cite: it stands right above the cited words and says what they belong to. Not ↑, which starts a footnote on Wikipedia. */
    public const ABOVE = '↥ ';

    /**
     * @param list<string>     $passages
     * @param list<QuoteMatch> $quotes
     * @param string           $cited    the words of those passages, with the lines above them marked; empty for evidence stored before they were kept
     */
    public function __construct(
        public string $id,
        public string $sourceId,
        public string $pointId,
        public string $fact,
        public array $passages,
        public array $quotes,
        public string $confidence = 'medium',
        public string $cited = '',
    ) {
    }

    public static function withoutLinesAbove(string $cited): string
    {
        return (string) preg_replace('/^'.preg_quote(self::ABOVE, '/').'.*(?:\n|$)/mu', '', $cited);
    }

    /**
     * What a caller of the run and the lead model see. The cited words are a
     * page's text and stay with the run.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'source' => $this->sourceId,
            'point' => $this->pointId,
            'fact' => $this->fact,
            'passages' => $this->passages,
            'quotes' => array_map(static fn (QuoteMatch $quote): array => $quote->toArray(), $this->quotes),
            'confidence' => $this->confidence,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): ?self
    {
        $id = (string) ($row['id'] ?? '');
        if ('' === $id) {
            return null;
        }
        $passages = [];
        foreach (is_array($row['passages'] ?? null) ? $row['passages'] : [] as $passage) {
            if (is_string($passage)) {
                $passages[] = $passage;
            }
        }

        return new self(
            $id,
            (string) ($row['source'] ?? ''),
            (string) ($row['point'] ?? ''),
            PlainText::line((string) ($row['fact'] ?? ''), 2000),
            $passages,
            self::quotesFrom($row['quotes'] ?? []),
            (string) ($row['confidence'] ?? 'medium'),
            is_string($row['cited'] ?? null) ? $row['cited'] : '',
        );
    }

    /**
     * @return list<QuoteMatch>
     */
    private static function quotesFrom(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $quotes = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['text'] ?? null) || !is_string($row['passage'] ?? null)) {
                continue;
            }
            $quotes[] = new QuoteMatch($row['text'], $row['passage'], true === ($row['verified'] ?? false));
        }

        return $quotes;
    }
}
