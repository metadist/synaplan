<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use App\AI\Messages\AnthropicContentText;
use App\AI\Messages\ApiSessionClient;
use App\AI\Messages\ClaudeCodeTurnText;
use App\AI\Service\AiFacade;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Repository\UserRepository;
use App\Service\ModelConfigService;
use App\Service\Prompt\LanguageDirectiveBuilder;
use App\Service\RateLimitService;
use Psr\Log\LoggerInterface;

/**
 * Record of an API/agent session, kept as one chat in the user's normal chat
 * list (BCHATS source 'api', {@see ApiSessionChats}).
 *
 * The chat gets every request the external client sent and its answer, as
 * capped excerpts, as soon as they are here. The summary alone used to be the
 * whole thread, so opening the conversation in Synaplan showed a third-person
 * recap instead of what was said (#2023).
 *
 * In addition it holds ONE rolling summary, labelled as a session log. That
 * one is best effort: it may lag behind or miss a request, the chat does not.
 *
 * Runs ONLY on the messenger worker ({@see \App\MessageHandler\SummarizeApiSessionCommandHandler})
 * — never on the API request path. Excerpts arrive pre-capped in the queue
 * payload; the summary is debounced so an agent burst (Claude Code fires dozens
 * of requests per session) costs one summarizer call per
 * {@see self::REFRESH_MIN_INTERVAL_SECONDS} / {@see self::REFRESH_EVERY_N_REQUESTS}
 * window, not one per request.
 *
 * The summarizer model resolves via
 * {@see ModelConfigService::getSummaryModelConfig()} (ANALYZE → CHAT), unless
 * the dispatcher names one: in a coding client the person chose the model, and
 * with it the provider that reads their code. Each model gets only what was
 * asked of itself ({@see ApiSessionDigest}). Never hardcodes a model name.
 *
 * Privacy: no full transcripts are persisted, only the short capped excerpts
 * ({@see self::EXCERPT_MAX_CHARS}) as turns plus the derived summary. Excerpts
 * the summary does not cover yet also live in the cache pool (capped). They
 * and the summary are forgotten with the chat ({@see ApiSessionStates}).
 *
 * @phpstan-import-type Entry from ApiSessionStates
 * @phpstan-import-type State from ApiSessionStates
 */
