<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What a run reads from and keeps in the person's own account beyond its
 * chat: their mail ({@see ChatRunMailSearch}), files of a connected folder
 * ({@see ChatRunFolderFetch}) and a text in the knowledge base
 * ({@see ChatRunKnowledge}). The two reads only read; the text goes to the
 * person's own records through the tool gate.
 */
final readonly class ChatRunAccount
{
    public const NAMES = [ChatRunMailSearch::NAME, ChatRunFolderFetch::NAME, ChatRunKnowledge::NAME];

    /** Calls that change nothing and bring nothing into the chat. */
    public const READS = [ChatRunMailSearch::NAME];

    public function __construct(
        private ChatRunMailSearch $mail,
        private ChatRunFolderFetch $folders,
        private ChatRunKnowledge $knowledge,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        return [
            ...($this->mail->offered($scope) ? [$this->mail->declaration($scope)] : []),
            $this->folders->declaration($scope),
            $this->knowledge->declaration($scope),
        ];
    }

    public function handles(string $name): bool
    {
        return \in_array($name, self::NAMES, true);
    }

    /** @param array{id: string, name: string, args: array<string, mixed>} $call */
    public function run(ChatRunScope $scope, ChatRunState $state, array $call, ?int $approvalId = null): ChatToolResult
    {
        return match ($call['name']) {
            ChatRunMailSearch::NAME => $this->mail->run($scope, $call['args']),
            ChatRunFolderFetch::NAME => $this->folders->run($scope, $state, $call['args']),
            default => $this->knowledge->run($scope, $state, $call['args'], $approvalId),
        };
    }
}
