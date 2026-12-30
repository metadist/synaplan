<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\WidgetSession;
use App\Model\FileIndexingRow;
use App\Repository\MessageRepository;
use App\Repository\StaleFileQuery;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Chat\Shared\SharedChats;
use App\Service\File\FileFailure;
use App\Service\File\Index\FileIndexer;
use App\Service\Widget\WidgetSessionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Moves chat messages and files that never left a non-terminal state to
 * `error` after a TTL. The in-flight request is the fast path; this is the
 * guarantee after a worker restart or a lost Messenger message (issue #1913).
 *
 * The answer of a chat run is not stuck while its run lives: a run may work
 * for long, and one that asked its person waits with no deadline. Its row
 * is failed here only once the run is gone. Nor is a question stuck whose
 * answer is being written right now: it may have waited its turn for longer
 * than the TTL.
 */
final readonly class StuckChatReaper
{
    public const MESSAGE_TTL_SECONDS = 1800;
    public const FILE_TTL_SECONDS = 1800;
    /** A running index says every few seconds that it is alive. */
    public const INDEX_TTL_SECONDS = 600;

    /** Each file is loaded with its whole text; the rest waits for the next run. */
    private const FILES_PER_RUN = 20;

    /** @var list<string> */
    public const MESSAGE_STATUSES = ['processing', 'queued'];

    public function __construct(
        private MessageRepository $messages,
        private StaleFileQuery $files,
        private EntityManagerInterface $em,
        private TranslatorInterface $translator,
        private ChatRunStore $runs,
        private ChatRunService $answers,
        private SharedChats $shared,
        private WidgetSessionService $widgetSessions,
        private FileIndexer $indexer,
    ) {
    }

    /**
     * @return array{messages: int, files: int}
     */
    public function reap(?int $now = null): array
    {
        $now ??= time();
        $messages = 0;
        $files = 0;

        $cutoff = $now - self::MESSAGE_TTL_SECONDS;
        $stale = $this->messages->findStaleNonTerminal($cutoff, self::MESSAGE_STATUSES);
        // One read for the whole batch.
        $sessions = $this->widgetSessions->sessionsOfVisitorMessages($stale);
        foreach ($stale as $message) {
            if (!$this->stillStaleMessage($message, $cutoff)) {
                continue;
            }
            if ($this->failMessage($message, $this->counted($message, $sessions))) {
                ++$messages;
            }
        }

        if ($messages > 0) {
            $this->em->flush();
        }

        foreach (['extracting' => self::FILE_TTL_SECONDS, FileIndexingRow::STATUS => self::INDEX_TTL_SECONDS] as $status => $ttl) {
            foreach ($this->files->find($now - $ttl, [$status], self::FILES_PER_RUN) as $file) {
                if ($this->stillStaleFile($file, $status, $now - $ttl) && $this->failFile($file, $status)) {
                    ++$files;
                }
                $this->em->detach($file);
            }
        }

        return ['messages' => $messages, 'files' => $files];
    }

    /**
     * Re-read before mutation. A worker can complete the row after the scan
     * and before flush; overwriting that with a failure would lose successful work.
     */
    private function stillStaleMessage(Message $message, int $cutoff): bool
    {
        if ($this->em->contains($message)) {
            $this->em->refresh($message);
        }

        return in_array($message->getStatus(), self::MESSAGE_STATUSES, true)
            && $message->getUnixTimestamp() < $cutoff
            && !$this->heldByRun($message)
            && !$this->answers->isAnswering($message);
    }

    /** Whether the row is the answer of a chat run that still works or waits. */
    private function heldByRun(Message $message): bool
    {
        $runId = $message->getMeta(ChatRunDelivery::META);
        if (null === $runId || '' === $runId) {
            return false;
        }
        $state = $this->runs->load($runId);

        return null !== $state && !$state->isTerminal();
    }

    private function stillStaleFile(File $file, string $status, int $cutoff): bool
    {
        if ($this->em->contains($file)) {
            $this->em->refresh($file);
        }

        return $status === $file->getStatus()
            && $file->getUpdatedAt() < $cutoff;
    }

    /**
     * A visitor message of the widget fails only while the row is still
     * stuck: the request that owns it may fail or finish it at the same
     * moment, and then the message is theirs. With the session that counted
     * it, that session's counter steps down, as for every failed visitor
     * message. Without one (a message from before sessions were noted, or a
     * session that is gone) no counter moves.
     *
     * @param WidgetSession|null $session the widget session that counted the message
     *
     * @return bool false when another worker moved the message on first
     */
    private function failMessage(Message $message, ?WidgetSession $session): bool
    {
        // Where several people write, the model must not answer it along with the question of the next one.
        if ('IN' === $message->getDirection() && $this->shared->countsId($message->getChatId())) {
            $message->setStatus(Message::STATUS_UNANSWERED);

            return true;
        }

        if (WidgetSessionService::isVisitorMessage($message)) {
            if (!$this->widgetSessions->failVisitorMessage($session, $message, $message->getStatus())) {
                return false;
            }
        } else {
            $message->setStatus(Message::STATUS_FAILED);
        }
        // Inbound rows render as the user's bubble; do not put timeout copy there.
        if ('IN' === $message->getDirection() || '' !== trim($message->getText())) {
            return true;
        }

        $lang = $message->getLanguage();
        $message->setText($this->translator->trans(
            'reason.timeout',
            [],
            'ai_errors',
            '' !== $lang ? $lang : 'en',
        ));

        return true;
    }

    /**
     * @param array<int, WidgetSession> $sessions the sessions of the batch's visitor messages, by session id
     */
    private function counted(Message $message, array $sessions): ?WidgetSession
    {
        $id = WidgetSessionService::countedBy($message);

        return null !== $id ? ($sessions[$id] ?? null) : null;
    }

    /**
     * The file says that reading it stopped and can be read again.
     *
     * @return bool false when the index of a large file was only waiting and goes on
     */
    private function failFile(File $file, string $status): bool
    {
        if (FileIndexingRow::STATUS === $status) {
            return !$this->indexer->revive($file);
        }
        $file->setStatus('error');
        $file->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::INTERRUPTED);
        $this->em->flush();

        return true;
    }
}
