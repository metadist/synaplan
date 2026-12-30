<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Tool\Execution\GateRequest;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\ToolRegistry;

/**
 * A run adds a text to the person's knowledge base when they ask for it
 * (`file_ingest`). It is the registry's own tool and runs through
 * {@see ToolInvoker}, so the gate, the limits and the tool log apply as on
 * Synaplan's MCP server: a person who set it to ask first gets the approval
 * card. A text added in a project chat becomes a source of that project.
 *
 * A run saves no memory itself: the person's memory is kept by the step
 * after the answer, which also keeps it closed in a project chat.
 */
final readonly class ChatRunKnowledge
{
    public const NAME = 'add_to_knowledge';

    public const NOT_AVAILABLE = 'This is not available for this account. Nothing was added.';
    public const NO_CONTENT = 'Pass the text to add in "content". Nothing was added.';

    private const REGISTRY_TOOL = 'file_ingest';
    private const MAX_NAME_CHARS = 120;

    public function __construct(
        private ToolRegistry $registry,
        private ToolInvoker $invoker,
        private ChatRunApprovals $approvals,
    ) {
    }

    /** A run adds to the person's own knowledge or their own project, never to the project of somebody else. */
    public function offered(ChatRunScope $scope): bool
    {
        return false !== $scope->project?->isOwnOf((int) $scope->user->getId());
    }

    /** @return array<string, mixed> */
    public function declaration(ChatRunScope $scope): array
    {
        $where = null === $scope->project ? 'the person\'s knowledge base' : 'the sources of this chat\'s project';

        return ChatLoopTools::fn(self::NAME, 'Add a text to '.$where.' so later answers can find it with a search. '
            .'Use it only when the person asks to keep a text there. Pass the full text; it is stored as written.', [
                'name' => ['type' => 'string', 'description' => 'A short title for the text.'],
                'content' => ['type' => 'string', 'description' => 'The full text to add.'],
            ], ['name', 'content']);
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, array $args, ?int $approvalId = null): ChatToolResult
    {
        if (!$this->offered($scope)) {
            return ChatToolResult::failed(self::NOT_AVAILABLE);
        }
        $content = \is_string($args['content'] ?? null) ? $args['content'] : '';
        if ('' === trim($content)) {
            return ChatToolResult::failed(self::NO_CONTENT);
        }
        $send = [
            'name' => mb_substr(\is_string($args['name'] ?? null) ? trim($args['name']) : '', 0, self::MAX_NAME_CHARS),
            'content' => $content,
            // The model never names the folder: a project chat adds to its own project, any other chat to no folder.
            'group_key' => $scope->project?->groupKey,
        ];

        $userId = (int) $scope->user->getId();
        $descriptor = $userId > 0 ? $this->registry->get($userId, self::REGISTRY_TOOL) : null;
        if (null === $descriptor) {
            return ChatToolResult::failed(self::NOT_AVAILABLE);
        }
        if (null !== $approvalId) {
            $approved = $this->approvals->approvedArgs($approvalId, $state, $descriptor->name);
            if (null === $approved) {
                return $this->approvals->notRun($approvalId, $state, $descriptor->name);
            }
            $send = $approved;
        }
        $requestedBy = ChatRunApprovals::requestedBy($state->runId);
        $outcome = $this->invoker->invoke($descriptor, new ToolInvocation(
            $descriptor->name,
            $send,
            new ToolCaller($state->userId, ToolChannel::CHAT, requestId: $requestedBy, approvalId: $approvalId),
            recordUsage: true,
            decision: new GateRequest($scope->user, PolicyContext::Interactive, $requestedBy, assistantKey: ChatRunApprovals::ASSISTANT_KEY, alreadyApproved: null !== $approvalId),
            user: $scope->user,
        ));
        if (null !== $approvalId) {
            $this->approvals->executed($approvalId, ToolOutcomeKind::Done === $outcome->kind);
        }
        if (ToolOutcomeKind::NeedsApproval === $outcome->kind && null !== $outcome->approvalId && null === $approvalId) {
            return ChatToolResult::waitsFor($outcome->approvalId);
        }
        $text = '' !== $outcome->resultText ? $outcome->resultText : self::NOT_AVAILABLE;
        $result = ToolOutcomeKind::Done === $outcome->kind
            ? ChatToolResult::text($text)->shownAs(ChatRunStepText::Done->in($state->locale))
            : ChatToolResult::failed($text.' Tell the person it did not work; do not say it was added.')
                ->shownAs('' !== $outcome->resultText ? $outcome->resultText : ChatRunStepText::Failed->in($state->locale));

        return $result->named('Add to the knowledge base', 'skill');
    }
}
