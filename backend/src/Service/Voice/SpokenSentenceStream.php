<?php

declare(strict_types=1);

namespace App\Service\Voice;

/**
 * Turns an answer that arrives in pieces into whole sentences. Each sentence
 * is handed on the moment it is complete, so the voice starts speaking while
 * the rest of the answer is still being written.
 */
final class SpokenSentenceStream
{
    /**
     * Shorter pieces ("1.", "e.g.") are joined with what follows. The length
     * also covers a leading history stamp, so it is removed before any text
     * is handed on.
     */
    private const MIN_SENTENCE_CHARS = 24;

    private const SENTENCE_END = '/[.!?…。！？]["\'”’)\]]*\s+|\n+/u';

    /** A source marker ("[1]", "[2, 3]") belongs to the written answer. */
    private const SOURCE_MARKER = '/\s*\[\d+(?:\s*,\s*\d+)*\]/';

    private const ECHOED_HISTORY_STAMP = '/^\[\d{14}\]:\s*/';

    private string $pending = '';

    private bool $started = false;

    /** @var list<string> the handed-on pieces, with their trailing whitespace */
    private array $handedOn = [];

    /**
     * @param \Closure(string): void $say
     */
    public function __construct(private readonly \Closure $say)
    {
    }

    public function push(string $delta): void
    {
        $this->pending .= $delta;
        if (!$this->started) {
            $this->pending = ltrim($this->pending);
            if (mb_strlen($this->pending) < self::MIN_SENTENCE_CHARS) {
                return;
            }
            $this->pending = preg_replace(self::ECHOED_HISTORY_STAMP, '', $this->pending, 1) ?? $this->pending;
            $this->started = true;
        }

        while (null !== ($sentence = $this->nextSentence())) {
            $this->handedOn[] = $sentence;
            $spoken = self::spoken($sentence);
            if ('' !== $spoken) {
                ($this->say)($spoken);
            }
        }
    }

    /**
     * What is left to say once the turn is over. The final answer can differ
     * from what was streamed: a sentence before a hand-off is followed by
     * another handler's text. Only text that was really said is cut off, so
     * nothing is lost and nothing is said twice.
     */
    public function rest(string $final): string
    {
        $final = trim($final);
        $count = count($this->handedOn);
        for ($from = 0; $from < $count; ++$from) {
            $said = rtrim(implode('', array_slice($this->handedOn, $from)));
            if ('' !== $said && str_starts_with($final, $said)) {
                return self::spoken(substr($final, strlen($said)));
            }
        }

        return self::spoken($final);
    }

    /**
     * The text as it is said aloud: without the source markers of a document
     * answer.
     */
    public static function spoken(string $text): string
    {
        return trim(preg_replace(self::SOURCE_MARKER, '', $text) ?? $text);
    }

    private function nextSentence(): ?string
    {
        $offset = 0;
        while (1 === preg_match(self::SENTENCE_END, $this->pending, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $match[0][1] + strlen($match[0][0]);
            $sentence = substr($this->pending, 0, $offset);
            if (mb_strlen(trim($sentence)) >= self::MIN_SENTENCE_CHARS) {
                $this->pending = substr($this->pending, $offset);

                return $sentence;
            }
        }

        return null;
    }
}
