<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use App\AI\Messages\AnthropicContentText;
use App\AI\Messages\ApiSessionClient;
use App\AI\Messages\ClaudeCodeTurnText;
use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Repository\ChatRepository;
use App\Service\ModelConfigService;
use App\Service\Prompt\LanguageDirectiveBuilder;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Rolling record of an API/agent session, kept as one chat in the user's
 * normal chat list (BCHATS source 'api').
 *
 * The chat holds the actual turns the external client saw — one IN message
 * with the user's request excerpt and one OUT message with the assistant's
 * response excerpt per request — plus ONE rolling summary message (topic
 * `api_session`, labelled as a session log) that is updated in place. The
 * summary alone used to be the whole thread, so opening the conversation in
 * Synaplan showed a third-person recap instead of what was said (#2023).
 *
 * Runs ONLY on the messenger worker ({@see \App\MessageHandler\SummarizeApiSessionCommandHandler})
 * — never on the API request path. Excerpts arrive pre-capped in the queue
 * payload; this service debounces so an agent burst (Claude Code fires dozens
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
 * ({@see self::EXCERPT_MAX_CHARS}) as turns plus the derived summary. Pending
 * excerpts live in the cache pool (capped) until folded, then are dropped.
 * They and the summary are forgotten with the chat ({@see ApiSessionStates}).
 *
 * @phpstan-import-type Entry from ApiSessionStates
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
    private const REPLICATED_AFTER_SECONDS = 10;
    private const STATE_LEASE_SECONDS = 60.0;
    /** Gemini 4 may take 15 minutes for an answer. A summary that comes later than this is not kept. */
    private const SUMMARY_LEASE_SECONDS = 1200.0;

    /**
     * Reasoning models (the shipped SORT default) spend budget on thinking
     * tokens before the short answer — same headroom rationale as
     * MessageSorter::CLASSIFICATION_MAX_TOKENS.
     */
    private const SUMMARY_MAX_TOKENS = 1024;
    /** A model people code with may think longer, and an answer cut off is paid for and worth nothing. */
    private const SESSION_MODEL_MAX_TOKENS = 4096;

    private const CHAT_SOURCE = 'api';
    private const MESSAGE_TYPE = 'API';
    private const MESSAGE_TOPIC = 'api_session';
    // Turns reuse the plain conversation topic, mirroring how MessageProcessor
    // persists external history — the summary keeps its own topic so the
    // in-place lookup below never grabs a turn.
    private const TURN_TOPIC = 'CHAT';
    // Language-neutral tag: the summary is machine text in the user's language
    // and must not read as a message someone sent.
    private const SUMMARY_LABEL = '[Session log]';

    public function __construct(
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private RateLimitService $rateLimitService,
        private EntityManagerInterface $em,
        private ApiSessionStates $states,
        private ChatRepository $chats,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Fold one API request/response excerpt into the session's rolling summary.
     *
     * Cheap when debounced (cache write only); one summarizer call plus a
     * BMESSAGES upsert when the refresh window is due.
     *
     * @param int|null $summaryModelId the model that writes the summary, or {@see SummarizeApiSessionCommand::NO_MODEL};
     *                                 null for the one the account sums up with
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
    ): void {
        $humanRequest = AnthropicContentText::humanText($requestExcerpt);
        $requestExcerpt = ClaudeCodeTurnText::visibleRequest($humanRequest);
        // A tool-only turn has no person text, but the assistant reply is
        // still part of the session. A side request or a reminder is not.
        if ('' !== trim($humanRequest) && '' === $requestExcerpt) {
            return;
        }
        if ($interrupted) {
            $responseExcerpt = trim($responseExcerpt."\n\n".$this->interruptedSentence($userId));
        }

        $requestExcerpt = AnthropicContentText::humanText($requestExcerpt);
        $entry = trim(sprintf(
            "Request: %s\nResponse: %s",
            ApiSessionDigest::clip(trim($requestExcerpt), self::EXCERPT_MAX_CHARS),
            ApiSessionDigest::clip(trim($responseExcerpt), self::EXCERPT_MAX_CHARS),
        ));
        $stateKey = ApiSessionStates::key($userId, $sessionKey);
        if (!$this->remember($stateKey, ['text' => $entry, 'reader' => $summaryModelId])) {
            return;
        }

        // One worker sums up at a time, and no other waits for it: what they
        // remembered meanwhile is for the next refresh.
        $turn = $this->lockFactory->createLock('lock_'.$stateKey.'.summary', ttl: self::SUMMARY_LEASE_SECONDS);
        if (!$turn->acquire()) {
            return;
        }
        try {
            $this->refresh($turn, $userId, $stateKey, $client, $model, $summaryModelId);
        } finally {
            $turn->release();
        }
    }

    /**
     * Keeps the excerpt until it is in the chat, whatever happens to the
     * summary of this request.
     *
     * @param Entry $entry
     *
     * @return bool whether a refresh is due
     */
    private function remember(string $stateKey, array $entry): bool
    {
        $lock = $this->lockState($stateKey);
        try {
            $state = $this->states->read($stateKey);
            // A chat made a moment ago may not have reached this database node yet.
            $isKnownEverywhere = time() - $state['lastRefreshAt'] > self::REPLICATED_AFTER_SECONDS;
            if (null !== $state['chatId'] && $isKnownEverywhere && $this->chats->isDeleted($state['chatId'])) {
                // The session goes on, and knows nothing of the deleted chat.
                $state = ApiSessionStates::EMPTY;
            }
            $state['pending'] = $this->capPending([...$state['pending'], $entry]);
            ++$state['countSinceRefresh'];
            $this->states->write($stateKey, $state);

            return $this->isRefreshDue($state);
        } finally {
            $lock->release();
        }
    }

    /**
     * Folds what is pending into the summary and the chat.
     *
     * @param LockInterface $turn says that no other worker does the same
     */
    private function refresh(LockInterface $turn, int $userId, string $stateKey, string $client, string $model, ?int $summaryModelId): void
    {
        $state = $this->states->read($stateKey);
        $user = $this->em->getRepository(User::class)->find($userId);
        // Another worker may have folded it in just now, or the chat was deleted.
        if (null === $user || [] === $state['pending'] || !$this->isRefreshDue($state)) {
            return;
        }
        $turns = array_column($state['pending'], 'text');
        $language = $this->resolveSummaryLanguage($user, $turns);
        $digest = $this->summarize($user, ApiSessionDigest::of($state, $summaryModelId), $client, $model, $language);

        $lock = $this->lockState($stateKey);
        try {
            if (!$this->isStillOurs($turn)) {
                return;
            }
            // Deleted while the model answered: what it wrote retells that chat.
            $latest = $this->states->read($stateKey);
            if ($latest['chatId'] !== $state['chatId']) {
                return;
            }
            $chat = null !== $state['chatId'] ? $this->chats->find($state['chatId']) : null;
            if (null !== $state['chatId'] && null === $chat) {
                $this->states->delete($stateKey);

                return;
            }
            if (null === $digest) {
                return; // The excerpts stay pending; the next command retries the fold.
            }
            $chatId = $this->upsertSessionChat($userId, $user, $chat, $client, $digest->text(), $model, $language, $turns);

            $arrived = max(0, $latest['countSinceRefresh'] - $state['countSinceRefresh']);
            $this->states->write($stateKey, [
                'start' => $digest->start,
                'summary' => $digest->summary,
                'reader' => $digest->reader,
                'pending' => 0 === $arrived ? [] : \array_slice($latest['pending'], -$arrived),
                'countSinceRefresh' => $arrived,
                'lastRefreshAt' => time(),
                'chatId' => $chatId,
            ]);
        } finally {
            $lock->release();
        }
    }

    /** Workers that handle the same session read and write its state one after the other. */
    private function lockState(string $stateKey): LockInterface
    {
        $lock = $this->lockFactory->createLock('lock_'.$stateKey, ttl: self::STATE_LEASE_SECONDS);
        $lock->acquire(true);

        return $lock;
    }

    /** A model that took too long: another worker may have folded the same excerpts by now. */
    private function isStillOurs(LockInterface $turn): bool
    {
        try {
            $turn->refresh();

            return true;
        } catch (ExceptionInterface $e) {
            $this->logger->warning('ApiSessionSummaryService: the summary came too late', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** @return ApiSessionDigest|null null when the model gave no summary */
    private function summarize(User $user, ApiSessionDigest $digest, string $client, string $model, string $language): ?ApiSessionDigest
    {
        $summaryModelId = $digest->reader;
        if (SummarizeApiSessionCommand::NO_MODEL === $summaryModelId) {
            return $digest->inTheirWords();
        }
        $userId = (int) $user->getId();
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

        try {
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

    /**
     * Create the per-session chat on first refresh, append the folded turns as
     * real IN/OUT messages, then update the single labelled summary message's
     * text in place on subsequent refreshes.
     *
     * @param Chat|null    $chat  the session's chat; null before the first refresh
     * @param list<string> $turns pending "Request: …\nResponse: …" entries being folded
     */
    private function upsertSessionChat(int $userId, User $user, ?Chat $chat, string $client, string $summary, string $model, string $language, array $turns): int
    {
        if (null === $chat || $chat->getUserId() !== $userId) {
            $chat = new Chat();
            $chat->setUserId($userId);
            $chat->setSource(self::CHAT_SOURCE);
            $chat->setTitle(sprintf('%s · %s', $this->clientLabel($client), ApiSessionClient::localStamp($user)));
            $this->em->persist($chat);
            $this->em->flush();
        } elseif (ApiSessionClient::DESKTOP === $client) {
            $retitled = ApiSessionClient::retitleDesktop((string) $chat->getTitle());
            if (null !== $retitled) {
                $chat->setTitle($retitled);
            }
        }

        // One second per message keeps the turn order stable for readers that
        // sort by time; the summary lands last so list previews keep showing
        // the compact trail.
        $tick = time();
        foreach ($turns as $entry) {
            [$request, $response] = ApiSessionDigest::splitTurn($entry);
            $request = AnthropicContentText::humanText($request);
            if ('' !== $request) {
                $this->appendTurnMessage($userId, $chat, 'IN', $request, $language, $tick);
                ++$tick;
            }
            if ('' !== $response) {
                $this->appendTurnMessage($userId, $chat, 'OUT', $response, $language, $tick);
                ++$tick;
            }
        }

        if ('' === trim($summary)) {
            $chat->updateTimestamp();
            $this->em->flush();

            return (int) $chat->getId();
        }

        $message = $this->em->getRepository(Message::class)->findOneBy([
            'chatId' => $chat->getId(),
            'direction' => 'OUT',
            'topic' => self::MESSAGE_TOPIC,
        ]);

        if (null === $message) {
            $message = new Message();
            $message->setUserId($userId);
            $message->setTrackingId(time());
            $message->setMessageType(self::MESSAGE_TYPE);
            $message->setTopic(self::MESSAGE_TOPIC);
            $message->setDirection('OUT');
            $message->setChat($chat);
            $this->em->persist($message);
            // Flush to get the message ID — MessageMeta rows need it.
            $this->em->flush();
        }

        $message->setText(self::SUMMARY_LABEL.' '.$summary);
        $message->setLanguage($language);
        $message->setUnixTimestamp($tick);
        $message->setDateTime(date('YmdHis', $tick));
        $message->setMeta('api_session.model', $model);
        $chat->updateTimestamp();
        $this->em->flush();

        return (int) $chat->getId();
    }

    private function interruptedSentence(int $userId): string
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        $locale = $user instanceof User ? strtolower(substr($user->getLocale(), 0, 2)) : 'en';

        return match ($locale) {
            'de' => 'Diese Antwort wurde unterbrochen. Der Text darüber ist angekommen, bevor die Verbindung geschlossen wurde.',
            'es' => 'Esta respuesta se interrumpió. El texto de arriba es lo que llegó antes de que se cerrara la conexión.',
            'fr' => 'Cette réponse a été interrompue. Le texte ci-dessus est arrivé avant la fermeture de la connexion.',
            'tr' => 'Bu yanıt yarıda kesildi. Yukarıdaki metin, bağlantı kapanmadan önce gelen kısımdır.',
            default => 'This answer was interrupted. The text above is what arrived before the connection closed.',
        };
    }

    private function appendTurnMessage(int $userId, Chat $chat, string $direction, string $text, string $language, int $timestamp): void
    {
        $turn = new Message();
        $turn->setUserId($userId);
        $turn->setTrackingId($timestamp);
        $turn->setMessageType(self::MESSAGE_TYPE);
        $turn->setTopic(self::TURN_TOPIC);
        $turn->setDirection($direction);
        $turn->setStatus('complete');
        $turn->setText($text);
        $turn->setLanguage($language);
        $turn->setUnixTimestamp($timestamp);
        $turn->setDateTime(date('YmdHis', $timestamp));
        $turn->setChat($chat);
        $this->em->persist($turn);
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
