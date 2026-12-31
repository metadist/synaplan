<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Provider\PromptCacheKey;
use App\AI\Tool\TextToolProtocol;
use App\AI\ToolCalling\ToolCallParser;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Message\Chat\ChatModelChoice;
use App\Service\Message\Chat\ChatReply;
use App\Service\Message\Chat\ChatTurn;
use App\Service\Message\Processing\PromptToolFlag;
use App\Service\Message\Processing\TurnWebSearch;
use App\Service\Message\TypedAddresses;
use App\Service\Message\WebSearchTopicPolicy;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Project\Table\TableFileCounts;
use App\Service\Prompt\ChatPromptBlocks;
use App\Service\Prompt\TurnContextBlock;
use App\Service\Run\RunStoreUnavailable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A streamed web chat turn on the loop.
 *
 * The first model call stays in the request, streaming, with the tools
 * declared. An answer without a tool call is the turn's answer, as today,
 * and no run exists. Only when the message needs the web is it none: such a
 * reply often just says that it will search, and hands over like a tool call
 * ({@see ChatLoopCall::$searchDue}). A tool call hands over: the answer's message is written
 * first, then the run opens with the call's answer, and the stream follows
 * the run until it ends, waits for the person, or has followed it long
 * enough, showing the run's text as it is written. The run posts its answer into that message itself, so a closed
 * tab loses nothing.
 */
