<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

/**
 * Shortens the addresses in a step's error to their host. The rest of an
 * address can carry a key of the connection, and people read these errors on
 * a card, in the chat and in the history.
 */
final readonly class HostOnlyAddresses
{
    /** An address with its host as the first group. Punctuation that ends the sentence around it is not part of it. */
    private const ADDRESS = <<<'REGEX'
        ~\bhttps?:(?:\\?/){2}(?:[^\s/?#"<>\\]*@)?(\[[^\s\]]*\]|[^\s/?#"'<>()\[\],;\\]*)[^\s"<>]*?(?=[)\].,;:!?'’”]*(?:[\s"<>]|$))~iu
        REGEX;

    /** An error that is not valid text is left out: it cannot be searched for addresses. */
    public static function in(string $error): string
    {
        return preg_replace(self::ADDRESS, '$1', $error) ?? '';
    }
}
