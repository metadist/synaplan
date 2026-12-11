<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What a run can make or send, done by the loop itself on the services the
 * classic chat uses: a document in its chat ({@see ChatRunDocuments}), a
 * changed copy of one ({@see ChatRunDocumentEdits}), a PDF from files of the
 * chat ({@see ChatRunPdfs}) and a file into a connected folder
 * ({@see ChatRunFolders}). None of them only reads, so none is answered from
 * an earlier result.
 */
final readonly class ChatRunActions
{
    public const NAMES = [ChatRunDocuments::NAME, ChatRunFolders::NAME, ChatRunDocumentEdits::NAME, ChatRunPdfs::EXPORT, ChatRunPdfs::COMBINE];

    public function __construct(
        private ChatRunDocuments $documents,
        private ChatRunFolders $folders,
        private ChatRunDocumentEdits $edits,
        private ChatRunPdfs $pdfs,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        return [
            $this->documents->declaration(),
            ...($this->edits->offered($scope) ? [$this->edits->declaration()] : []),
            ...$this->pdfs->declarations(),
            $this->folders->declaration($scope),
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
            ChatRunDocuments::NAME => $this->documents->run($state, $call['args']),
            ChatRunDocumentEdits::NAME => $this->edits->run($scope, $state, $call['args']),
            ChatRunPdfs::EXPORT, ChatRunPdfs::COMBINE => $this->pdfs->run($scope, $state, $call['name'], $call['args']),
            default => $this->folders->run($scope, $state, $call['args'], $approvalId),
        };
    }
}