final readonly class ChatLoopTurn
{
    /** Metadata of a handed-over turn: the message the run posts its answer into. */
    public const REPLY_ID = 'chat_run_reply_id';

    /** Turn option: a worker runs this turn, so nobody follows a run that goes on in the background. The run posts its answer itself. */
    public const UNFOLLOWED = 'chat_run_unfollowed';

    private const SEARCH_TOOL = 'web_search';

    public function __construct(
        private ChatLoopGate $gate,
        private ChatLoopModels $loopModels,
        private ToolCallParser $parser,
        private ChatLoopScopes $scopes,
        private ChatRunToolbox $tools,
        private ChatRunStarter $starter,
        private ChatRunTail $tail,
        private ChatRunDelivery $delivery,
        private EntityManagerInterface $em,
        private ?TableFileCounts $tables = null,
    ) {
    }

    /**
     * The first call of a loop turn, or null when the turn keeps today's path.
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $aiOptions
     * @param array<string, mixed>       $options
     */
    public function prepare(ChatTurn $turn, ChatModelChoice $model, array $messages, array $aiOptions, array $options): ?ChatLoopCall
    {
        $system = $messages[0] ?? null;
        if (!$this->gate->forTurn($turn->message, $options, $turn->classification)
            || null === $model->provider
            || 'system' !== ($system['role'] ?? null) || !\is_string($system['content'] ?? null)) {
            return null;
        }
        $scope = $this->scopes->forTurn($turn->message, $turn->personal->user, $options, $model->model?->getContextWindowTokens());
        if (null === $scope) {
            return null;
        }
        $basePrompt = $this->basePrompt($system['content'], $options);
        $transcript = $this->transcript(\array_slice($messages, 1), $turn, $options);
        $held = $this->gate->holdsBack($scope->user, $model->model, $messages);
        if (null !== $held) {
            // No run that could only stop at once: an answer without tools that says why.
            $messages[0]['content'] = rtrim($system['content'])."\n\n".($scope->shared ? ChatLoopPrompt::LOW_BUDGET_SHARED : ChatLoopPrompt::LOW_BUDGET);

            return new ChatLoopCall($messages, $aiOptions, $basePrompt, $transcript, $scope);
        }

        $messages[0]['content'] = rtrim(ChatLoopPrompt::withFileRule($system['content']))."\n\n".ChatLoopPrompt::rules()."\n\n".ChatLoopPrompt::language($turn->language());
        $aiOptions['tools'] = [...$this->tools->declarations($scope), ChatLoopTools::updatePlan(), ChatRunQuestions::declaration()];
        $aiOptions['tool_choice'] = 'auto';
        $messages = ChatLoopPrompt::withTableRule($messages, $aiOptions['tools']);
        $asText = !$this->loopModels->sendsTools($model->provider, $model->modelName);
        if ($asText) {
            $aiOptions[TextToolProtocol::OPTION] = true;
        }
        $citation = ChatRunCitationNote::for($model->provider, $asText);
        if (ChatRunSearchResults::offersWeb($aiOptions['tools'])) {
            $messages = $citation->onto($messages);
        }
        $asked = self::searchAsked($turn, $options, $scope, $aiOptions['tools']);
        if ($asked) {
            $messages = ChatLoopPrompt::withSearchOrder($messages, $citation->claude);
            if ($citation->claude) {
                $aiOptions[PromptCacheKey::LAST_BLOCK_ONCE] = true;
            }
        }
        // The run sends the whole transcript; a stored provider response would skip it.
        unset($aiOptions['previous_response_id']);

        return new ChatLoopCall($messages, $aiOptions, $basePrompt, $transcript, $scope, self::searchDue($turn, $options, $scope, $aiOptions['tools'], $asked));
    }

    /**
     * The output ceiling the turn's first call was sent with: the smaller of
     * the model's own and the plan's. Every later call of the run keeps it.
     *
     * @param array<string, mixed> $aiOptions
     */
    private static function maxOutput(array $aiOptions): ?int
    {
        $limit = $aiOptions['max_tokens'] ?? null;

        return \is_int($limit) && $limit > 0 ? $limit : null;
    }

    /** @param list<array<string, mixed>> $tools */
    private static function offersSearch(array $tools): bool
    {
        return \in_array(self::SEARCH_TOOL, array_map(static fn (array $tool): mixed => $tool['function']['name'] ?? null, $tools), true);
    }

    /**
     * Whether the person asked for a web search for this message and the
     * turn has the tool for it. In a project chat only what opens the web for
     * its run counts ({@see ChatRunFilesFirst}): the model is never told to
     * make a search that is then held back.
     *
     * @param array<string, mixed>       $options
     * @param list<array<string, mixed>> $tools
     */
    private static function searchAsked(ChatTurn $turn, array $options, ChatRunScope $scope, array $tools): bool
    {
        if (!self::offersSearch($tools)) {
            return false;
        }

        return null === $scope->project
            ? ProjectFilesFirst::asked($options, $turn->classification, $turn->message->getText())
            : ProjectFilesFirst::turnedOn($options, $turn->classification, $turn->message->getText());
    }

    /**
     * Whether the message needs the web: the person asked for a search, or
     * the sorter voted for one. It is the decision a turn off the loop
     * searches by ({@see TurnWebSearch}). There the search runs before the
     * model writes; here the model searches, so its first reply is held to
     * it. In a project chat the files come first: there only the web switch
     * and `/search` count, neither the vote nor a request in words. No run is
     * started for a search that would be held back in it.
     *
     * @param array<string, mixed>       $options
     * @param list<array<string, mixed>> $tools
     * @param bool                       $asked   what {@see searchAsked()} says
     */
    private static function searchDue(ChatTurn $turn, array $options, ChatRunScope $scope, array $tools, bool $asked): bool
    {
        return self::offersSearch($tools)
            && ($asked || !self::readsAProject($options, $scope))
            && WebSearchTopicPolicy::shouldSearch(
                $turn->topic(),
                $asked,
                PromptToolFlag::read($turn->promptMetadata(), 'tool_internet'),
                true === ($turn->classification['web_search'] ?? null),
                $turn->message->getText(),
            );
    }

    /**
     * Whether the vision model looks at this turn's pictures through
     * `analyze_image` (owner, 2026-12-11): on every loop turn, when a vision
     * model is set. The chosen model answers and gets no picture itself.
     *
     * @param array<string, mixed> $options
     */
    public function picturesByTool(ChatTurn $turn, array $options): bool
    {
        return $this->gate->picturesByTool($turn->message, $options, $turn->classification);
    }

    /**
     * The files of a loop turn's message as its first prompt names them, or
     * null when the turn keeps today's path or has no files.
     *
     * @param array<string, mixed> $options
     */
    public function attachedFiles(ChatTurn $turn, ChatModelChoice $model, array $options): ?string
    {
        return $turn->message->hasFiles() && $this->gate->forTurn($turn->message, $options, $turn->classification)
            ? ChatLoopAttachments::block($turn->message, $model->includeImages, $this->tables)
            : null;
    }

    /**
     * Hands a first answer with tool calls, or one that owes the search the
     * message needs, to a new run and follows it.
     *
     * @param bool $remembers whether the turn's answer would queue the memory step; the run runs it once it has answered
     *
     * @return array<string, mixed> the metadata that marks the turn as handed over
     */
    public function handOver(ChatLoopCall $call, ChatTurn $turn, ChatModelChoice $model, ChatReply $reply, callable $streamCallback, ?callable $progressCallback, bool $remembers = false): array
    {
        $message = $turn->message;
        $preamble = \is_string($reply->content) ? $reply->content : '';
        $scope = $call->scope;
        if (!$this->em->getRepository(User::class)->exists((int) $scope->user->getId())) {
            // Deleted while the first call answered. A run would keep what it asked.
            throw new \RuntimeException('The account of this turn is gone');
        }
        // An incognito run writes no row: the tab keeps the answer, the run lives in Redis only.
        $row = null === $scope->chat || $scope->isIncognito() ? null : $this->replyRow($turn, $scope->chat, $preamble);
        try {
            $start = $this->starter->start(new ChatRunRequest(
                (int) $scope->user->getId(),
                (int) $scope->user->getId(),
                $scope->chatId(),
                $message->getId(),
                new ChatRunPrompt($model->provider, $model->modelName, $turn->language(), $call->basePrompt, $call->transcript, $this->gate->rates($model->model), new ChatRunTokenLimits($model->model?->getContextWindowTokens(), self::maxOutput($call->aiOptions), ChatRunThinkingLevel::of($call->aiOptions)), $remembers && !$scope->isAccountFree(), self::incognito($scope, $message), $scope->shared),
                $scope->isIncognito() ? '' : mb_substr($message->getText(), 0, 500),
                self::idempotencyKey($message, $turn, $scope),
                new ChatRunReply($preamble, ChatRunCalls::read($this->parser, $reply->toolCalls), FacadeChatRunModel::micro($reply->metadata['facade_charged_cost'] ?? null), $reply->thought, $reply->thoughtMs, FacadeChatRunModel::tokens($reply->metadata['usage'] ?? null), FacadeChatRunModel::promptTokens($reply->metadata['usage'] ?? null), self::readsAProject($turn->options, $scope)),
                $row?->getId(),
            ));
        } catch (\Throwable $e) {
            if (null !== $row) {
                $this->em->remove($row);
                $this->em->flush();
            }

            throw $e;
        }

        if (null !== $row) {
            // The row names its run from the start, so the card finds it after a reload.
            $row->setMeta(ChatRunDelivery::META, $start->runId);
            $this->em->flush();
        }

        if ([] === $reply->toolCalls) {
            // The run's text starts anew ({@see ChatRunAnswer::seed()}); in this stream it stands below the reply.
            $streamCallback("\n\n");
        }
        // The tail replays the run's log from the start, its `started` event included.
        $state = empty($turn->options[self::UNFOLLOWED])
            ? $this->tail->follow($start->runId, (int) $scope->user->getId(), (string) ($turn->options['track_id'] ?? ''), $streamCallback, $progressCallback)
            : null;
        if (null !== $state && $state->isTerminal()) {
            // Whoever comes first posts it; the stream writes the same rows only after that.
            try {
                $this->delivery->deliverOrAwait($state);
            } catch (RunStoreUnavailable) {
                // Its worker posts it.
            }
            if (null !== $row) {
                // The worker may have posted the answer: read it, so the turn's
                // own end (the chat's title among it) sees the answer too.
                $this->em->refresh($row);
            }
            $rest = ChatRunDelivery::rest($state);
            if ('' !== $rest) {
                $streamCallback($rest);
            }
        }

        if (null === $row) {
            return [ChatRunDelivery::META => $start->runId];
        }

        return [self::REPLY_ID => $row->getId(), ChatRunDelivery::META => $start->runId];
    }

    /**
     * Whether the first call reads a project. Its prompt was filled when the
     * turn was prepared, its tools come from the scope that was read just
     * before the call: the chat, or the person's access, may have left the
     * project between the two, and what the prompt held is in the answer.
     *
     * @param array<string, mixed> $options
     */
    private static function readsAProject(array $options, ChatRunScope $scope): bool
    {
        return null !== $scope->project || ProjectFilesFirst::inProject($options);
    }

    /** An incognito run belongs to the tab's session and keeps the turn's "Use saved memories and knowledge". */
    private static function incognito(ChatRunScope $scope, Message $message): ?ChatRunIncognito
    {
        return null === $scope->incognito ? null : new ChatRunIncognito($scope->incognito, $scope->savedContext, TypedAddresses::vouchedFor($message) ? [$message->getText()] : []);
    }

    /** One run per turn, also when the turn is retried: an incognito message has no ID, so its stream's track names it. */
    private static function idempotencyKey(Message $message, ChatTurn $turn, ChatRunScope $scope): ?string
    {
        if (!$scope->isIncognito()) {
            return 'chat-turn-'.$message->getId();
        }
        $track = $turn->options['track_id'] ?? null;

        return \is_scalar($track) && 1 === preg_match('/^[A-Za-z0-9_-]{1,40}$/D', (string) $track) ? 'chat-incognito-'.$track : null;
    }

    /**
     * The chat's system prompt as every unit starts from it: where the
     * project's instructions stand it keeps only their place, because a unit
     * puts them there as they are then, and only while the chat is still in
     * the project. The overview is not in the system prompt: it leaves the
     * turn context in {@see transcript()}.
     *
     * @param array<string, mixed> $options
     */
    private function basePrompt(string $system, array $options): string
    {
        if (!\is_string($options['rag_group_key'] ?? null)) {
            return $system;
        }
        $instructions = $options['project_instructions'] ?? null;
        if (\is_string($instructions) && '' !== trim($instructions)) {
            $system = str_replace(ChatPromptBlocks::projectInstructions(\is_string($options['project_name'] ?? null) ? $options['project_name'] : '', $instructions), ChatLoopPrompt::INSTRUCTIONS_SLOT, $system);
        }

        return $system;
    }

    /**
     * The thread and the current turn as the run starts from them. In a
     * project chat the sources found in its folder and the project's
     * overview leave the turn context: a unit searches the folder itself
     * and reads the overview as it is then, and only while the chat is
     * still in the project.
     *
     * @param list<array<string, mixed>> $transcript
     * @param array<string, mixed>       $options
     *
     * @return list<array<string, mixed>>
     */
    private function transcript(array $transcript, ChatTurn $turn, array $options): array
    {
        $last = array_key_last($transcript);
        if (!\is_string($options['rag_group_key'] ?? null) || null === $last) {
            return $transcript;
        }
        $overview = $options['project_overview'] ?? null;
        foreach ([$turn->knowledgeSection(), \is_string($overview) ? $overview : ''] as $section) {
            $content = $transcript[$last]['content'] ?? null;
            if (\is_string($content)) {
                $transcript[$last]['content'] = TurnContextBlock::withoutSection($content, $section);
            } elseif (\is_array($content)) {
                foreach ($content as $i => $part) {
                    if (\is_array($part) && 'text' === ($part['type'] ?? null) && \is_string($part['text'] ?? null)) {
                        $content[$i]['text'] = TurnContextBlock::withoutSection($part['text'], $section);
                    }
                }
                $transcript[$last]['content'] = $content;
            }
        }

        return $transcript;
    }

    /** The answer's message, written before the run exists so the run and the stream share one row. */
    private function replyRow(ChatTurn $turn, Chat $chat, string $preamble): Message
    {
        $message = $turn->message;
        $now = time();
        $row = (new Message())
            ->forTurnOf($message)
            ->setChat($chat)
            ->setTrackingId($message->getTrackingId())
            ->setProviderIndex($message->getProviderIndex())
            ->setUnixTimestamp($now)
            ->setDateTime(date('YmdHis', $now))
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic($turn->topic())
            ->setLanguage($turn->language())
            ->setDirection('OUT')
            ->setText($preamble)
            ->setStatus('processing');
        $this->em->persist($row);
        $this->em->flush();
        if (ProjectFilesFirst::turnedOn($turn->options, $turn->classification, $message->getText())) {
            // Every unit of the run reads it from here: in a project chat the web is reached only then.
            // Written once the row has its ID, which the meta row names, and before the run starts.
            $row->setMeta(ChatRunFilesFirst::WEB_ASKED, '1');
            $this->em->flush();
        }

        return $row;
    }
}
