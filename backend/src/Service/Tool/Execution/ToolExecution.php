<?php

declare(strict_types=1);

namespace App\Service\Tool\Execution;

use App\Service\Document\Tool\DocumentToolResult;

/**
 * What an executor returns before the invoker clamps the text.
 */
final readonly class ToolExecution
{
    /**
     * @param array<string, mixed> $details   caller-specific fields (usage labels, raw MCP content). Never arguments.
     * @param int                  $roomChars the room the text was sized for; the invoker clamps it there
     *                                        and never below {@see ToolLimits::RESULT_CHARS}
     */
    public function __construct(
        public string $text,
        public bool $isError,
        public string $source,
        public string $kind,
        public ?DocumentToolResult $document = null,
        public array $details = [],
        public int $roomChars = ToolLimits::RESULT_CHARS,
    ) {
    }
}
