<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What a run can make or send, done by the loop itself on the services the
 * classic chat uses: a document in its chat ({@see ChatRunDocuments}), a
 * changed copy of one ({@see ChatRunDocumentEdits}), a PDF from files of the
 * chat ({@see ChatRunPdfs}), and what it sends out of its chat
 * ({@see ChatRunSends}), pictures, films and speech ({@see ChatRunMedia}),
 * and a script that works on files of the chat ({@see ChatRunCode}).
 * None of them only reads, so none is answered from an earlier result.
 */
final readonly class ChatRunActions
{
    private const MAX_HOPS = 20;

    public const NAMES = [ChatRunDocuments::NAME, ChatRunDocumentEdits::NAME, ChatRunPdfs::EXPORT, ChatRunPdfs::COMBINE, ...ChatRunSends::NAMES, ...ChatRunMedia::NAMES, ChatRunCode::NAME];

    public function __construct(
        private ChatRunDocuments $documents,
        private ChatRunSends $sends,
        private ChatRunDocumentEdits $edits,
        private ChatRunPdfs $pdfs,
        private ChatRunMedia $media,
        private ChatRunCode $code,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        return [
            $this->documents->declaration(),
            ...($this->edits->offered($scope) ? [$this->edits->declaration()] : []),
            ...$this->pdfs->declarations(),
            ...$this->sends->declarations($scope),
            ...$this->media->declarations($scope),
            ...($this->code->offered($scope) ? [$this->code->declaration()] : []),
        ];
    }

    public function handles(string $name): bool
    {
        return \in_array($name, self::NAMES, true);
    }

    /** @param array{id: string, name: string, args: array<string, mixed>} $call */
    public function run(ChatRunScope $scope, ChatRunState $state, array $call, ?int $approvalId = null): ChatToolResult
    {
        if (ChatRunDocuments::NAME === $call['name']) {
            return $this->documents->run($scope, $state, $call['args']);
        }
        if (\in_array($call['name'], ChatRunMedia::NAMES, true)) {
            return $this->media->run($scope, $state, $call['name'], $call['args']);
        }
        [$args, $notes] = self::onTheChangedCopy($state, $call['args']);
        $result = match ($call['name']) {
            ChatRunDocumentEdits::NAME => $this->edits->run($scope, $state, $args),
            ChatRunPdfs::EXPORT, ChatRunPdfs::COMBINE => $this->pdfs->run($scope, $state, $call['name'], $args),
            ChatRunCode::NAME => $this->code->run($scope, $state, $args, $approvalId),
            default => $this->sends->run($scope, $state, $call['name'], $args, $approvalId),
        };

        return [] === $notes || $result->waits() ? $result : $result->noting(implode("\n", $notes));
    }

    /**
     * A model that changes a file and uses it again in the same reply names
     * the file as it was: it cannot know the copy's ID yet. Such a call works
     * on the changed copy, and its result says so. In a later reply the model
     * knew the copy, so the call runs as written and the result only names it.
     *
     * @param array<string, mixed> $args
     *
     * @return array{array<string, mixed>, list<string>}
     */
    private static function onTheChangedCopy(ChatRunState $state, array $args): array
    {
        $notes = [];
        $latest = static function (mixed $raw) use ($state, &$notes): mixed {
            $id = is_numeric($raw) ? (int) $raw : 0;
            $copy = $id;
            $sameReply = true;
            // An edited copy can be edited again: the last one counts.
            for ($hops = 0; isset($state->changed[$copy]) && $hops < self::MAX_HOPS; ++$hops) {
                $sameReply = $sameReply && $state->changed[$copy]['step'] === $state->steps;
                $copy = $state->changed[$copy]['to'];
            }
            if ($copy === $id) {
                return $raw;
            }
            if ($sameReply) {
                $notes[$id] = sprintf('Note: you changed file_id %d in this same reply, so this call used the changed copy, file_id %d. For the file as it was, call again in your next reply.', $id, $copy);

                return $copy;
            }
            $notes[$id] = sprintf('Note: file_id %d is the file before your change in this answer; the changed copy is file_id %d. If the person wants the changed copy, call the tool again with file_id %d.', $id, $copy, $copy);

            return $raw;
        };
        if (\array_key_exists('file_id', $args)) {
            $args['file_id'] = $latest($args['file_id']);
        }
        if (\is_array($args['file_ids'] ?? null)) {
            $args['file_ids'] = array_values(array_unique(array_map($latest, $args['file_ids']), \SORT_REGULAR));
        }

        return [$args, array_values($notes)];
    }
}
