<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What a run can make or send, done by the loop itself on the services the
 * classic chat uses: a document in its chat ({@see ChatRunDocuments}) and a
 * file into a connected folder ({@see ChatRunFolders}). None of them only
 * reads, so none is answered from an earlier result.
 */
final readonly class ChatRunActions
{
    public const NAMES = [ChatRunDocuments::NAME, ChatRunFolders::NAME];

    public function __construct(
        private ChatRunDocuments $documents,
        private ChatRunFolders $folders,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        return [$this->documents->declaration(), $this->folders->declaration($scope)];
    }

    public function handles(string $name): bool
    {
        return \in_array($name, self::NAMES, true);
    }

    /** @param array{id: string, name: string, args: array<string, mixed>} $call */
    public function run(ChatRunScope $scope, ChatRunState $state, array $call, ?int $approvalId = null): ChatToolResult
    {
        return ChatRunDocuments::NAME === $call['name']
            ? $this->documents->run($state, $call['args'])
            : $this->folders->run($scope, $state, $call['args'], $approvalId);
    }
}
