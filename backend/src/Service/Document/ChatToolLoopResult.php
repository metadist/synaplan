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

    /** This result, with what an earlier run for the same turn used and cost. */
    public function including(self $earlier): self
    {
        $usage = $this->usage;
        foreach ($earlier->usage as $key => $value) {
            $usage[$key] = is_numeric($value) ? (int) ($usage[$key] ?? 0) + (int) $value : $usage[$key] ?? $value;
        }
        $isMetered = $this->facadeMetered || $earlier->facadeMetered;

        return new self(
            $this->content,
            $this->session,
            $usage,
            $isMetered,
            $isMetered ? number_format((float) $this->facadeChargedCost + (float) $earlier->facadeChargedCost, 6, '.', '') : null,
            $this->facadePriceKnown && $earlier->facadePriceKnown,
            $this->finished,
        );
    }
}
