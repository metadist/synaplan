<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Stream\StreamChunk;

/**
 * Watches one model call of a chat run: how long the model took before it
 * wrote or called something, and the reasoning the provider passed on in
 * that time. A call that does not stream thinks for as long as it takes.
 */
final class ChatRunThinking
{
    /** Reasoning beyond this is not gathered; the step list cuts it shorter still. */
    private const MAX_CHARS = 20_000;

    private int $began;

    private ?int $ended = null;

    private string $text = '';

    public function __construct()
    {
        $this->began = hrtime(true);
    }

    public function saw(StreamChunk $chunk): void
    {
        if ('reasoning' === $chunk->type) {
            if (mb_strlen($this->text) < self::MAX_CHARS) {
                $this->text .= $chunk->content;
            }

            return;
        }
        if (null !== $this->ended) {
            return;
        }
        if ('tool_call_delta' === $chunk->type || ('content' === $chunk->type && '' !== trim($chunk->content))) {
            $this->ended = hrtime(true);
        }
    }

    public function text(): string
    {
        return trim($this->text);
    }

    public function ms(): int
    {
        return max(0, intdiv(($this->ended ?? hrtime(true)) - $this->began, 1_000_000));
    }
}
