<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * The tools a chat run may offer and run, beside the loop's own
 * `update_plan`.
 */
interface ChatRunToolbox
{
    /**
     * The person's own connected tools are declared by name only, behind
     * {@see ConnectedToolCatalog}, until the model opens them.
     *
     * @param list<string> $opened connected tools the model opened in this run
     *
     * @return list<array<string, mixed>> function declarations for this unit
     */
    public function declarations(ChatRunScope $scope, array $opened = []): array;

    /**
     * The arguments a call is sent with: the approval card, the step list and
     * a repeat of the call go by them. They are the model's own, except for a
     * page the person named in a project chat ({@see ChatRunFilesFirst}).
     *
     * @param array{id: string, name: string, args: array<string, mixed>} $call
     *
     * @return array<string, mixed>
     */
    public function sentArgs(ChatRunScope $scope, ChatRunState $state, array $call): array;

    /**
     * Runs one call. A write that needs the owner's approval comes back as
     * {@see ChatToolResult::waitsFor()}, never as run. With $approvalId the
     * owner approved exactly this call already.
     *
     * @param array{id: string, name: string, args: array<string, mixed>} $call
     */
    public function run(ChatRunScope $scope, ChatRunState $state, array $call, ?int $approvalId = null): ChatToolResult;

    /** A call the person did not approve, under the tool's own title where it has one: nothing runs. */
    public function declined(ChatRunScope $scope, string $name, string $text): ChatToolResult;

    /** The approval a lost worker asked for before it could store that the run waits for it, or null. */
    public function asked(ChatRunState $state): ?int;

    /** A call whose worker was lost in it, under the tool's own title where it has one: nothing runs, and its approval is used up. */
    public function lost(ChatRunScope $scope, ChatRunState $state, string $name, ?int $approvalId): ChatToolResult;

    /** Whether the call sends, creates or changes something, so it must not run a second time. */
    public function acts(ChatRunScope $scope, string $name): bool;

    /** A read whose repeat with the same arguments may be answered from the transcript. */
    public function isRead(string $name): bool;
}
