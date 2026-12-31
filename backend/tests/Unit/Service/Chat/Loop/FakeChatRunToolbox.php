<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunFolderFetch;
use App\Service\Chat\Loop\ChatRunMedia;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunToolbox;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\ConnectedToolCatalog;

/**
 * Web search as a read, `custom:order` as a write that needs approval, and
 * the project's sources only while the chat is in a project.
 */
final class FakeChatRunToolbox implements ChatRunToolbox
{
    public const APPROVAL_ID = 77;

    /** @var list<array{name: string, args: array<string, mixed>, approvalId: ?int}> */
    public array $runs = [];

    /** @var array<string, string> what a tool returns, by name, instead of the default or the echo */
    public array $results = [];

    /** @var list<string> tools that fail every time they run */
    public array $fails = [];

    /** @var array<string, \Closure(ChatRunState, array{id: string, name: string, args: array<string, mixed>}): ChatToolResult> tools played by the test */
    public array $played = [];

    /** A read answers with its arguments, so every new query finds something new. */
    public bool $echo = false;

    /** False for an installation without web search. */
    public bool $searches = true;

    /** @var list<list<string>> the opened tools each declaration was asked with */
    public array $openedSeen = [];

    /** The approval a lost worker had asked for before it died. */
    public ?int $asked = null;

    /** @var (\Closure(array<string, mixed>): array<string, mixed>)|null how a call is sent, when not as the model wrote it */
    public ?\Closure $sends = null;

    public function declarations(ChatRunScope $scope, array $opened = []): array
    {
        $this->openedSeen[] = $opened;
        $names = $this->searches ? ['web_search', 'custom:order'] : ['custom:order'];
        if (null !== $scope->project) {
            $names[] = 'knowledge_search';
        }

        return array_map(static fn (string $name): array => ['type' => 'function', 'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']]], $names);
    }

    public function sentArgs(ChatRunScope $scope, ChatRunState $state, array $call): array
    {
        return null === $this->sends ? $call['args'] : ($this->sends)($call['args']);
    }

    public function run(ChatRunScope $scope, ChatRunState $state, array $call, ?int $approvalId = null): ChatToolResult
    {
        $this->runs[] = ['name' => $call['name'], 'args' => $call['args'], 'approvalId' => $approvalId];
        if (isset($this->played[$call['name']])) {
            return ($this->played[$call['name']])($state, $call);
        }
        if (ConnectedToolCatalog::NAME === $call['name']) {
            $state->opened[] = 'custom_order';

            return ChatToolResult::text('Open now: custom_order.');
        }
        if ('custom:order' === $call['name'] && null === $approvalId) {
            return ChatToolResult::waitsFor(self::APPROVAL_ID);
        }
        if ('knowledge_search' === $call['name'] && null === $scope->project) {
            return ChatToolResult::text('This tool is not available in this chat.');
        }

        if (\in_array($call['name'], $this->fails, true)) {
            return ChatToolResult::failed('The tool failed.');
        }
        if (isset($this->results[$call['name']])) {
            return ChatToolResult::text($this->results[$call['name']]);
        }
        if ($this->echo) {
            return ChatToolResult::text('result of '.$call['name'].' for '.json_encode($call['args']));
        }

        return ChatToolResult::text('result of '.$call['name']);
    }

    public function declined(ChatRunScope $scope, string $name, string $text): ChatToolResult
    {
        return ChatToolResult::declined($text);
    }

    public function asked(ChatRunState $state): ?int
    {
        return $this->asked;
    }

    public function lost(ChatRunScope $scope, ChatRunState $state, string $name, ?int $approvalId): ChatToolResult
    {
        return ChatToolResult::unknown($state->locale);
    }

    public function acts(ChatRunScope $scope, string $name): bool
    {
        return !$this->isRead($name) && !\in_array($name, [ConnectedToolCatalog::NAME, ChatRunMedia::WAIT, ChatRunFolderFetch::NAME], true);
    }

    public function isRead(string $name): bool
    {
        return \in_array($name, ['web_search', 'knowledge_search'], true);
    }
}
