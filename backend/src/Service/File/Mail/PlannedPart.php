<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * A part the planner keeps: either the bytes of one entry of Tika's unpack
 * zip, or a text it wrote itself (a mail inside an Outlook mail).
 */
final readonly class PlannedPart
{
    public function __construct(
        public string $name,
        public string $mime,
        public ?int $zipIndex = null,
        public ?string $text = null,
    ) {
    }
}
