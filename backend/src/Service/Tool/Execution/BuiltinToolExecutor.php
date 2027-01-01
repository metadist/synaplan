<?php

declare(strict_types=1);

namespace App\Service\Tool\Execution;

use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\NativeToolRegistry;
use App\AI\Messages\Tools\WebFetchBudget;
use App\AI\Messages\Tools\WebSearchTool;
use App\Entity\User;
use App\Service\Office\Assistant\EditorKnowledge;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;

/**
 * Synaplan's built-in gateway tools: web search, page fetch, and image
 * analysis. File work stays on {@see \App\AI\Messages\Tools\CodeExecutionTool}
 * because that path already runs through the file-work runner.
 *
 * A web result (a search, a page) is sized for the room its page budget
 * names ({@see WebFetchBudget::textChars()}) and carries that room, so the
 * invoker does not cut it again. Every other result keeps the standard clamp.
 */
final readonly class BuiltinToolExecutor implements ToolExecutorInterface
{
    /** The usage sources of the results that are sized by the page budget. */
    private const WEB_SOURCES = ['WEB_SEARCH', 'WEB_FETCH'];

    public function __construct(
        private ?NativeToolRegistry $native = null,
        private ?AnalyzeImageTool $image = null,
        private ?WebSearchTool $webSearch = null,
        private ?EditorKnowledge $editorKnowledge = null,
    ) {
    }

    public function supports(ToolDescriptor $tool): bool
    {
        return ToolSource::Builtin === $tool->source;
    }

    public function execute(ToolDescriptor $tool, ToolInvocation $invocation): ToolExecution
    {
        $user = $invocation->user;
        if (!$user instanceof User) {
            return $this->unknown($tool->name);
        }
        if (ToolChannel::OPENAI === $invocation->caller->channel) {
            return match ($tool->name) {
                WebSearchTool::NAME => $this->webSearch($invocation, $user),
                KnowledgeSearchTool::NAME => $this->editorKnowledge($invocation, $user),
                default => $this->unknown($tool->name),
            };
        }

        $native = $this->native?->tryExecute(
            $tool->name,
            $invocation->arguments,
            $user,
            $invocation->pages ?? new WebFetchBudget(0),
            $invocation->assistant,
        );
        if (null !== $native) {
            return $this->fromNative($native, $invocation);
        }
        if (AnalyzeImageTool::NAME === $tool->name && null !== $this->image) {
            $result = $this->image->execute($invocation->arguments, $user->getId(), $user->getLocale());

            return new ToolExecution($result['text'], $result['isError'], 'builtin', 'read', details: [
                'usageSource' => 'VISION',
                'usageInput' => $result['summary'],
            ]);
        }

        return $this->unknown($tool->name);
    }

    private function editorKnowledge(ToolInvocation $invocation, User $user): ToolExecution
    {
        if (null === $this->editorKnowledge) {
            return $this->unknown(KnowledgeSearchTool::NAME);
        }

        return $this->fromNative($this->editorKnowledge->search($invocation->arguments, $user) + ['source' => 'KNOWLEDGE_SEARCH'], $invocation);
    }

    private function webSearch(ToolInvocation $invocation, User $user): ToolExecution
    {
        if (null !== $this->native) {
            $native = $this->native->tryExecute(
                WebSearchTool::NAME,
                $invocation->arguments,
                $user,
                $invocation->pages ?? new WebFetchBudget(0),
                $invocation->assistant,
            );
            if (null !== $native) {
                return $this->fromNative($native, $invocation);
            }
        }
        if (null === $this->webSearch) {
            return $this->unknown(WebSearchTool::NAME);
        }
        $result = $this->webSearch->execute($invocation->arguments, $invocation->pages);

        return new ToolExecution($result['text'], $result['isError'], 'builtin', 'read', details: [
            'usageSource' => 'WEB_SEARCH',
            'usageInput' => $result['query'],
        ], roomChars: self::webRoom($invocation));
    }

    /**
     * @param array{text: string, isError: bool, summary: string, source: string} $native
     */
    private function fromNative(array $native, ToolInvocation $invocation): ToolExecution
    {
        $web = \in_array($native['source'], self::WEB_SOURCES, true);

        return new ToolExecution($native['text'], $native['isError'], 'builtin', 'read', details: [
            'usageSource' => $native['source'],
            'usageInput' => $native['summary'],
        ], roomChars: $web ? self::webRoom($invocation) : ToolLimits::RESULT_CHARS);
    }

    /** The room of a web result: what the call's page budget allows, the standard room without one. */
    private static function webRoom(ToolInvocation $invocation): int
    {
        return $invocation->pages?->textChars() ?? ToolLimits::RESULT_CHARS;
    }

    private function unknown(string $name): ToolExecution
    {
        return new ToolExecution(sprintf('Unknown Synaplan tool `%s`.', $name), true, 'builtin', 'read');
    }
}