final readonly class ApiSessionSummaryService
{
    /**
     * Cap applied by DISPATCHERS before the excerpt enters the queue payload.
     */
    public const EXCERPT_MAX_CHARS = 1500;

    private const PENDING_MAX_ITEMS = 20;
    private const PENDING_MAX_CHARS = 8000;
    private const REFRESH_MIN_INTERVAL_SECONDS = 120;
    private const REFRESH_EVERY_N_REQUESTS = 5;
    /** Gemini 4 may take 15 minutes for an answer. A summary that comes later than this is not kept. */
    private const TURN_SECONDS = 1200;

    /**
     * Reasoning models (the shipped SORT default) spend budget on thinking
     * tokens before the short answer — same headroom rationale as
     * MessageSorter::CLASSIFICATION_MAX_TOKENS.
     */
    private const SUMMARY_MAX_TOKENS = 1024;
    /** A model people code with may think longer, and an answer cut off is paid for and worth nothing. */
    private const SESSION_MODEL_MAX_TOKENS = 4096;

    public function __construct(
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private RateLimitService $rateLimitService,
        private ApiSessionStates $states,
        private ApiSessionChats $chats,
        private UserRepository $users,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Writes one API request and its answer into the chat of the session, and
     * brings the summary up to date when that is due.
     *
     * @param int|null   $summaryModelId the model that writes the summary, or {@see SummarizeApiSessionCommand::NO_MODEL};
     *                                   null for the one the account sums up with
     * @param int|null   $requestId      the same for a request the queue hands out again; null counts as new
     * @param float|null $at             when the answer was complete, as a Unix time; null for now
     *
     * @throws \Throwable when the request is not in the chat. Nothing of it is written then, and the queue hands it out
     *                    again. The summary throws nothing.
     */
    public function record(
        int $userId,
        string $sessionKey,
        string $client,
        string $model,
        string $requestExcerpt,
        string $responseExcerpt,
        bool $interrupted = false,
        ?int $summaryModelId = null,
        ?int $requestId = null,
        ?float $at = null,
    ): void {
        $humanRequest = AnthropicContentText::humanText($requestExcerpt);
        $request = ClaudeCodeTurnText::visibleRequest($humanRequest);
        // A tool-only turn has no person text, but the assistant reply is
        // still part of the session. A side request or a reminder is not.
        if ('' !== trim($humanRequest) && '' === $request) {
            return;
        }
        $user = $this->users->find($userId);
        if (null === $user) {
            return;
        }
        $request = ApiSessionDigest::clip(trim(AnthropicContentText::humanText($request)), self::EXCERPT_MAX_CHARS);
        $response = ApiSessionDigest::clip(trim($responseExcerpt), self::EXCERPT_MAX_CHARS);
        if ($interrupted) {
            $response = trim($response."\n\n".$this->interruptedSentence($user));
        }
        if ('' === $request.$response) {
            return;
        }

        $stateKey = ApiSessionStates::key($userId, $sessionKey);
        $requestId ??= SummarizeApiSessionCommand::newId();
        $state = $this->states->locked($stateKey, fn (): ?array => $this->write($user, $stateKey, $client, $request, $response, $summaryModelId, $requestId, $at ?? microtime(true)));
        if (null === $state) {
            return;
        }
        try {
            $this->refreshSummary($user, $stateKey, $client, $model, $summaryModelId, $state);
        } catch (\Throwable $e) {
            $this->logger->warning('ApiSessionSummaryService: the summary was not stored', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /** @return State|null the state when this worker has to bring the summary up to date */
    private function write(User $user, string $stateKey, string $client, string $request, string $response, ?int $reader, int $requestId, float $at): ?array
    {
        // Asked only now: the lock can take a while, and the account can be deleted meanwhile.
        if ($at <= $this->states->deletedAt($stateKey) || !$this->users->exists((int) $user->getId())) {
            return null;
        }
        $state = $this->states->read($stateKey);
        $chat = null === $state['chatId'] ? null : $this->chats->find($user, $state['chatId'], $state['chatMadeAt']);
        if (null !== $state['chatId'] && null === $chat) {
            // Whoever deleted the chat is about to say so. Until then nobody knows
            // whether this was answered before, and it must not bring the chat back.
            $this->states->forget($stateKey);

            return null;
        }
        $known = $this->chats->messageOf($user, $requestId);
        if (null === $known) {
            $entry = sprintf("Request: %s\nResponse: %s", $request, $response);
            $isFirst = null === $chat;
            $chat = $this->chats->write($user, $chat, $client, $requestId, $request, $response, $this->resolveSummaryLanguage($user, [$entry]), (int) $at);
            $state['chatId'] = (int) $chat->getId();
            $state['chatMadeAt'] = $isFirst ? time() : $state['chatMadeAt'];
            $state['pending'] = $this->capPending([...$state['pending'], ['text' => trim($entry), 'reader' => $reader]]);
            ++$state['countSinceRefresh'];
        } elseif (null === $state['chatId']) {
            // The worker died between the chat and the state.
            $state['chatId'] = $known->getChatId();
            $state['chatMadeAt'] = time();
        }
        $mine = $this->takeTurn($state, $requestId);

        return $this->save($stateKey, $mine ?? $state) ? $mine : null;
    }

    /**
     * One worker at a time writes the summary, and no other waits for it. A
     * request that is handed out again gets its own turn back, since the
     * worker that had it died.
     *
     * @param State $state
     *
     * @return State|null null when nothing is due or another worker is at it
     */
    private function takeTurn(array $state, int $requestId): ?array
    {
        $turn = $state['turn'];
        $isTaken = null !== $turn && $turn['until'] > time() && $turn['request'] !== $requestId;
        if ($isTaken || [] === $state['pending'] || !$this->isRefreshDue($state)) {
            return null;
        }
        $state['turn'] = ['request' => $requestId, 'token' => bin2hex(random_bytes(8)), 'until' => time() + self::TURN_SECONDS];

        return $state;
    }

    /**
     * The state is not locked while the model writes.
     *
     * @param State $state with the turn of this worker
     */
    private function refreshSummary(User $user, string $stateKey, string $client, string $model, ?int $summaryModelId, array $state): void
    {
        $language = $this->resolveSummaryLanguage($user, array_column($state['pending'], 'text'));
        $digest = $this->summarize($user, ApiSessionDigest::of($state, $summaryModelId), $client, $model, $language);

        $this->states->locked($stateKey, function () use ($stateKey, $state, $digest, $model, $language): void {
            $latest = $this->states->read($stateKey);
            if (null === $latest['turn'] || $latest['turn'] !== $state['turn']) {
                // The model took so long that another worker took over. Or the
                // chat was deleted, and what the model wrote retells it.
                return;
            }
            $latest['turn'] = null;
            if (null === $digest) {
                // Keep the pending excerpts; the next request retries the fold.
                $this->save($stateKey, $latest);

                return;
            }
            $arrived = $latest['countSinceRefresh'] - $state['countSinceRefresh'];
            $latest['start'] = $digest->start;
            $latest['summary'] = $digest->summary;
            $latest['reader'] = $digest->reader;
            $latest['pending'] = 0 === $arrived ? [] : \array_slice($latest['pending'], -$arrived);
            $latest['countSinceRefresh'] = $arrived;
            $latest['lastRefreshAt'] = time();
            if ($this->save($stateKey, $latest) && '' !== $digest->text()) {
                $this->chats->writeSummary((int) $latest['chatId'], $digest->text(), $model, $language);
            }
        });
    }

    /**
     * Whoever deletes the chat forgets the state afterwards, and may have done
     * so just before it is written here. So the chat is looked for last.
     *
     * @param State $state
     *
     * @return bool false when the chat is deleted and nothing was kept
     */
    private function save(string $stateKey, array $state): bool
    {
        $this->states->write($stateKey, $state);
        if (null === $state['chatId'] || !$this->chats->isDeleted($state['chatId'])) {
            return true;
        }
        $this->states->forget($stateKey);

        return false;
    }

    /** @return ApiSessionDigest|null null when the model gave no summary */
    private function summarize(User $user, ApiSessionDigest $digest, string $client, string $model, string $language): ?ApiSessionDigest
    {
        $summaryModelId = $digest->reader;
        if (SummarizeApiSessionCommand::NO_MODEL === $summaryModelId) {
            return $digest->inTheirWords();
        }
        $userId = (int) $user->getId();

        try {
            $modelConfig = null === $summaryModelId ? $this->modelConfigService->getSummaryModelConfig($userId) : [
                'model' => $this->modelConfigService->getModelName($summaryModelId),
                'provider' => $this->modelConfigService->getProviderForModel($summaryModelId),
                'model_id' => $summaryModelId,
            ];
            $provider = strtolower(trim((string) ($modelConfig['provider'] ?? '')));
            $modelName = $modelConfig['model'] ?? null;
            // The dev stub answers with a canned "demo mode" paragraph and a
            // placeholder image. That must not become the session log.
            if ('test' === $provider || !\is_string($modelName) || '' === trim($modelName)) {
                return $digest->inTheirWords();
            }

            $sections = [];
            if ('' !== $digest->summary) {
                $sections[] = "## Previous session summary\n".$digest->summary;
            }
            $sections[] = "## New API requests in this session\n".implode("\n---\n", $digest->entries);

            $response = $this->aiFacade->chat([
                ['role' => 'system', 'content' => $this->buildSystemPrompt($client, $model, $language)],
                ['role' => 'user', 'content' => implode("\n\n", $sections)],
            ], $userId, [
                'provider' => $modelConfig['provider'] ?? null,
                'model' => $modelName,
                'temperature' => 0.2,
                'max_tokens' => null === $summaryModelId ? self::SUMMARY_MAX_TOKENS : self::SESSION_MODEL_MAX_TOKENS,
                'caller_meters' => true,
            ]);

            $summary = trim((string) ($response['content'] ?? ''));
            if ('' === $summary) {
                return null;
            }
            $digest = $digest->withSummary($summary);
            $this->recordSummarizerUsage($user, $modelConfig['model_id'] ?? null, $response, $digest->summary);

            return $digest;
        } catch (\Throwable $e) {
            $this->logger->warning('ApiSessionSummaryService: summarizer call failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function buildSystemPrompt(string $client, string $model, string $language): string
    {
        $clientLabel = $this->clientLabel($client);
        $languageName = LanguageDirectiveBuilder::nameFor($language);

        $prompt = <<<PROMPT
            You maintain a rolling summary of an API session: a user connected an external client ({$clientLabel}, model {$model}) to their account, and you see short excerpts of what was requested and answered. Fold the new excerpts into the previous summary (when present) and return the updated summary.

            Rules:
            - 2-3 sentences, plain prose, no headings, no bullet lists.
            - Describe WHAT the session is about and what was done (topics, tasks, files or tools touched) — not the mechanics of the API.
            - Write the summary in {$languageName}. When you quote the user, keep their original wording — do not translate quoted questions or answers.
            - Be factual. Never invent information that is not in the excerpts.
            - No preamble, no meta commentary — output only the summary text.
            PROMPT;

        return $prompt.LanguageDirectiveBuilder::buildForOutputLanguage($language);
    }

    /**
     * Language of the log the user reads in Synaplan.
     *
     * Prefer a confident guess from the request excerpts (the actual user
     * question, not the assistant reply or a previous summary). Fall back to
     * the account UI locale so a short or wrapped client prompt cannot leave
     * the model free to pick another language.
     *
     * @param list<string> $pending
     */
    private function resolveSummaryLanguage(User $user, array $pending): string
    {
        $requests = [];
        foreach ($pending as $entry) {
            if (1 !== preg_match('/^Request:[ \t]*(.*)$/s', $entry, $match)) {
                continue;
            }
            $parts = preg_split('/^Response:\s*/m', (string) $match[1], 2);
            $requests[] = trim(is_array($parts) ? ($parts[0] ?? '') : '');
        }

        return $this->detectRequestLanguage(implode("\n", $requests)) ?? $user->getLocale();
    }

    /**
     * Distinctive stopword / question-word heuristic for the five Synaplan
     * UI locales. Returns null when there is no signal (caller uses locale).
     */
    private function detectRequestLanguage(string $text): ?string
    {
        $normalized = preg_replace('/[^\p{L}]+/u', ' ', mb_strtolower($text)) ?? '';
        $lower = ' '.trim($normalized).' ';
        if ('  ' === $lower) {
            return null;
        }

        $hits = [
            'de' => 0,
            'en' => 0,
            'es' => 0,
            'fr' => 0,
            'tr' => 0,
        ];

        foreach ([
            ' ich ', ' der ', ' die ', ' das ', ' und ', ' nicht ', ' ist ',
            ' wer ', ' wie ', ' was ', ' du ', ' bist ', ' hallo ', ' danke ',
            ' bitte ',
        ] as $word) {
            if (str_contains($lower, $word)) {
                $hits['de'] += 2;
            }
        }
        foreach ([
            ' the ', ' and ', ' you ', ' who ', ' what ', ' how ', ' why ',
            ' are ', ' is ', ' please ', ' hello ', ' thanks ',
        ] as $word) {
            if (str_contains($lower, $word)) {
                $hits['en'] += 2;
            }
        }
        foreach ([
            ' el ', ' los ', ' las ', ' para ', ' quién ', ' qué ', ' cómo ',
            ' eres ', ' gracias ', ' hola ',
        ] as $word) {
            if (str_contains($lower, $word)) {
                $hits['es'] += 2;
            }
        }
        foreach ([
            ' le ', ' les ', ' une ', ' est ', ' pour ', ' qui ', ' quoi ',
            ' comment ', ' merci ', ' bonjour ',
        ] as $word) {
            if (str_contains($lower, $word)) {
                $hits['fr'] += 2;
            }
        }
        foreach ([
            ' ve ', ' bir ', ' için ', ' bu ', ' ile ', ' merhaba ', ' teşekkür ',
        ] as $word) {
            if (str_contains($lower, $word)) {
                $hits['tr'] += 2;
            }
        }

        arsort($hits);
        $best = array_key_first($hits);
        $scores = array_values($hits);
        $bestScore = $hits[$best];
        $runnerUp = $scores[1];

        // One distinctive anchor is enough on a short request, but a tie
        // (qué vs is) must not pick English just because it is listed first.
        return $bestScore >= 2 && $bestScore > $runnerUp ? $best : null;
    }

    private function interruptedSentence(User $user): string
    {
        return match (strtolower(substr($user->getLocale(), 0, 2))) {
            'de' => 'Diese Antwort wurde unterbrochen. Der Text darüber ist angekommen, bevor die Verbindung geschlossen wurde.',
            'es' => 'Esta respuesta se interrumpió. El texto de arriba es lo que llegó antes de que se cerrara la conexión.',
            'fr' => 'Cette réponse a été interrompue. Le texte ci-dessus est arrivé avant la fermeture de la connexion.',
            'tr' => 'Bu yanıt yarıda kesildi. Yukarıdaki metin, bağlantı kapanmadan önce gelen kısımdır.',
            default => 'This answer was interrupted. The text above is what arrived before the connection closed.',
        };
    }

    /**
     * @param array<string, mixed> $response
     */
    private function recordSummarizerUsage(User $user, ?int $modelId, array $response, string $summary): void
    {
        try {
            \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'SORTING', [
                'usage' => $response['usage'] ?? [],
                'model_id' => $modelId,
                'provider' => $response['provider'] ?? '',
                'model' => $response['model'] ?? '',
                'input_text' => '',
                'response_text' => $summary,
                'source' => 'API_SUMMARY',
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('ApiSessionSummaryService: failed to record summarizer usage', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param array{lastRefreshAt: int, countSinceRefresh: int} $state
     */
    private function isRefreshDue(array $state): bool
    {
        if (0 === $state['lastRefreshAt']) {
            return true; // first request of the session: surface the chat immediately
        }

        if ($state['countSinceRefresh'] >= self::REFRESH_EVERY_N_REQUESTS) {
            return true;
        }

        return (time() - $state['lastRefreshAt']) >= self::REFRESH_MIN_INTERVAL_SECONDS;
    }

    /**
     * @param list<Entry> $pending
     *
     * @return list<Entry>
     */
    private function capPending(array $pending): array
    {
        if (\count($pending) > self::PENDING_MAX_ITEMS) {
            $pending = \array_slice($pending, -self::PENDING_MAX_ITEMS);
        }

        // Drop oldest entries until the combined size fits the char budget.
        while (\count($pending) > 1 && $this->totalChars($pending) > self::PENDING_MAX_CHARS) {
            array_shift($pending);
        }
        if ([] !== $pending && $this->totalChars($pending) > self::PENDING_MAX_CHARS) {
            $pending = [['text' => ApiSessionDigest::clip($pending[0]['text'], self::PENDING_MAX_CHARS)] + $pending[0]];
        }

        return $pending;
    }

    /**
     * @param list<Entry> $entries
     */
    private function totalChars(array $entries): int
    {
        return array_sum(array_map(mb_strlen(...), array_column($entries, 'text')));
    }

    private function clientLabel(string $client): string
    {
        return ApiSessionClient::label($client);
    }
}
