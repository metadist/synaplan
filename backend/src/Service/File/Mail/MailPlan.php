<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * The planner's answer for one mail: headers, Tika's body text, the parts to
 * store and the parts left out, or the sentence why the mail cannot be read.
 */
final readonly class MailPlan
{
    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param list<PlannedPart>                 $parts
     * @param list<LeftOut>                     $leftOut
     */
    public function __construct(
        public ?string $failure,
        public array $headers = [],
        public string $body = '',
        public array $parts = [],
        public array $leftOut = [],
    ) {
    }
}
