<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\AI\Service\AiFacade;
use App\AI\Stream\AnswerWithoutThinking;
use App\Entity\Chat;
use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\Message\GeneratedMediaTextRenderer;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Generates short conversation titles.
 *
 * One place for both title consumers: widget sessions (which titled their
 * sessions here first) and web chats, whose sidebar previously showed the raw
 * truncated first user message and so filled up with "Hi" and "New Chat"
 * (#1500).
 *
 * The model comes from Text Analytics (ANALYZE → CHAT); nothing here names a
 * model. Requests are deliberately bare — a single user turn, no system prompt,
 * no memories, no RAG context, no tools — because a title is not worth a full
 * chat turn's tokens.
 */
final readonly class ChatTitleService
{
    /**
     * BCHATS.BTITLE holds 255, but a sidebar entry is unreadable long before
     * that and models like to pad. Keep it to a label.
     */
    public const MAX_TITLE_LENGTH = 60;

    private const MAX_TURN_LENGTH = 200;
    private const MAX_TURNS = 8;
    private const HISTORY_MAX_MESSAGES = 20;
    private const HISTORY_MAX_CHARS = 50000;

    /** The longest the end of an answer waits for a title that somebody else makes. */
    private const LOCK_SECONDS = 15;

    /**
     * Titles the frontend treats as "no title yet". Anything else may be a
     * rename by the user and is never replaced.
     */
    private const PLACEHOLDER_TITLES = ['New Chat', 'Neuer Chat'];

    public function __construct(
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private MessageRepository $messageRepository,
        private UserRepository $userRepository,
        private RateLimitService $rateLimitService,
        private EntityManagerInterface $em,
        private LockFactory $locks,
        private LoggerInterface $logger,
        private ?GeneratedMediaTextRenderer $mediaTextRenderer = null,
    ) {
    }

    /**
     * Title a web chat once its first exchange is on record.
     *
     * A turn that worked with tools gets here twice at the same moment: from
     * its stream and from the worker that posted the answer. The second waits
     * a while for the title of the first and never pays for one of its own.
     *
     * Returns the stored title so the caller can hand it to the client in the
     * same response, or null when the chat was left as it was — which is not an
     * error: an untitled chat falls back to the first-message preview and then
     * to the localized "New Chat" label in the sidebar.
     *
     * @param int $userId who wrote last and pays for the title; the chat may be somebody else's
     */
    public function titleWebChatIfNeeded(Chat $chat, int $userId): ?string
    {
        if (!$this->needsTitle($chat->getTitle())) {
            return null;
        }

        $messages = $this->messageRepository->findChatHistory(
            $chat->getUserId(),
            (int) $chat->getId(),
            self::HISTORY_MAX_MESSAGES,
            self::HISTORY_MAX_CHARS,
        );

        $turns = $this->toTurns($messages);

        // Wait for a complete exchange. A lone user message is what produced
        // the useless "Hi" titles; the answer is often where the subject is.
        if (count($turns) < 2) {
            return null;
        }

        // Without auto-release: its destructor asks Redis outside of every catch.
        $lock = $this->locks->createLock('chat-title-'.$chat->getId(), self::LOCK_SECONDS, false);
        try {
            $first = $lock->acquire();
            if (!$first) {
                $lock->acquire(true);
            }
        } catch (LockException $e) {
            // The next answer tries again.
            $this->logger->warning('ChatTitleService: the lock for a title is away', ['chat_id' => $chat->getId(), 'exception' => $e]);

            return null;
        }
        try {
            $this->em->refresh($chat);
            if (!$this->needsTitle($chat->getTitle())) {
                return $chat->getTitle();
            }

            return $first ? $this->title($chat, $turns, $userId) : null;
        } finally {
            $this->release($lock);
        }
    }

    /**
     * @param list<array{role: string, text: string}> $turns
     */
    private function title(Chat $chat, array $turns, int $userId): ?string
    {
        $title = $this->generate($turns, $userId, 'CHAT_TITLE');

        if (null === $title) {
            return null;
        }

        // The person may have named the chat while the model was answering.
        // Re-read before writing; their title wins.
        $this->em->refresh($chat);
        if (!$this->needsTitle($chat->getTitle())) {
            return null;
        }

        $chat->setTitle($title);
        $this->em->flush();

        $this->logger->info('ChatTitleService: generated web chat title', [
            'chat_id' => $chat->getId(),
            'title' => $title,
        ]);

        return $title;
    }

    private function release(LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (LockException $e) {
            $this->logger->warning('ChatTitleService: the lock for a title was not given back', ['exception' => $e]);
        }
    }

    /**
     * Turn a conversation into a label.
     *
     * @param list<array{role: string, text: string}> $turns
     * @param string                                  $usageAction rate-limit action the call is booked under
     */
    public function generate(array $turns, int $ownerId, string $usageAction): ?string
    {
        if ([] === $turns) {
            return null;
        }

        try {
            $summaryConfig = $this->modelConfigService->getSummaryModelConfig($ownerId);

            $aiOptions = ['temperature' => 0.3, 'caller_meters' => true];
            if ($summaryConfig['provider'] && $summaryConfig['model']) {
                $aiOptions['provider'] = $summaryConfig['provider'];
                $aiOptions['model'] = $summaryConfig['model'];
            }

            $prompt = $this->buildPrompt($turns);

            $response = $this->aiFacade->chat(
                [['role' => 'user', 'content' => $prompt]],
                $ownerId,
                $aiOptions,
            );

            $title = $this->clean((string) ($response['content'] ?? ''));

            $owner = $this->userRepository->find($ownerId);
            if ($owner) {
                \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $owner, $usageAction, [
                    'provider' => $response['provider'] ?? 'unknown',
                    'model' => $response['model'] ?? 'unknown',
                    'model_id' => $summaryConfig['model_id'],
                    'usage' => $response['usage'] ?? [],
                    'response_text' => $title ?? '',
                    'input_text' => $prompt,
                ]);
            }

            return $title;
        } catch (\Throwable $e) {
            // A missing title is cosmetic; the sidebar has a fallback. Never
            // let it disturb the turn that triggered it.
            $this->logger->warning('ChatTitleService: title generation failed', [
                'owner_id' => $ownerId,
                'action' => $usageAction,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param list<Message> $messages
     *
     * @return list<array{role: string, text: string}>
     */
    public function toTurns(array $messages): array
    {
        $turns = [];

        foreach ($messages as $message) {
            // Everybody who sees the chat reads its title, also through a public link: it says nothing the model only thought.
            $said = 'IN' === $message->getDirection() ? $message->getText() : AnswerWithoutThinking::of($message->getText());
            $raw = null !== $this->mediaTextRenderer
                ? $this->mediaTextRenderer->forModel($said)
                : GeneratedMediaTextRenderer::renderModel($said);
            $text = trim($raw);
            if ('' === $text) {
                continue;
            }

            $turns[] = [
                'role' => 'IN' === $message->getDirection() ? 'user' : 'assistant',
                'text' => $text,
            ];
        }

        return $turns;
    }

    private function needsTitle(?string $title): bool
    {
        if (null === $title || '' === trim($title)) {
            return true;
        }

        return in_array(trim($title), self::PLACEHOLDER_TITLES, true);
    }

    /**
     * @param list<array{role: string, text: string}> $turns
     */
    private function buildPrompt(array $turns): string
    {
        $transcript = '';
        foreach (array_slice($turns, 0, self::MAX_TURNS) as $turn) {
            $label = 'user' === $turn['role'] ? 'User' : 'Assistant';
            $transcript .= $label.': '.mb_substr($turn['text'], 0, self::MAX_TURN_LENGTH)."\n";
        }

        return <<<PROMPT
            Read this conversation and write a short title (3-5 words) describing what it is about.
            Write the title in the language the user writes in. A place, a name or a single word from another language does not change that language.
            Only output the title, nothing else. No quotes, no punctuation at the end.

            Conversation:
            {$transcript}

            Title:
            PROMPT;
    }

    private function clean(string $raw): ?string
    {
        // Models like to answer in prose or add a label; keep the first line.
        $title = trim(strtok($raw, "\n") ?: '');
        $title = trim($title, " \t\"'`*");
        $title = preg_replace('/^(?:title|titel)\s*:\s*/i', '', $title) ?? $title;
        $title = trim($title, " \t\"'`*");
        $title = str_replace(['**', '__', '`'], '', $title);
        $title = rtrim($title, '.!?,;:');
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);

        if ('' === $title) {
            return null;
        }

        return mb_substr($title, 0, self::MAX_TITLE_LENGTH);
    }
}
