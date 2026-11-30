<?php

declare(strict_types=1);

namespace App\AI\Messages;

use Symfony\Component\HttpFoundation\Request;

/**
 * Opt-in desktop headers on POST /v1/messages. Unknown x-synaplan-* headers
 * are ignored. Invalid / missing values become null (today's behaviour).
 */
final readonly class DesktopTurnOptions
{
    public const HEADER_AGENT_ID = 'x-synaplan-agent-id';
    public const HEADER_RAG_GROUP_KEY = 'x-synaplan-rag-group-key';
    public const HEADER_MEMORIES = 'x-synaplan-memories';

    /** The one value of {@see self::HEADER_MEMORIES} that means something. */
    private const MEMORIES_OFF = 'off';

    /**
     * @param bool $memoriesOff The client asked for a turn without the
     *                          account's memories (x-synaplan-memories: off).
     *                          Unlike x-synaplan-context: off this keeps the
     *                          knowledge search. It can only take memories
     *                          away: nothing a client sends adds memories the
     *                          operator did not switch on.
     */
    public function __construct(
        public ?int $agentId,
        public ?string $ragGroupKey,
        public bool $memoriesOff = false,
    ) {
    }

    public static function none(): self
    {
        return new self(null, null);
    }

    public static function fromRequest(Request $request): self
    {
        $rawAgent = trim((string) $request->headers->get(self::HEADER_AGENT_ID, ''));
        $agentId = ctype_digit($rawAgent) ? (int) $rawAgent : null;
        if (null !== $agentId && $agentId < 1) {
            $agentId = null;
        }

        $rag = trim((string) $request->headers->get(self::HEADER_RAG_GROUP_KEY, ''));
        $memories = strtolower(trim((string) $request->headers->get(self::HEADER_MEMORIES, '')));

        return new self($agentId, '' !== $rag ? $rag : null, self::MEMORIES_OFF === $memories);
    }

    /**
     * True when the turn pins neither an Assistant nor a knowledge folder.
     * The memories header does not count: it asks for less, not for more.
     */
    public function isEmpty(): bool
    {
        return null === $this->agentId && null === $this->ragGroupKey;
    }
}
