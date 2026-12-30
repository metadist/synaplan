<?php

declare(strict_types=1);

namespace App\Model;

/** The beginning of a file's text, and the length of all of it. */
final readonly class FileTextHead
{
    public function __construct(
        public string $text = '',
        public int $bytes = 0,
    ) {
    }

    public function isEmpty(): bool
    {
        return '' === trim($this->text);
    }
}
