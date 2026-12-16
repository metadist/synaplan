<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Service\Document\Tool\DocumentSession;

final readonly class ChatToolLoopResult
{
    /**
     * @param array<string, mixed> $usage
     * @param bool                 $finished false when a limit ended the loop while the model still called tools
     */
    public function __construct(
        public string $content,
        public DocumentSession $session,
        public array $usage = [],
        public bool $facadeMetered = false,
        public ?string $facadeChargedCost = null,
        public bool $facadePriceKnown = true,
        public bool $finished = true,
    ) {
    }
}
