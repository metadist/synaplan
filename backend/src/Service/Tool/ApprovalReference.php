<?php

declare(strict_types=1);

namespace App\Service\Tool;

/**
 * Parses BREQUESTEDBY into a structured reference the frontend never splits.
 */
final readonly class ApprovalReference
{
    public const KIND_CHAT = 'chat';
    public const KIND_TASK_RUN = 'task_run';
    public const KIND_AGENT_PUBLISH = 'agent_publish';
    /** A client asked through the hub ({@see \App\Service\Hub\HubApprovals}). */
    public const KIND_HUB = 'hub';

    public function __construct(
        public string $kind,
        public string $raw,
        public ?int $messageId = null,
        public ?int $runId = null,
        public ?string $nodeId = null,
        public ?int $chatId = null,
        public ?int $taskId = null,
        public ?int $agentId = null,
        public ?string $chatRunId = null,
    ) {
    }

    public static function chat(int $messageId): self
    {
        return new self(self::KIND_CHAT, 'chat:'.$messageId, messageId: $messageId);
    }

    public static function taskRun(int $runId, string $nodeId): self
    {
        return new self(self::KIND_TASK_RUN, sprintf('task_run:%d:%s', $runId, $nodeId), runId: $runId, nodeId: $nodeId);
    }

    public static function parse(string $requestedBy): self
    {
        if (str_starts_with($requestedBy, 'chat:')) {
            $id = substr($requestedBy, 5);

            return new self(self::KIND_CHAT, $requestedBy, messageId: ctype_digit($id) ? (int) $id : null);
        }
        if (str_starts_with($requestedBy, 'task_run:')) {
            $rest = substr($requestedBy, 9);
            $parts = explode(':', $rest, 2);
            $runId = ctype_digit($parts[0]) ? (int) $parts[0] : null;
            $nodeId = $parts[1] ?? null;

            return new self(self::KIND_TASK_RUN, $requestedBy, runId: $runId, nodeId: $nodeId);
        }
        if (str_starts_with($requestedBy, 'hub:')) {
            return new self(self::KIND_HUB, $requestedBy);
        }
        if (str_starts_with($requestedBy, 'agent_publish:')) {
            $id = substr($requestedBy, strlen('agent_publish:'));

            return new self(
                self::KIND_AGENT_PUBLISH,
                $requestedBy,
                agentId: ctype_digit($id) ? (int) $id : null,
            );
        }

        return new self('unknown', $requestedBy);
    }

    /**
     * @return array{kind: string, chatId: int|null, messageId: int|null, taskId: int|null, runId: int|null, nodeId: string|null, agentId: int|null, chatRunId: string|null}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'chatId' => $this->chatId,
            'messageId' => $this->messageId,
            'taskId' => $this->taskId,
            'runId' => $this->runId,
            'nodeId' => $this->nodeId,
            'agentId' => $this->agentId,
            'chatRunId' => $this->chatRunId,
        ];
    }

    public function withChatId(?int $chatId): self
    {
        return new self($this->kind, $this->raw, $this->messageId, $this->runId, $this->nodeId, $chatId, $this->taskId, $this->agentId, $this->chatRunId);
    }

    public function withTaskId(?int $taskId): self
    {
        return new self($this->kind, $this->raw, $this->messageId, $this->runId, $this->nodeId, $this->chatId, $taskId, $this->agentId, $this->chatRunId);
    }
}
