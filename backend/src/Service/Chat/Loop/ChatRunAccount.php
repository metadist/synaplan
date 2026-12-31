<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What a run reads from and keeps in the person's own account beyond its
 * chat: their mail ({@see ChatRunMailSearch}), files of a connected folder
 * ({@see ChatRunFolderFetch}), a text in the knowledge base
 * ({@see ChatRunKnowledge}) and a plan on the board of the chat's project
 * ({@see ChatRunProjectPlan}). The two reads only read; the text goes to the
 * person's own records through the tool gate; the plan is written at once
 * and taken back with one "Undo".
 */
final readonly class ChatRunAccount
{
    public const NAMES = [ChatRunMailSearch::NAME, ChatRunFolderFetch::NAME, ChatRunKnowledge::NAME, ChatRunProjectPlan::NAME];

    /** Calls that change nothing and bring nothing into the chat. */
    public const READS = [ChatRunMailSearch::NAME];

    public function __construct(
        private ChatRunMailSearch $mail,
        private ChatRunFolderFetch $folders,
        private ChatRunKnowledge $knowledge,
        private ChatRunProjectPlan $plan,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        return [
            ...($this->mail->offered($scope) ? [$this->mail->declaration($scope)] : []),
            $this->folders->declaration($scope),
            ...($this->knowledge->offered($scope) ? [$this->knowledge->declaration($scope)] : []),
            ...($this->plan->offered($scope) ? [$this->plan->declaration()] : []),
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
            ChatRunProjectPlan::NAME => $this->plan->run($scope, $state, $call['args']),
            default => $this->knowledge->run($scope, $state, $call['args'], $approvalId),
        };
    }
}
