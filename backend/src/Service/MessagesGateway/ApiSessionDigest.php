<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use App\AI\Messages\AnthropicContentText;

/**
 * The summary of an API session while it is brought up to date.
 *
 * A session can change its model, and with it the provider that reads it. An
 * answer can also arrive after newer ones of another model. So a model gets
 * only what was asked of itself: its own entries and its own summary. What
 * the session held before stays in front as {@see self::$start}, which no
 * model reads.
 *
 * @phpstan-import-type State from ApiSessionStates
 */
final readonly class ApiSessionDigest
{
    private const MAX_CHARS = 600;
    private const START_MAX_CHARS = 200;
    private const READ_MAX_ENTRIES = 20;
    private const READ_MAX_CHARS = 8000;

    /**
     * @param string       $start   how the session began, in front of a summary that does not cover it
     * @param string       $summary what the reader has summed up so far
     * @param int|null     $reader  who may read the summary and the entries, as a request names it
     *                              ({@see \App\Message\SummarizeApiSessionCommand::getSummaryModelId()})
     * @param list<string> $entries what was asked of the reader and is not in the summary yet
     */
    private function __construct(
        public string $start,
        public string $summary,
        public ?int $reader,
        public array $entries,
    ) {
    }

    /** @param State $state */
    public static function of(array $state, ?int $reader): self
    {
        $isOwn = $state['reader'] === $reader;
        $start = $isOwn ? $state['start'] : self::clip(trim($state['start'].' '.$state['summary']), self::START_MAX_CHARS);
        $own = array_filter($state['pending'], static fn (array $entry): bool => $entry['reader'] === $reader);
        if ('' === $start.$state['summary']) {
            // Nobody has summed up the requests before, and this reader must not.
            $others = array_filter($state['pending'], static fn (array $entry): bool => $entry['reader'] !== $reader);
            $start = self::clip(implode(' ', self::requests(array_column($others, 'text'))), self::START_MAX_CHARS);
        }

        return new self($start, $isOwn ? $state['summary'] : '', $reader, array_column($own, 'text'));
    }

    /**
     * The entries a model is asked to sum up: the newest that fit. The chat
     * gets all of them.
     *
     * @return list<string>
     */
    public function toRead(): array
    {
        $entries = \array_slice($this->entries, -self::READ_MAX_ENTRIES);
        while (\count($entries) > 1 && array_sum(array_map(mb_strlen(...), $entries)) > self::READ_MAX_CHARS) {
            array_shift($entries);
        }

        return array_map(static fn (string $entry): string => self::clip($entry, self::READ_MAX_CHARS), $entries);
    }

    public function withSummary(string $summary): self
    {
        return new self($this->start, self::clip($summary, self::room($this->start)), $this->reader, []);
    }

    /**
     * Stands in where no model sums the session up: what the person asked
     * first and, as far as there is room, what they asked last.
     */
    public function inTheirWords(): self
    {
        $asked = self::requests($this->entries);
        if ([] === $asked) {
            return new self($this->start, $this->summary, $this->reader, []);
        }
        $start = '' !== $this->start ? $this->start : self::clip($this->summary, self::START_MAX_CHARS);
        if ('' === $start && \count($asked) > 1) {
            $start = self::clip(array_shift($asked), self::START_MAX_CHARS);
        }

        return new self($start, self::newest($asked, self::room($start)), $this->reader, []);
    }

    public function text(): string
    {
        return trim($this->start.' '.$this->summary);
    }

    /**
     * Split a folded "Request: …\nResponse: …" entry back into its turns.
     *
     * @return array{0: string, 1: string} request text, response text (either may be empty)
     */
    public static function splitTurn(string $entry): array
    {
        if (1 !== preg_match('/^Request:[ \t]*(.*?)(?:\nResponse:[ \t]*(.*))?$/s', $entry, $match)) {
            return ['', ''];
        }

        return [trim((string) $match[1]), trim((string) ($match[2] ?? ''))];
    }

    public static function clip(string $value, int $maxChars): string
    {
        if (mb_strlen($value) <= $maxChars) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $maxChars)).'…';
    }

    /**
     * @param list<string> $entries
     *
     * @return list<string>
     */
    private static function requests(array $entries): array
    {
        $requests = array_map(static fn (string $entry): string => trim(AnthropicContentText::humanText(self::splitTurn($entry)[0])), $entries);

        return array_values(array_filter($requests, static fn (string $request): bool => '' !== $request));
    }

    /**
     * The last request, and those before it that fit in whole.
     *
     * @param list<string> $requests
     */
    private static function newest(array $requests, int $room): string
    {
        $text = self::clip((string) array_pop($requests), $room);
        foreach (array_reverse($requests) as $request) {
            if (mb_strlen($request.' '.$text) > $room) {
                break;
            }
            $text = $request.' '.$text;
        }

        return $text;
    }

    private static function room(string $start): int
    {
        return self::MAX_CHARS - ('' === $start ? 0 : mb_strlen($start) + 2);
    }
}
