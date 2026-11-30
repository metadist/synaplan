<?php

declare(strict_types=1);

namespace App\Service\Guard;

/**
 * What a held-back message gets instead of an AI answer. A silent reply
 * sends nothing: the sender has hit the guard too often today.
 */
final readonly class InjectionReply
{
    public function __construct(
        public string $text,
        public ?string $imagePath,
        public string $language,
        public string $variant,
        public bool $silent,
        public InjectionVerdict $verdict,
    ) {
    }
}
