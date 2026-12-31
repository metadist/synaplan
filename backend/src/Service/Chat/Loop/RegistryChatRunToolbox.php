<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Tool\Execution\GateRequest;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;

/**
 * The tools of a chat run.
 *
 * From the registry: web search, reading a page, and the person's own HTTP
 * and MCP tools, each through {@see ToolInvoker}, so the approval policy
 * applies as everywhere else. A page is read by its address only while the
 * person may fetch web pages (`MULTITASK.URL_FETCH_ENABLED`). In a project
 * chat a search and a page leave the server only when the person turned the
 * web on or wrote the address ({@see ChatRunFilesFirst}), before the policy is asked. Which MCP
 * tools there are, the read and act switches decide at their source
 * ({@see \App\Service\Tool\Source\McpClientToolSource}). A web result takes the room the run's model
 * and budget allow ({@see ChatRunWebPages}). The person's own tools are declared by name
 * only until the model opens them ({@see ConnectedToolCatalog}). Tools that read their folder or file from the
 * HTTP request, document tools and server-side code are not offered: a run
 * has no request. Knowledge is searched by the loop itself: in a project
 * chat the folder resolved for this unit, in any other chat of a person
 * their own library without their project folders (in an incognito chat only
 * while "Use saved memories and knowledge" is on).
 * Earlier messages and the chat's files are looked up by the loop as well
 * ({@see ChatRunLookups}), and it makes and delivers files itself
 * ({@see ChatRunActions}). What it reads from and keeps in the person's
 * account beyond the chat is in {@see ChatRunAccount}.
 */
