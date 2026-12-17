<?php

declare(strict_types=1);

namespace App\AI\Messages\Tools;

use App\Service\Tool\Execution\ToolLimits;

/**
 * Pages Synaplan may still open while it answers one message.
 *
 * {@see GatewayToolLoop} creates one per message and hands it to every tool
 * round, so the count holds for a streamed answer too and never carries over
 * into the next request on a long-lived worker.
 */
final class WebFetchBudget
{
    private int $used = 0;

    /**
     * @param int|null $textChars the room one web tool result may take in this message, set by a
     *                            caller that knows the model's context window and the budget;
     *                            null keeps {@see ToolLimits::RESULT_CHARS}
     */
    public function __construct(
        private readonly int $max,
        private readonly ?int $textChars = null,
    ) {
    }

    /** Characters the text of one web tool result (a search with its passages, a page) may take. */
    public function textChars(): int
    {
        return max(ToolLimits::RESULT_CHARS, $this->textChars ?? ToolLimits::RESULT_CHARS);
    }

    public function claim(): bool
    {
        if ($this->used >= $this->max) {
            return false;
        }
        ++$this->used;

        return true;
    }
}
