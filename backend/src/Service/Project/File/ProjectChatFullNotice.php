<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\MessageMetaRepository;
use App\Service\Realtime\SseWriter;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "The project is full": a chat says so once (`03` §20.2). The first message
 * whose file found no room carries the mark; later files of the same chat
 * stay plain attachments without another word. The mark travels with the
 * message row (`projectFull`), and the open chat gets one event for it.
 */
final readonly class ProjectChatFullNotice
{
    public const SAID = '1';

    /**
     * Stream event of the turn whose message got the mark. It carries no
     * data and may come twice in one turn: after the attached files, and
     * again at the end for a file the turn made.
     */
    public const EVENT = 'project_full';

    public function __construct(
        private MessageMetaRepository $metas,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return bool whether this message now carries the notice
     */
    public function once(Chat $chat, ?Message $message): bool
    {
        $chatId = $chat->getId();
        if (null === $chatId || !$message instanceof Message || null === $message->getId()) {
            return false;
        }
        if (null !== $this->metas->findMessageInChatByMeta($chatId, MessageMeta::KEY_PROJECT_FULL, self::SAID)) {
            return false;
        }
        $message->setMeta(MessageMeta::KEY_PROJECT_FULL, self::SAID);
        $this->em->flush();

        return true;
    }

    public static function saidOn(?Message $message): bool
    {
        return self::SAID === $message?->getMeta(MessageMeta::KEY_PROJECT_FULL);
    }

    /**
     * A continued answer has a hidden request. A mark a made file left on
     * that request moves to the answer, the message the person sees. The
     * caller flushes.
     *
     * @return bool whether the mark moved
     */
    public static function handOver(?Message $hidden, Message $answer): bool
    {
        if (!self::saidOn($hidden) || !$hidden instanceof Message) {
            return false;
        }
        $hidden->removeMeta(MessageMeta::KEY_PROJECT_FULL);
        $answer->setMeta(MessageMeta::KEY_PROJECT_FULL, self::SAID);

        return true;
    }

    /**
     * Tells the open chat in the turn that found no room, so the sentence
     * does not wait for a reload.
     */
    public static function announce(SseWriter $sse, ?Message $message): void
    {
        if (self::saidOn($message)) {
            $sse->send(self::EVENT, []);
        }
    }
}
