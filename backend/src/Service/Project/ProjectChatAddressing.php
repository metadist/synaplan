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

    private const INLINE_CODE = '/(`+)(?!`).+?(?<!`)\1(?!`)/su';

    /** Words of somebody else inside one line. A quote opens after a space or a bracket, so 5" is a measure. */
    private const QUOTED_WORDS = [
        '/(?<![^\s(\[{:*_~-])"[^"\n]+"/u',
        '/„[^“”"\n]+[“”"]/u',
        '/“[^”\n]+”/u',
        '/«[^»\n]+»/u',
        '/»[^«\n]+«/u',
    ];

    private function __construct()
    {
    }

    /** Whether the message names the AI, outside of quoted text and code. */
    public static function namesAi(string $text): bool
    {
        // Not inside a mail address, a path or a longer name: `x@ai.com`, `site.com/@ai`, `@ai-team`.
        $handle = '/(?<![\p{L}\p{N}\p{M}_@\/])@(?:'.implode('|', self::HANDLES).')(?![\p{L}\p{N}\p{M}_@]|[.\-][\p{L}\p{N}])/iu';

        return 1 === preg_match($handle, self::ownWords($text));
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
        foreach ([self::PASTED, self::FENCE, self::QUOTED_LINE, self::INLINE_CODE, ...self::QUOTED_WORDS] as $pattern) {
            // A text the engine gives up on is read as it stands.
            $text = preg_replace($pattern, ' ', $text) ?? $text;
        }

        return $text;
    }
}
