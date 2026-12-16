<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Stream\CitationLink;
use App\AI\Tool\TextToolProtocol;

/**
 * One answer of a model other than Claude, piece by piece as it streams,
 * with each source number `[n]` written as a link to its page
 * ({@see ChatRunNumberedSources}).
 *
 * `[3]`, `[3, 5]` and `[3][5]` are sources. Not a source: a number right
 * after a letter or a digit (`items[3]`), the text of a Markdown link
 * (`[3](…)`), and anything in code or in a tool block of a model that calls
 * tools through text. A number no tool of the run gave is left out, so the
 * fact keeps its words and has no link. A page linked right before, with no
 * word in between, is not linked again.
 *
 * Text that may still become a source number is held back until it is
 * decided; {@see self::end()} gives what is left.
 */
final class ChatRunCitedNumbers
{
    /** A source number as a whole, and the start of one. */
    private const CITATION = '/\A\[\s*(\d{1,4}(?:\s*[,;]\s*\d{1,4})*)\s*\]/';
    private const CITATION_START = '/\A\[\s*(?:\d{1,4}(?:\s*[,;]\s*\d{0,4})*\s*)?\z/';

    private const FENCE = '```';

    private string $pending = '';
    private bool $inFence = false;
    private bool $inCode = false;
    private bool $inTool = false;

    /** Spaces after the last text, held until it is clear whether a number that links nothing follows. */
    private string $spaces = '';

    /** The text shown last, to tell `items[3]` from a source. */
    private string $before = '';

    /** @var list<string> the pages linked since the last word */
    private array $linked = [];

    /**
     * @param array<int, string> $pages number => the page's address
     */
    public function __construct(private readonly array $pages)
    {
    }

    /**
     * The answer's full text with its source numbers written as links.
     *
     * @param array<int, string> $pages number => the page's address
     */
    public static function resolve(string $text, array $pages): string
    {
        $answer = new self($pages);

        return $answer->text($text).$answer->end();
    }

    /**
     * The calls with the answer of a `finish` call linked.
     *
     * @param list<array{id: string, name: string, args: array<string, mixed>, signature?: string}> $calls
     * @param array<int, string>                                                                    $pages number => the page's address
     *
     * @return list<array{id: string, name: string, args: array<string, mixed>, signature?: string}>
     */
    public static function inFinish(array $calls, array $pages): array
    {
        foreach ($calls as $i => $call) {
            $result = $call['args']['result'] ?? null;
            if (ChatLoopTools::FINISH === $call['name'] && \is_string($result)) {
                $calls[$i]['args']['result'] = self::resolve($result, $pages);
            }
        }

        return $calls;
    }

    /** The part of the text to show now. */
    public function text(string $text): string
    {
        $this->pending .= $text;

        return $this->scan(false);
    }

    /** What was held back, at the end of the answer. */
    public function end(): string
    {
        return $this->scan(true).$this->flushSpaces();
    }

    private function scan(bool $final): string
    {
        $out = '';
        while ('' !== $this->pending) {
            $step = match (true) {
                $this->inTool => $this->through(TextToolProtocol::CLOSE, $final),
                $this->inFence => $this->through(self::FENCE, $final),
                $this->inCode => $this->through('`', $final),
                default => $this->plain($final),
            };
            if (null === $step) {
                break;
            }
            $out .= $step;
        }

        return $out;
    }

    /**
     * Code or a tool block, shown as it is up to and with its end marker.
     * Null when the rest must wait for more text.
     */
    private function through(string $close, bool $final): ?string
    {
        $at = strpos($this->pending, $close);
        if (false !== $at) {
            $this->inTool = $this->inFence = $this->inCode = false;

            return $this->take($at + \strlen($close), false);
        }
        // Keep the end of the text that may be the start of the end marker.
        $keep = $final ? 0 : self::partialEnd($this->pending, $close);
        $length = \strlen($this->pending) - $keep;

        return $length > 0 ? $this->take($length, false) : null;
    }

    private function plain(bool $final): ?string
    {
        $at = strcspn($this->pending, '[`<');
        if ($at > 0) {
            return $this->take($at, true);
        }
        $rest = $this->pending;
        if ('`' === $rest[0]) {
            if (str_starts_with($rest, self::FENCE)) {
                $this->inFence = true;

                return $this->take(\strlen(self::FENCE), false);
            }
            if (!$final && \strlen($rest) < \strlen(self::FENCE) && '' === trim($rest, '`')) {
                return null;
            }
            $this->inCode = true;

            return $this->take(1, false);
        }
        if ('<' === $rest[0]) {
            if (str_starts_with($rest, TextToolProtocol::OPEN)) {
                $this->inTool = true;

                return $this->take(\strlen(TextToolProtocol::OPEN), false);
            }
            if (!$final && str_starts_with(TextToolProtocol::OPEN, $rest)) {
                return null;
            }

            return $this->take(1, true);
        }

        return $this->bracket($final);
    }

    private function bracket(bool $final): ?string
    {
        $rest = $this->pending;
        if (1 === preg_match(self::CITATION, $rest, $m)) {
            $after = substr($rest, \strlen($m[0]), 1);
            if ('' === $after && !$final) {
                return null;
            }
            if ('(' === $after || ('' === $this->spaces && 1 === preg_match('/[\p{L}\p{N}_]\z/u', $this->before))) {
                return $this->take(\strlen($m[0]), true);
            }
            $this->pending = substr($rest, \strlen($m[0]));

            return $this->links($m[1]);
        }
        if (!$final && \strlen($rest) < 40 && 1 === preg_match(self::CITATION_START, $rest)) {
            return null;
        }

        return $this->take(1, true);
    }

    /** The links of one source mark; nothing when no number names a page of the run. */
    private function links(string $numbers): string
    {
        $out = '';
        foreach (preg_split('/\s*[,;]\s*/', trim($numbers)) ?: [] as $number) {
            $url = $this->pages[(int) $number] ?? null;
            $site = null === $url ? null : CitationLink::site($url);
            if (null === $url || null === $site || \in_array($url, $this->linked, true)) {
                continue;
            }
            $out .= ('' === $out && [] === $this->linked ? '' : ' ').CitationLink::markdown($site, $url);
            $this->linked[] = $url;
        }
        if ('' === $out) {
            // The fact keeps its words; the space before the mark goes with it.
            $this->spaces = '';

            return '';
        }
        $this->before = ')';

        return $this->flushSpaces().$out;
    }

    /** The first bytes of the pending text, shown. */
    private function take(int $length, bool $prose): string
    {
        $text = substr($this->pending, 0, $length);
        $this->pending = substr($this->pending, $length);
        if (1 === preg_match('/[\p{L}\p{N}]/u', $text)) {
            $this->linked = [];
        }
        if (!$prose) {
            $this->before = $text;

            return $this->flushSpaces().$text;
        }
        $out = $this->flushSpaces();
        $trimmed = rtrim($text, " \t");
        $this->spaces = substr($text, \strlen($trimmed));
        if ('' !== $trimmed) {
            $this->before = $trimmed;
        }

        return $out.$trimmed;
    }

    private function flushSpaces(): string
    {
        $spaces = $this->spaces;
        $this->spaces = '';

        return $spaces;
    }

    /** How many bytes at the end of the text could be the start of the marker. */
    private static function partialEnd(string $text, string $marker): int
    {
        for ($n = min(\strlen($marker) - 1, \strlen($text)); $n > 0; --$n) {
            if (str_ends_with($text, substr($marker, 0, $n))) {
                return $n;
            }
        }

        return 0;
    }
}
