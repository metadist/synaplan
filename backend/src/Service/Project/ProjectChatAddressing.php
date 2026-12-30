<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * Whether a message speaks to the AI, in a chat other people write in too
 * (`03_contracts.md` §24.1). A rule over the words alone: no model is asked,
 * so the same message always gets the same answer.
 *
 * Who may write in the chat, and what a message replies to, is not known
 * here: see {@see \App\Service\Chat\Shared\TalkAmongPeople}.
 */
final class ProjectChatAddressing
{
    /**
     * The handles of the AI in the five languages of the app, and its name.
     * The composer knows the same ones (`frontend/src/utils/mention.ts`).
     */
    public const HANDLES = ['ai', 'ki', 'ia', 'yz', 'synaplan'];

    /** A block of code; one that was never closed goes on to the end. */
    private const FENCE = '/^[ \t]*(`{3,}|~{3,})[^\n]*(?:\n.*?(?:^[ \t]*\1[`~]*[ \t]*$|\z)|\z)/msu';

    /** A pasted text the composer keeps as an attachment of the message. */
    private const PASTED = '/<pasted-content>.*?(?:<\/pasted-content>|\z)/su';

    private const QUOTED_LINE = '/^[ \t]*>.*$/mu';

    /**
     * Words of somebody else inside one line. A quote opens after a space or a
     * bracket, so 5" is a measure. All kinds are looked for in one go, from left
     * to right: »a« and «a» open with the other's end.
     */
    private const QUOTED_WORDS = '/(?<![^\s(\[{:*_~-])"[^"\n]+"|„[^„“”"\n]+[“”"]|“[^“”\n]+”|«[^«»\n]+»|»[^«»\n]+«/u';

    private function __construct()
    {
    }

    /**
     * Whether the message names the AI, outside of quoted text and code.
     *
     * @param array<array-key, string> $names the people it can be for: `@Ki Nguyen` is one of them
     */
    public static function namesAi(string $text, array $names = []): bool
    {
        $text = self::ownWords($text);
        foreach ($names as $name) {
            if (!\in_array(mb_strtolower($name), self::HANDLES, true)) {
                $text = preg_replace('/@'.preg_quote($name, '/').'(?![\p{L}\p{N}\p{M}_])/iu', ' ', $text) ?? $text;
            }
        }
        // Not inside a mail address, a path or a longer name: `x@ai.com`, `site.com/@ai`, `@ai-team`.
        $handle = '/(?<![\p{L}\p{N}\p{M}_@\/])@(?:'.implode('|', self::HANDLES).')(?![\p{L}\p{N}\p{M}_@]|[.\-][\p{L}\p{N}])/iu';

        return 1 === preg_match($handle, $text);
    }

    /**
     * Whether the message begins with the handle of one of these people, by
     * their whole name or their first one.
     *
     * @param array<array-key, string> $names
     */
    public static function beginsWithPerson(string $text, array $names): bool
    {
        $text = ltrim(self::ownWords($text));
        foreach ($names as $name) {
            foreach (array_unique([$name, preg_split('/\s+/u', $name)[0] ?? '']) as $called) {
                if ('' !== $called && 1 === preg_match('/^@'.preg_quote($called, '/').'(?![\p{L}\p{N}\p{M}_])/iu', $text)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The message without what it quotes, pastes or shows as code. */
    private static function ownWords(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
        foreach ([self::PASTED, self::FENCE, self::QUOTED_LINE] as $pattern) {
            // A text the engine gives up on is read as it stands.
            $text = preg_replace($pattern, ' ', $text) ?? $text;
        }
        $text = self::withoutInlineCode($text);

        return preg_replace(self::QUOTED_WORDS, ' ', $text) ?? $text;
    }

    /**
     * Code inside a line goes from a run of backticks to the next run of the
     * same length. Each run is looked at once: a pattern would search the whole
     * text again for every one of them, and the chat is locked meanwhile.
     */
    private static function withoutInlineCode(string $text): string
    {
        preg_match_all('/`+/', $text, $found, \PREG_OFFSET_CAPTURE);
        $runs = $found[0];
        $closing = $next = [];
        for ($i = \count($runs) - 1; $i >= 0; --$i) {
            $length = \strlen($runs[$i][0]);
            $closing[$i] = $next[$length] ?? null;
            $next[$length] = $i;
        }

        $kept = '';
        $from = 0;
        foreach ($runs as $i => [, $start]) {
            if ($start < $from || null === $closing[$i]) {
                continue;
            }
            [$end, $endsAt] = $runs[$closing[$i]];
            $kept .= substr($text, $from, $start - $from).' ';
            $from = $endsAt + \strlen($end);
        }

        return $kept.substr($text, $from);
    }
}
