<?php

declare(strict_types=1);

namespace App\Service\Message\Chat;

use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Document\ChatDocumentOutput;
use App\Service\Memory\PendingMemoryExtraction;
use App\Service\Project\ProjectMemoryWall;
use App\Service\Project\ProjectTurnContext;
use App\Service\Prompt\ChatPromptBlocks;
use App\Service\Prompt\ChatSystemPromptBuilder;
use App\Service\Prompt\LanguageDirectiveBuilder;
use App\Service\Prompt\TurnContextBlock;
use App\Service\Runtime\RuntimeProfile;
use Psr\Log\LoggerInterface;

/**
 * Puts the prompt of a chat turn together, in two parts.
 *
 * The system prompt holds what stays put for the whole conversation: the
 * assistant or topic prompt with its platform hints, the project's
 * instructions, how the person's memory changes, the rolling conversation
 * summary, the language, the mode rules and the person's country. It is byte-identical from turn to turn,
 * so a provider cache keeps it and the thread behind it.
 *
 * The turn context holds what the system looked up for this one message:
 * the clock, the knowledge base, memories, feedback, digests, plugin and
 * widget API data, fetched pages, the conversation's files, the note on an
 * unread connected folder, a quoted excerpt and web results. It is marked
 * as data and goes at the start of the current user turn
 * ({@see TurnContextBlock}).
 *
 * The channels differ on purpose. Only the web chat carries live widget API
 * data and the continuation and voice-mode rules; only a question from the
 * live voice carries the spoken-answer rule.
 */
