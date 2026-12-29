<?php

declare(strict_types=1);

namespace App\Service\Research\Run;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\SearchResultRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\Stream\StreamMessageMeta;
use App\Service\Project\File\ProjectResearchReport;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Puts a finished web research run into its chat: the reader's report as the
 * assistant's message, or the sentence why the run ended without one. The
 * sources the report cites are stored under the question, where the chat
 * history shows them beneath the reply and turns the citation numbers into
 * links. The run's model calls go under the reply's usage, so its tokens
 * and cost show what the research spent.
 *
 * A run the chat started on its own already has a reply — the one stamped
 * with the run id — and the report replaces that reply's text, so the person
 * reads the answer in the bubble that showed the research. A run started
 * by Look deeper has none, so its report becomes a new reply carrying the
 * same stamp.
 *
 * In a project chat the report is also kept as a file of the project
 * ({@see ProjectResearchReport}).
 *
 * In a chat several people write in now, the reply says only that the work
 * does not go on there. A research may have read its person's own files; they
 * still read the report on the run's own card.
 *
 * An API run has no chat, so this does nothing for it. Posting happens once
 * per run; a failure is logged and never undoes the finished run.
 */
final readonly class ResearchReportDelivery implements ResearchReportPoster
{
    /** Marks the usage rows this delivery wrote, so a second delivery replaces them. */
    private const USAGE_TAG = 'research';

    public function __construct(
        private ChatRepository $chats,
        private UserRepository $users,
        private EntityManagerInterface $em,
        private ResearchStateStore $store,
        private ResearchReplyText $replies,
        private LoggerInterface $logger,
        private MessageMetaRepository $metas,
        private SearchResultRepository $sources,
        private SharedChats $shared,
        private ?ProjectResearchReport $projectReports = null,
    ) {
    }

    public function deliver(ResearchRunState $state): void
    {
        $chatId = $state->ref->chatId;
        if (null === $chatId || !$state->status->isTerminal()) {
            return;
        }

        try {
            if ($this->store->wasDelivered($state->ref->id)) {
                return;
            }
            $chat = $this->chats->find($chatId);
            if (!$chat instanceof Chat || $chat->getUserId() !== $state->ref->userId) {
                $this->store->markDelivered($state->ref->id);

                return;
            }
            $this->post($state, $chat);
            $this->store->markDelivered($state->ref->id);
        } catch (\Throwable $e) {
            $this->logger->warning('Research report was not posted to the chat', [
                'run_id' => $state->ref->id,
                'chat_id' => $chatId,
                'exception' => $e,
            ]);
        }
    }

    private function post(ResearchRunState $state, Chat $chat): void
    {
        $locale = $this->locale($state->ref->userId);
        $message = $this->metas->findMessageInChatByMeta((int) $chat->getId(), StreamMessageMeta::RESEARCH_RUN, $state->ref->id)
            ?? $this->newReply($state, $chat, $locale);
        $shared = $this->shared->counts($chat);
        $reply = $shared ? ['text' => ChatRunEnd::ChatShared->sentence($locale), 'sources' => []] : $this->replies->compose($state, $locale);
        $message
            ->setText($reply['text'])
            ->setStatus('complete')
            ->setMeta(StreamMessageMeta::RESEARCH_RUN, $state->ref->id);
        if ([] !== $reply['sources'] && $this->sources->saveForReply($message, $reply['sources'], $state->ref->question)) {
            $message->setMeta('web_search_results_count', (string) count($reply['sources']));
        }
        self::attachUsage($message, $state->spend);
        $this->em->persist($message);
        $chat->updateTimestamp();
        $this->em->flush();
        if (!$shared && '' !== trim($state->ledger->report() ?? '')) {
            $this->projectReports?->keep($message, $chat, $locale);
        }
    }

    /**
     * The run's model calls go under the reply's usage, next to whatever the
     * turn already recorded there (the sorting that started it). Rows from an
     * earlier delivery of the same run are replaced, never added twice.
     */
    private static function attachUsage(Message $message, ResearchSpend $spend): void
    {
        if ($spend->isEmpty()) {
            return;
        }
        $kept = [];
        $stored = json_decode((string) $message->getMeta('ai_usage_extra'), true);
        foreach (is_array($stored) ? $stored : [] as $row) {
            if (is_array($row) && true !== ($row[self::USAGE_TAG] ?? false)) {
                $kept[] = $row;
            }
        }
        foreach ($spend->toMessageUsage() as $row) {
            $kept[] = $row + [self::USAGE_TAG => true];
        }
        $message->setMeta('ai_usage_extra', (string) json_encode($kept));
    }

    private function newReply(ResearchRunState $state, Chat $chat, string $locale): Message
    {
        $now = time();

        return (new Message())
            ->setUserId($state->ref->userId)
            ->setChat($chat)
            ->setTrackingId($now)
            ->setProviderIndex('RESEARCH')
            ->setUnixTimestamp($now)
            ->setDateTime(date('YmdHis', $now))
            ->setMessageType('API')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage($locale)
            ->setDirection('OUT');
    }

    private function locale(int $userId): string
    {
        $user = $this->users->find($userId);

        return $user instanceof User ? $user->getLocale() : 'en';
    }
}