final readonly class RegistryChatRunToolbox implements ChatRunToolbox
{
    public const NOT_AVAILABLE = 'This tool is not available in this chat.';
    public const SOURCES_DESCRIPTION = 'Search the sources of this chat\'s project. Returns the file name, file id, chunk id, score and text.';
    public const LIBRARY_DESCRIPTION = 'Search the person\'s own library: files they uploaded and texts they added to their knowledge, and folders shared with them; not their project folders. Use it when they ask about their documents, notes or knowledge. Returns the file name, file id, chunk id, score and text.';

    private const BUILTINS = [WebSearchTool::NAME, WebFetchTool::NAME];
    private const MAX_NAME_LENGTH = 64;
    /** The loop answers these itself; a registry tool of the same name would be declared twice. */
    private const RESERVED = [KnowledgeSearchTool::NAME, ConnectedToolCatalog::NAME, ChatLoopTools::UPDATE_PLAN, ChatRunQuestions::NAME, ...ChatRunLookups::NAMES, ...ChatRunActions::NAMES, ...ChatRunAccount::NAMES];
    private const READS = [WebSearchTool::NAME, WebFetchTool::NAME, KnowledgeSearchTool::NAME, ConnectedToolCatalog::NAME, ...ChatRunLookups::NAMES, ...ChatRunAccount::READS];

    public function __construct(
        private ToolRegistry $registry,
        private ToolsConfig $toolsConfig,
        private ToolInvoker $invoker,
        private KnowledgeSearchTool $knowledge,
        private ChatRunWebPages $web,
        private ChatRunApprovals $approvals,
        private ChatRunLookups $lookups,
        private ChatRunActions $actions,
        private ChatRunAccount $account,
        private MultitaskRoutingConfig $routing,
    ) {
    }

    public function declarations(ChatRunScope $scope, array $opened = []): array
    {
        $out = [];
        $connected = false;
        foreach ($this->offered($scope) as $wire => $descriptor) {
            if (ToolSource::Builtin !== $descriptor->source) {
                $connected = true;
                if (!\in_array($wire, $opened, true)) {
                    continue;
                }
            }
            $out[] = self::fn($wire, $descriptor->description, $descriptor->inputSchema);
        }
        if ($connected) {
            $out[] = ConnectedToolCatalog::declaration();
        }
        if ($this->searchesKnowledge($scope)) {
            $declaration = $this->knowledge->declaration();
            $description = null !== $scope->project ? self::SOURCES_DESCRIPTION : self::LIBRARY_DESCRIPTION;
            $out[] = self::fn(KnowledgeSearchTool::NAME, $description, $declaration['input_schema']);
        }

        return ChatRunIncognitoTools::filter($scope, [...$out, ...$this->lookups->declarations($scope), ...$this->actions->declarations($scope), ...$this->account->declarations($scope)]);
    }

    public function sentArgs(ChatRunScope $scope, ChatRunState $state, array $call): array
    {
        $page = WebFetchTool::NAME === $call['name'] && ToolSource::Builtin === $this->find($scope, $call['name'])?->source;

        return $page ? $this->web->asWritten($scope, $state, $call['args']) : $call['args'];
    }

    public function run(ChatRunScope $scope, ChatRunState $state, array $call, ?int $approvalId = null): ChatToolResult
    {
        if (!ChatRunIncognitoTools::allows($scope, $call['name'])) {
            return ChatToolResult::failed(self::NOT_AVAILABLE);
        }
        if (KnowledgeSearchTool::NAME === $call['name']) {
            return $this->sources($scope, $call['args']);
        }
        if ($this->lookups->handles($call['name'])) {
            return $this->lookups->run($scope, $state, $call);
        }
        if ($this->actions->handles($call['name'])) {
            return self::afterApproval($this->actions->run($scope, $state, $call, $approvalId), $state, $approvalId);
        }
        if ($this->account->handles($call['name'])) {
            return self::afterApproval($this->account->run($scope, $state, $call, $approvalId), $state, $approvalId);
        }
        if (ConnectedToolCatalog::NAME === $call['name']) {
            $connected = array_filter($this->offered($scope), static fn (ToolDescriptor $d): bool => ToolSource::Builtin !== $d->source);

            return ChatToolResult::text(ConnectedToolCatalog::run($connected, $state, $call['args']));
        }
        $descriptor = $this->find($scope, $call['name']);
        if (null === $descriptor) {
            if (null !== $approvalId) {
                // The tool is gone since the person approved it (switched off or
                // removed): the card says it did not run.
                $this->approvals->executed($approvalId, false);
            }

            return self::afterApproval(ChatToolResult::failed(self::NOT_AVAILABLE), $state, $approvalId);
        }
        $args = $call['args'];
        if (null !== $approvalId) {
            $approved = $this->approvals->approvedArgs($approvalId, $state, $descriptor->name);
            if (null === $approved) {
                return $this->approvals->notRun($approvalId, $state, $descriptor->name)->named($descriptor->title, $descriptor->source->value);
            }
            $args = $approved;
        }
        $requestedBy = ChatRunApprovals::requestedBy($state->runId);
        $web = ToolSource::Builtin === $descriptor->source && \in_array($descriptor->name, self::BUILTINS, true);
        $held = $web ? $this->web->heldBack($scope, $state, $descriptor->name, $args) : null;
        if (null !== $held) {
            // Before the policy is asked: no card for a call that does not run. An approved one says it did not run.
            if (null !== $approvalId) {
                $this->approvals->executed($approvalId, false);
            }

            return self::afterApproval($held, $state, $approvalId)->named($descriptor->title, $descriptor->source->value);
        }
        $pages = $this->web->forCall($scope, $state, $web);
        $outcome = $this->invoker->invoke($descriptor, new ToolInvocation(
            $descriptor->name,
            $args,
            new ToolCaller($state->userId, ToolChannel::CHAT, requestId: $requestedBy, approvalId: $approvalId),
            recordUsage: true,
            decision: new GateRequest($scope->user, PolicyContext::Interactive, $requestedBy, assistantKey: ChatRunApprovals::ASSISTANT_KEY, alreadyApproved: null !== $approvalId),
            user: $scope->user,
            pages: $pages,
        ));
        if (null !== $approvalId) {
            $this->approvals->executed($approvalId, ToolOutcomeKind::Done === $outcome->kind);
        }
        if (ToolOutcomeKind::NeedsApproval === $outcome->kind && null !== $outcome->approvalId && null === $approvalId) {
            return ChatToolResult::waitsFor($outcome->approvalId);
        }

        $text = '' !== $outcome->resultText ? $outcome->resultText : 'The tool returned nothing.';
        $result = ToolOutcomeKind::Done === $outcome->kind ? ChatToolResult::text($text) : ChatToolResult::failed($text);
        if ($web) {
            // Sized for its room by the tool; the step keeps it whole up to there.
            $result = $result->within($pages->textChars());
        }

        return $result->named($descriptor->title, $descriptor->source->value);
    }

    /**
     * An approved action that was refused before it ran, for example because
     * the file is gone: that text tells the model what to do instead.
     */
    private static function afterApproval(ChatToolResult $result, ChatRunState $state, ?int $approvalId): ChatToolResult
    {
        return null !== $approvalId && $result->failed && null === $result->shown
            ? $result->shownAs(ChatRunStepText::Failed->in($state->locale))
            : $result;
    }

    public function declined(ChatRunScope $scope, string $name, string $text): ChatToolResult
    {
        return $this->titled($scope, $name, ChatToolResult::declined($text));
    }

    public function asked(ChatRunState $state): ?int
    {
        return $this->approvals->asked($state);
    }

    public function lost(ChatRunScope $scope, ChatRunState $state, string $name, ?int $approvalId): ChatToolResult
    {
        if (null !== $approvalId) {
            $this->approvals->executed($approvalId, false);
        }

        return $this->titled($scope, $name, ChatToolResult::unknown($state->locale));
    }

    public function acts(ChatRunScope $scope, string $name): bool
    {
        // Reading a connected folder again changes nothing, though what it fetches comes into the chat.
        if ($this->isRead($name) || \in_array($name, [ChatRunMedia::WAIT, ChatRunFolderFetch::NAME], true)) {
            return false;
        }
        if ($this->actions->handles($name) || $this->account->handles($name)) {
            return true;
        }

        // A server that is silent now may list the tool again when the call runs.
        return SideEffect::Read !== $this->find($scope, $name)?->sideEffect;
    }

    public function isRead(string $name): bool
    {
        return \in_array($name, self::READS, true);
    }

    /**
     * @param array<string, mixed> $args
     */
    private function sources(ChatRunScope $scope, array $args): ChatToolResult
    {
        if (!$this->searchesKnowledge($scope)) {
            return ChatToolResult::text(self::NOT_AVAILABLE);
        }
        $folder = $scope->folder();
        $result = match (true) {
            null === $folder => $this->knowledge->executeInLibrary($args, $scope->user),
            $scope->shared || null !== $folder->files => $this->knowledge->executeInFolderOf($args, $scope->user, $folder),
            default => $this->knowledge->executeInFolder($args, $scope->user, $folder->groupKey),
        };

        return ChatToolResult::text($result['text']);
    }

    /**
     * A project chat searches its project's folder. Any other chat of a
     * person searches their own library, as the chat does by itself when
     * asked about it; an incognito chat too while "Use saved memories and
     * knowledge" is on. A guest has no library to search, and where several
     * people write nobody's library is searched.
     */
    private function searchesKnowledge(ChatRunScope $scope): bool
    {
        return null !== $scope->project || $scope->readsSaved();
    }

    private function titled(ChatRunScope $scope, string $name, ChatToolResult $result): ChatToolResult
    {
        $descriptor = $this->find($scope, $name);

        return null === $descriptor ? $result : $result->named($descriptor->title, $descriptor->source->value);
    }

    private function find(ChatRunScope $scope, string $name): ?ToolDescriptor
    {
        return $this->offered($scope)[$name] ?? null;
    }

    /**
     * The offered tools by the name the model calls them. A provider takes
     * only letters, digits, `_` and `-`, so `custom:order` becomes
     * `custom_order`; the first tool keeps a name two would share.
     *
     * @return array<string, ToolDescriptor>
     */
    private function offered(ChatRunScope $scope): array
    {
        $userId = (int) $scope->user->getId();
        if (!$this->toolsConfig->isRegistryEnabled($userId)) {
            return [];
        }
        $readsPages = $this->routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_URL_FETCH_ENABLED, $userId, true);
        $out = [];
        foreach ($this->registry->forUser($userId) as $descriptor) {
            $wire = self::wire($descriptor->callName());
            if ($scope->isAccountFree() && ToolSource::Builtin !== $descriptor->source) {
                continue;
            }
            if (!$readsPages && ToolSource::Builtin === $descriptor->source && WebFetchTool::NAME === $descriptor->name) {
                continue;
            }
            if (self::allowed($descriptor) && !\in_array($wire, self::RESERVED, true) && !isset($out[$wire])) {
                $out[$wire] = $descriptor;
            }
        }

        return $out;
    }

    private static function wire(string $name): string
    {
        return substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $name), 0, self::MAX_NAME_LENGTH);
    }

    private static function allowed(ToolDescriptor $descriptor): bool
    {
        if (false === ($descriptor->meta['available'] ?? true)) {
            return false;
        }

        return match ($descriptor->source) {
            ToolSource::Builtin => \in_array($descriptor->name, self::BUILTINS, true),
            ToolSource::Custom, ToolSource::Mcp => true,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private static function fn(string $name, string $description, array $parameters): array
    {
        return [
            'type' => 'function',
            'function' => ['name' => $name, 'description' => $description, 'parameters' => $parameters],
        ];
    }
}
