<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Entity\File;
use App\Service\Document\Tool\DocumentToolResult;

final readonly class DocumentEditResult
{
    /**
     * @param list<DocumentToolResult> $steps
     * @param array<string, mixed>     $usage
     * @param bool                     $isComplete false when a limit ended the edit while the model still made changes
     */
    public function __construct(
        public string $content,
        public ?File $file,
        public array $steps,
        public array $usage = [],
        public ?int $version = null,
        public bool $fidelityLossy = false,
        public bool $facadeMetered = false,
        public ?string $facadeChargedCost = null,
        public bool $facadePriceKnown = true,
        public bool $isComplete = true,
    ) {
    }
}