final readonly class ChatSystemPromptAssembler
{
    private const DEFAULT_PROMPT = 'You are the Synaplan.com AI assistant. Please answer in the language of the user.';

    private const LIVE_VOICE_REPLY_RULE = "\n\nThis answer is spoken aloud in a live voice conversation. "
        .'Answer in at most three short spoken sentences. No markdown, lists, tables, links, or emoji. '
        .'Reply in the language of the question.';

    /**
     * The request of a continuation says how to go on
     * ({@see \App\Service\Chat\Stream\StreamTurnPreparer}); this keeps the
     * rest of the prompt from being read as a reason to answer differently.
     */
    private const CONTINUATION_RULE = "\n\n**CONTINUATION: Your previous response was cut off at the output limit, possibly in the middle of a sentence or a word. The message you are answering asks for the rest of it. Write that rest exactly as the message says, in the same language, style and format as the response so far. Do NOT summarize, do NOT start over, and do NOT mention that you are continuing.**";

    private const VOICE_MODE_RULE = "\n\n**VOICE MODE: Your response will be spoken aloud as audio. Keep your answer concise and conversational — maximum 4-5 sentences. Avoid markdown formatting, code blocks, bullet lists, and tables. Write in natural, flowing prose suitable for speech.**";

    public function __construct(
        private ChatSystemPromptBuilder $sections,
        private ChatDocumentOutput $documents,
        private ChatMessageAssembler $messages,
        private LoggerInterface $logger,
        private PendingMemoryExtraction $memoryJob,
    ) {
    }

    /**
     * Email, webhook, MCP and the other channels without a token stream.
     *
     * @param array<string, mixed> $options the turn options
     */
    public function forBufferedTurn(ChatTurn $turn, ChatModelChoice $model, array $options, ?callable $progressCallback): ChatSystemPrompt
    {
        $options = ProjectTurnContext::fitted($options, $model->model?->getContextWindowTokens());
        ['prompt' => $prompt, 'docs' => $docs] = $this->opening($turn, $model, $options, $progressCallback);
        $languageDirective = self::languageDirective($turn->language());
        $prompt .= $languageDirective.$this->situation($turn, $options);
        if ($turn->isLiveVoice()) {
            $prompt .= self::LIVE_VOICE_REPLY_RULE;
        }

        $sections = $this->lookedUp($turn, $options);
        $sections[] = $this->pluginContext($turn, $options, ['channel' => $turn->classification['source'] ?? null]);
        $sections[] = $this->linkedPages($turn);
        $sections[] = $this->sections->conversationFileContext($turn->message, $turn->thread);
        $sections[] = $this->sections->connectedFolderReadHonesty($turn->message, $turn->thread);
        [$quote, $options] = $this->quote($options);
        $sections[] = $quote;
        $sections[] = $this->webSearch($turn->knowledge->webResults, $languageDirective, $turn->language());

        return $this->finish($prompt, $model, $docs, $options, $sections);
    }

    /**
     * The streamed web chat and the chat widget.
     *
     * @param array<string, mixed> $options the turn options
     */
    public function forStreamedTurn(ChatTurn $turn, ChatModelChoice $model, array $options, ?callable $progressCallback): ChatSystemPrompt
    {
        $options = ProjectTurnContext::fitted($options, $model->model?->getContextWindowTokens());
        ['prompt' => $prompt, 'docs' => $docs] = $this->opening($turn, $model, $options, $progressCallback);
        $languageDirective = self::languageDirective($turn->language());
        $prompt .= $languageDirective;
        if (!empty($options['is_continuation'])) {
            $prompt .= self::CONTINUATION_RULE;
        }
        // Spoken answers stay brief.
        if (!empty($options['voice_reply'])) {
            $prompt .= self::VOICE_MODE_RULE;
        }
        $prompt .= $this->situation($turn, $options);

        $sections = $this->lookedUp($turn, $options);
        $sections[] = $this->apiData($options);
        $sections[] = $this->pluginContext($turn, $options, $options);
        $sections[] = $this->linkedPages($turn);
        $sections[] = $this->sections->conversationFileContext($turn->message, $turn->thread);
        $sections[] = $this->sections->connectedFolderReadHonesty($turn->message, $turn->thread);
        [$quote, $options] = $this->quote($options);
        $sections[] = $quote;
        $searchResults = $options['search_results'] ?? null;
        unset($options['search_results']);
        $sections[] = $this->webSearch(is_array($searchResults) ? $searchResults : null, $languageDirective, $turn->language());

        return $this->finish($prompt, $model, $docs, $options, $sections);
    }

    /**
     * The rule that explains the turn context closes every system prompt, so
     * a turn with a block and one without share the same prefix. The model
     * may ask for the web only when the system role carries that rule.
     *
     * @param list<array{slug: string, title: string, url: string}> $docs
     * @param array<string, mixed>                                  $options
     * @param list<string>                                          $sections
     */
    private function finish(string $prompt, ChatModelChoice $model, array $docs, array $options, array $sections): ChatSystemPrompt
    {
        [$prompt, $fallback] = $this->systemRole($prompt.TurnContextBlock::systemRule(), $model);
        // The model may ask for the web when the sorter saw no need for it;
        // the processor sets the option only while it can still honour that.
        if (null !== $prompt && !empty($options[FreshInfoRequest::OPTION])) {
            $prompt .= FreshInfoRequest::instruction(true === ($options[ProjectTurnContext::TURN_OPTION] ?? false));
        }

        return new ChatSystemPrompt($prompt, $fallback, $docs, $options, TurnContextBlock::render($sections));
    }

    /**
     * The sections every channel starts with, in this order: the assistant
     * or topic prompt, platform hints, the project's instructions and the
     * note that the project's blocks are attached, how the person's memory
     * changes or that several people write here, and the conversation summary.
     *
     * The summary condenses the older turns of a long thread, so the topic
     * and the person's position survive while the verbatim thread stays
     * inside the memory window. It changes only when the window slides, so
     * it stays in the system role with the rest of the stable prompt.
     *
     * @param array<string, mixed> $options
     *
     * @return array{prompt: string, docs: list<array{slug: string, title: string, url: string}>}
     */
    private function opening(ChatTurn $turn, ChatModelChoice $model, array $options, ?callable $progressCallback): array
    {
        $decorated = $this->sections->decorateSelfAware($this->basePrompt($turn), $turn->topic(), $turn->message, $turn->classification, $options, $progressCallback, $model->modelId);
        $prompt = $this->documents->withPdfExportHint($decorated['prompt'], $turn->topic());
        $prompt = $this->documents->withToolsHint($prompt, $turn->topic(), $model->modelId, $turn->message);

        $projectInstructions = $options['project_instructions'] ?? null;
        if (is_string($projectInstructions) && '' !== trim($projectInstructions)) {
            $prompt .= ChatPromptBlocks::projectInstructions(is_string($options['project_name'] ?? null) ? $options['project_name'] : '', $projectInstructions);
        }

        // What the project holds changes between turns, so it rides in the turn context ({@see lookedUp()}).
        if (is_string($options['project_overview'] ?? null)) {
            $prompt .= ChatPromptBlocks::projectContextNote();
        }

        $prompt .= ChatPromptBlocks::answeredQuestions($this->askedBefore($options));

        if (!empty($options[SharedChats::TURN_OPTION])) {
            $prompt .= ChatPromptBlocks::sharedChatNote();
        } elseif (ProjectMemoryWall::REASON === ($turn->personal->memories['requestDisableContext']['reason'] ?? null)) {
            $prompt .= ChatPromptBlocks::projectMemoryNote();
        } elseif ($this->memoryJob->queues($turn->message, $turn->personal->memories, $options)) {
            $prompt .= ChatPromptBlocks::memoryChangeNote($turn->confirmsMemoryDeleteInChat());
        }

        $conversationSummary = $options['conversation_summary'] ?? '';
        if (is_string($conversationSummary) && '' !== trim($conversationSummary)) {
            $prompt .= ChatPromptBlocks::conversationSummary($conversationSummary);
            $this->logger->info('ChatHandler: Conversation summary appended to system prompt', [
                'summary_length' => \strlen($conversationSummary),
            ]);
        }

        return ['prompt' => $prompt, 'docs' => $decorated['docs']];
    }

    /**
     * The questions this message answers, as the stream turn handed them over.
     *
     * @param array<string, mixed> $options
     *
     * @return list<array{text: string, options: list<string>}>
     */
    private function askedBefore(array $options): array
    {
        $asked = $options[ChatRunQuestions::TURN_OPTION] ?? null;
        $out = [];
        foreach (\is_array($asked) ? $asked : [] as $question) {
            if (\is_array($question) && \is_string($question['text'] ?? null)) {
                $out[] = ['text' => $question['text'], 'options' => array_values(array_filter(\is_array($question['options'] ?? null) ? $question['options'] : [], \is_string(...)))];
            }
        }

        return $out;
    }

    /**
     * What every channel looks up for the message: the local time, what the
     * chat's project holds, who asks where several people write, then the
     * knowledge base, memories, feedback and digests found for the question.
     *
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private function lookedUp(ChatTurn $turn, array $options): array
    {
        $sections = [$this->sections->timeContext($turn->personal->user, $options)];

        $projectOverview = $options['project_overview'] ?? null;
        if (is_string($projectOverview)) {
            $sections[] = $projectOverview;
        }
        if (!empty($options[SharedChats::TURN_OPTION])) {
            $sections[] = ChatPromptBlocks::askingPerson((string) ($options[SharedChats::ASKER_OPTION] ?? ''));
        }

        $knowledge = $turn->knowledgeSection();
        if ('' !== $knowledge) {
            $sections[] = $knowledge;
            $this->logger->info('ChatHandler: RAG context added to the turn context', [
                'topic' => $turn->topic(),
                'rag_context_length' => strlen($turn->knowledge->context),
            ]);
        }

        $memories = (string) ($turn->personal->memories['context'] ?? '');
        if ('' !== $memories) {
            $sections[] = $memories;
            $this->logger->info('ChatHandler: Memories added to the turn context', [
                'memories_count' => count($turn->personal->loadedMemories()),
                'memories_context_length' => strlen($memories),
            ]);
        }

        $feedback = (string) ($turn->personal->feedback['context'] ?? '');
        if ('' !== $feedback) {
            $sections[] = $feedback;
            $this->logger->info('ChatHandler: Feedback added to the turn context', [
                'feedback_context_length' => strlen($feedback),
            ]);
        }

        // Deep-memory digests: references to key messages from older conversations.
        $digests = (string) ($turn->personal->digests['context'] ?? '');
        if ('' !== $digests) {
            $sections[] = $digests;
            $this->logger->info('ChatHandler: Digests added to the turn context', [
                'digest_count' => count($turn->personal->digests['digests'] ?? []),
                'digest_context_length' => strlen($digests),
            ]);
        }

        return $sections;
    }

    /**
     * What the plugins of the person add. A plugin reads the person's own
     * systems, so a chat several people write in gets nothing of it.
     *
     * @param array<string, mixed> $options the turn options
     * @param array<string, mixed> $told    what the plugins are told of them
     */
    private function pluginContext(ChatTurn $turn, array $options, array $told): string
    {
        return empty($options[SharedChats::TURN_OPTION]) ? $this->sections->pluginContext($turn->message, $turn->classification, $told) : '';
    }

    /**
     * Live API data from widget flow api-type responses.
     *
     * @param array<string, mixed> $options
     */
    private function apiData(array $options): string
    {
        $apiContext = $options['api_context'] ?? '';
        if (!is_string($apiContext) || '' === $apiContext) {
            return '';
        }
        $this->logger->info('ChatHandler: API context added to the turn context', [
            'api_context_length' => \strlen($apiContext),
        ]);

        return $apiContext;
    }

    /**
     * Linked pages the processor read for this turn: without them a pasted
     * link is fetched and then silently dropped before the model answers.
     */
    private function linkedPages(ChatTurn $turn): string
    {
        $urlContent = $turn->classification['url_content'] ?? null;
        if (!is_string($urlContent) || '' === $urlContent) {
            return '';
        }
        $this->logger->info('ChatHandler: URL content added to the turn context', [
            'url_content_length' => strlen($urlContent),
        ]);

        return $urlContent;
    }

    /**
     * The excerpt the person picked from an earlier message. It leaves the
     * options, so it reaches the model once, inside the turn context.
     *
     * @param array<string, mixed> $options
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function quote(array $options): array
    {
        $quote = ChatPromptBlocks::quotedReference($options);
        if ('' !== $quote) {
            $this->logger->info('ChatHandler: Quoted reference added to the turn context', [
                'quoted_message_id' => $options['quoted_message_id'] ?? null,
            ]);
        }
        unset($options['quoted_text'], $options['quoted_message_id']);

        return [$quote, $options];
    }

    /**
     * An assistant's own system prompt wins over the topic prompt.
     */
    private function basePrompt(ChatTurn $turn): string
    {
        $profile = $turn->profile;
        if ($profile instanceof RuntimeProfile && null !== $profile->systemPrompt && '' !== $profile->systemPrompt) {
            $this->logger->info('ChatHandler: Using runtime profile system prompt', [
                'topic' => $turn->topic(),
                'prompt_length' => strlen($profile->systemPrompt),
            ]);

            return $profile->systemPrompt;
        }

        if ($turn->promptData && isset($turn->promptData['prompt'])) {
            $prompt = $turn->promptData['prompt']->getPrompt();
            $this->logger->info('ChatHandler: Using custom prompt content', [
                'topic' => $turn->topic(),
                'prompt_length' => strlen($prompt),
            ]);

            return $prompt;
        }

        return self::DEFAULT_PROMPT;
    }

    /**
     * Country-only location (Cloudflare CF-IPCountry), the images a document
     * may embed (officemaker) and the picture this turn edits (mediamaker).
     * The local time is looked up per message and goes to the turn context.
     *
     * @param array<string, mixed> $options
     */
    private function situation(ChatTurn $turn, array $options): string
    {
        return ChatPromptBlocks::locationContext($options)
            .$this->sections->documentImageContext($turn->message, $turn->thread, $turn->topic(), $options)
            .ChatPromptBlocks::mediaEditContext($turn->topic(), $options);
    }

    /**
     * A model that rejects the `system` role gets the prompt in front of its
     * first user turn instead. Dropping it would discard the whole topic
     * prompt (that broke officemaker on GPT-5.5 Pro).
     *
     * @return array{0: string|null, 1: string|null} the system prompt, or null and the user-turn fallback
     */
    private function systemRole(string $prompt, ChatModelChoice $model): array
    {
        if (null !== $model->model && !$this->messages->supportsSystemMessages($model->model->getJson())) {
            return [null, $prompt];
        }

        return [$prompt, null];
    }

    /**
     * Web results are data from the open web: inside the marked turn
     * context they are never taken for the person's words (prompt
     * injection, #1067). The
     * language directive follows again, because the English results block
     * would otherwise steer the answer into English.
     *
     * @param array<string, mixed>|null $searchResults
     */
    private function webSearch(?array $searchResults, string $languageDirective, string $language): string
    {
        if (null === $searchResults || empty($searchResults['results'])) {
            return '';
        }
        $this->logger->info('ChatHandler: Web search results added to the turn context', [
            'results_count' => count($searchResults['results']),
            'query' => $searchResults['query'] ?? '',
            'language' => $language,
        ]);

        return ChatPromptBlocks::webSearchResults($searchResults).$languageDirective;
    }

    /**
     * The detected language, spelled out: the topic prompt only says "answer
     * in the language of the user", and a thread that mixes languages drifts
     * without it. The builder's anti-echo clause keeps smaller models from
     * repeating the directive ("[Please reply in German]").
     */
    private static function languageDirective(string $language): string
    {
        return 'auto' === $language
            ? LanguageDirectiveBuilder::buildAutoDirective()
            : LanguageDirectiveBuilder::buildForLanguage($language);
    }
}
