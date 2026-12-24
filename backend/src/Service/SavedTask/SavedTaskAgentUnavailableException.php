<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

/**
 * The agent of a Saved Task cannot act when a paused run goes on: it was
 * paused meanwhile, or the owner can no longer use it. The run ends with this
 * reason, as a run that starts is refused for it.
 */
final class SavedTaskAgentUnavailableException extends \RuntimeException
{
    public const PAUSED = 'agent_paused';
    public const GONE = 'agent_unavailable';

    /**
     * @param self::PAUSED|self::GONE $reasonKey a sentence under `approval.refusal` of the `approvals` catalog
     */
    private function __construct(
        public readonly string $reasonKey,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function paused(?\Throwable $previous = null): self
    {
        return new self(self::PAUSED, 'The agent of this task is paused', $previous);
    }

    public static function gone(?\Throwable $previous = null): self
    {
        return new self(self::GONE, 'The agent of this task can no longer be used', $previous);
    }
}
