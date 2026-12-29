<?php

declare(strict_types=1);

namespace App\Service\Voice;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Model;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\Chat\ChatTitleService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes closed transcript turns into the chat. Incognito writes nothing.
 * A repeated turn (same speaker, same text) is stored once, and a turn that
 * only extends the speaker's last message of the same call updates it.
 */
final readonly class VoiceTranscriptWriter
{
    private const TURN_LOOKBACK = 4;

    public function __construct(
        private EntityManagerInterface $em,
        private MessageRepository $messages,
        private UserRepository $users,
        private VoiceLiveUsageService $usage,
        private VoiceTurnSegmenter $segmenter,
        private ChatTitleService $titles,
        private LoggerInterface $logger,
        private VoiceReplyStamp $stamp = new VoiceReplyStamp(),
    ) {
    }

    /**
     * @param list<array{role?: mixed, text?: mixed, startMs?: mixed, endMs?: mixed}> $chunks
     * @param bool                                                                    $title  false while the caller waits for a spoken answer: naming the chat is a model
     *                                                                                        call, and the transcript callback of the same turn makes it anyway
     */
    public function record(VoiceSession $session, array $chunks, ?VoiceLiveMeter $meter = null, bool $title = true): ?Message
    {
        if ($this->usage->isIncognito($session) || null === $session->getChatId()) {
            return null;
        }
        if ($meter instanceof VoiceLiveMeter) {
            $this->usage->noteMeter($session, $meter);
        }

        $chat = $this->em->find(Chat::class, $session->getChatId());
        $user = $this->users->find($session->getUserId());
        if (!$chat instanceof Chat || !$user instanceof User || $chat->getUserId() !== $user->getId()) {
            return null;
        }

        // Two turns of one reply (the question and the answer) are stored at
        // the same moment. Inserting a message takes a shared lock on the
        // chat, and stamping the chat's time then wants it exclusive, so the
        // two requests deadlock and one sentence is thrown away. Lock the
        // chat first and keep the other request waiting instead.
        $last = null;
        $this->em->beginTransaction();
        try {
            $this->em->lock($chat, LockMode::PESSIMISTIC_WRITE);
            foreach ($this->segmenter->segment($chunks) as $turn) {
                $last = $this->storeTurn($session, $chat, $user, $turn);
            }
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->rollBackQuietly();
            throw $e;
        }

        if ($last instanceof Message) {
            if ($title) {
                $this->titleIfNeeded($chat, $user);
            }
            if ('OUT' === $last->getDirection()) {
                $this->attributeVoice($session);
            }
        }

        return $last;
    }

    /**
     * Stores a message the person typed into the call as its own row. It is
     * never merged with what they said before it, and its text may be empty
     * when the message is files only.
     */
    public function recordTyped(VoiceSession $session, string $text): ?Message
    {
        if ($this->usage->isIncognito($session) || null === $session->getChatId()) {
            return null;
        }
        $chat = $this->em->find(Chat::class, $session->getChatId());
        $user = $this->users->find($session->getUserId());
        if (!$chat instanceof Chat || !$user instanceof User || $chat->getUserId() !== $user->getId()) {
            return null;
        }

        $message = $this->newTurn($session, $chat, $user, ['role' => 'user', 'text' => $text, 'startMs' => 0, 'endMs' => 0]);
        $message->setMeta('voice_typed', '1');
        $this->em->persist($message);

        return $this->finishTurn($session, $chat, $user, $message);
    }

    /**
     * Put the live model's usage since the previous reply on the latest
     * spoken answer. Returns that message only when something was added.
     */
    public function attributeVoice(VoiceSession $session): ?Message
    {
        if ($this->usage->isIncognito($session) || null === $session->getChatId()) {
            return null;
        }
        $message = $this->latestSpokenReply($session);
        if (!$message instanceof Message) {
            return null;
        }
        $delta = $this->usage->claimVoiceUsage($session);
        if (null === $delta) {
            return null;
        }
        $this->stamp->mergeLiveUsage($message, $delta);
        $this->em->flush();

        return $message;
    }

    /**
     * @param array{role: string, text: string, startMs: int, endMs: int} $turn
     */
    private function storeTurn(VoiceSession $session, Chat $chat, User $user, array $turn): Message
    {
        $direction = 'assistant' === $turn['role'] ? 'OUT' : 'IN';
        $latest = $this->latestTurn($chat, $user);
        if ($latest instanceof Message && $latest->getDirection() === $direction) {
            if ($latest->getText() === $turn['text']) {
                if ('OUT' === $direction) {
                    $this->describeSpokenReply($session, $latest);
                    $this->em->flush();
                }

                return $latest;
            }
            $merged = $latest->getMeta('voice_session_id') === (string) $session->getId()
                ? $this->segmenter->sameTurn($latest->getText(), $turn['text'])
                : null;
            if (null !== $merged) {
                $latest->setText($merged);

                return $this->finishTurn($session, $chat, $user, $latest);
            }
        }

        $message = $this->newTurn($session, $chat, $user, $turn);

        $this->em->persist($message);
        $stored = $this->finishTurn($session, $chat, $user, $message);
        $this->logger->info('Live voice transcript turn stored', [
            'session_id' => $session->getId(),
            'role' => $turn['role'],
        ]);

        return $stored;
    }

    /**
     * @param array{role: string, text: string, startMs: int, endMs: int} $turn
     */
    private function newTurn(VoiceSession $session, Chat $chat, User $user, array $turn): Message
    {
        $locale = substr($user->getLocale(), 0, 2);
        $message = (new Message())
            ->setUserId((int) $user->getId())
            ->setAuthorId((int) $user->getId())
            ->setChat($chat)
            ->setTrackingId((int) (microtime(true) * 1000))
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WEB')
            ->setFile(0)
            ->setFilePath('')
            ->setFileType('')
            ->setTopic('CHAT')
            ->setLanguage(2 === strlen($locale) ? $locale : 'en')
            ->setText($turn['text'])
            ->setDirection('assistant' === $turn['role'] ? 'OUT' : 'IN')
            ->setStatus('complete')
            ->setFileText('');
        $message->setMeta('source', 'live_voice');
        $message->setMeta('voice_session_id', (string) $session->getId());
        $message->setMeta('voice_provider', $session->getProvider());
        $model = $this->em->find(Model::class, $session->getModelId());
        $message->setMeta('voice_model', $model instanceof Model ? $model->getProviderId() : '');
        $message->setMeta('start_ms', (string) $turn['startMs']);
        $message->setMeta('end_ms', (string) $turn['endMs']);

        return $message;
    }

    private function finishTurn(VoiceSession $session, Chat $chat, User $user, Message $message): Message
    {
        if ('OUT' === $message->getDirection()) {
            $this->describeSpokenReply($session, $message);
        }
        $chat->updateTimestamp();
        $this->em->flush();

        return $message;
    }

    private function rollBackQuietly(): void
    {
        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive()) {
            return;
        }
        try {
            $this->em->rollback();
        } catch (\Throwable) {
            // A deadlock has already aborted the transaction.
        }
    }

    /**
     * Name the live model on the spoken answer. When Synaplan was asked,
     * also copy that model's topic, tokens and cost. A reply that already
     * carries one answer does not take the next one.
     */
    private function describeSpokenReply(VoiceSession $session, Message $message): void
    {
        $model = $this->em->find(Model::class, $session->getModelId());
        if ($model instanceof Model) {
            $this->stamp->applyVoiceModel($message, $model);
        }
        if ('1' === $message->getMeta('voice_reply_applied')) {
            return;
        }
        $pending = $this->usage->takePendingReply($session);
        if (null === $pending) {
            return;
        }
        $this->stamp->apply($message, $pending);
    }

    /**
     * The last spoken or typed turn of the chat. A picture made during the
     * call sits between the question and its transcript, which can arrive
     * after it; looking past that row keeps the question stored once. What
     * somebody else wrote in the chat is no turn of this call either.
     */
    private function latestTurn(Chat $chat, User $user): ?Message
    {
        $recent = $this->messages->findBy(['chatId' => $chat->getId()], ['id' => 'DESC'], self::TURN_LOOKBACK);
        foreach ($recent as $candidate) {
            if (null === $candidate->getMeta(VoiceLiveArtifact::META_SESSION) && Message::personOf($candidate) === $user->getId()) {
                return $candidate;
            }
        }

        return null;
    }

    private function latestSpokenReply(VoiceSession $session): ?Message
    {
        $chatId = $session->getChatId();
        if (null === $chatId) {
            return null;
        }
        $recent = $this->messages->findBy(['chatId' => $chatId], ['id' => 'DESC'], 8);
        foreach ($recent as $candidate) {
            if ('OUT' === $candidate->getDirection()
                && $candidate->getMeta('voice_session_id') === (string) $session->getId()) {
                return $candidate;
            }
        }

        return null;
    }

    private function titleIfNeeded(Chat $chat, User $user): void
    {
        try {
            $this->titles->titleWebChatIfNeeded($chat, (int) $user->getId());
        } catch (\Throwable $e) {
            $this->logger->warning('Live voice chat title failed', [
                'chat_id' => $chat->getId(),
                'error' => $e::class,
            ]);
        }
    }
}
