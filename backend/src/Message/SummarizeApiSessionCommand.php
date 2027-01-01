<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Backgrounded API-session summary refresh.
 *
 * Dispatched after an API gateway request (Anthropic-compatible /v1/messages
 * or OpenAI-compatible /v1/chat/completions) has been served and metered, so
 * the request path never waits on the summarizer. The handler folds the new
 * request/response excerpt into a rolling 2-3 sentence session summary kept
 * in a per-session BMESSAGES chat via
 * {@see \App\Service\MessagesGateway\ApiSessionSummaryService::record()}.
 *
 * Excerpts are capped at dispatch time (see the service constants) — the
 * queue payload never carries full transcripts.
 *
 * Routed to `async_ai_high` (see `messenger.yaml`).
 */
final readonly class SummarizeApiSessionCommand
{
    /** No model reads the session: the person's own words stand in for the summary. */
    public const NO_MODEL = 0;

    /**
     * @param int|null   $summaryModelId the model that writes the summary, or {@see NO_MODEL}; null for the one the account sums up with
     * @param int|null   $id             one of its own for each request ({@see newId()}), and the same when the queue
     *                                   hands the command out again because a worker died over it
     * @param float|null $at             when the answer was complete, as a Unix time. The queue can be far behind
     */
    public function __construct(
        private int $userId,
        private string $sessionKey,
        private string $client,
        private string $model,
        private string $requestExcerpt,
        private string $responseExcerpt,
        private bool $interrupted = false,
        private ?int $summaryModelId = null,
        private ?int $id = null,
        private ?float $at = null,
    ) {
    }

    /** Above every time in milliseconds, which other tracking ids are, and exact in JavaScript. */
    public static function newId(): int
    {
        return random_int(1_000_000_000_000_000, 9_007_199_254_740_991);
    }

    public function getId(): ?int
    {
        // A command queued before this field existed comes back without it.
        return $this->id ?? null;
    }

    public function getAt(): ?float
    {
        // The same.
        return $this->at ?? null;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getSessionKey(): string
    {
        return $this->sessionKey;
    }

    /**
     * Client label, e.g. 'claude-code' or 'openai-api'.
     */
    public function getClient(): string
    {
        return $this->client;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getRequestExcerpt(): string
    {
        return $this->requestExcerpt;
    }

    public function getResponseExcerpt(): string
    {
        return $this->responseExcerpt;
    }

    public function isInterrupted(): bool
    {
        return $this->interrupted;
    }

    public function getSummaryModelId(): ?int
    {
        // A command queued before this field existed comes back without it.
        return $this->summaryModelId ?? null;
    }
}
