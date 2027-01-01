<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use App\AI\Messages\ApiSessionClient;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * The chat of an API session: every request and its answer as they come, and
 * one message at the end that sums the session up and is kept up to date.
 *
 * Both messages of a request carry its id as their tracking id. A request
 * that comes again after a worker died is found by it.
 */
final readonly class ApiSessionChats
{
    private const CHAT_SOURCE = 'api';
    private const MESSAGE_TYPE = 'API';
    private const SUMMARY_TOPIC = 'api_session';
    // Turns reuse the plain conversation topic, mirroring how MessageProcessor
    // persists external history — the summary keeps its own topic so the
    // lookup below never grabs a turn.
    private const TURN_TOPIC = 'CHAT';
    // Language-neutral tag: the summary is machine text in the user's language
    // and must not read as a message someone sent.
    private const SUMMARY_LABEL = '[Session log]';
    /** So long a new chat may need to reach the other nodes of the database. */
    private const REPLICATED_AFTER_SECONDS = 10;

    public function __construct(
        private EntityManagerInterface $em,
        private ChatRepository $chats,
        private MessageRepository $messages,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param int $madeAt when the chat was made, as a Unix time
     *
     * @return Chat|null null when it was deleted
     *
     * @throws ApiSessionChatNotHereYetException when that cannot be told yet
     */
    public function find(User $user, int $chatId, int $madeAt): ?Chat
    {
        $chat = $this->chats->find($chatId);
        if (null === $chat && $this->now() - $madeAt <= self::REPLICATED_AFTER_SECONDS) {
            throw new ApiSessionChatNotHereYetException();
        }

        return $chat?->getUserId() === $user->getId() ? $chat : null;
    }

    /** Asks the table, since the worker may have read the chat before a model took its time. */
    public function isDeleted(int $chatId): bool
    {
        return $this->chats->isDeleted($chatId);
    }

    /** One of the messages this request was written as; null when it is new. */
    public function messageOf(User $user, int $requestId): ?Message
    {
        return $this->messages->findOneBy(['userId' => $user->getId(), 'trackingId' => $requestId]);
    }

    /**
     * Writes a request and its answer, all of it or nothing. Either may be empty.
     *
     * @param Chat|null $chat null for the first request of a session
     * @param int       $at   when the answer was complete, as a Unix time
     */
    public function write(User $user, ?Chat $chat, string $client, int $requestId, string $request, string $response, string $language, int $at): Chat
    {
        // Read outside of the transaction, so that it does not fail over a change somebody else makes to the chat.
        $summary = null === $chat ? null : $this->summaryOf($chat);

        return $this->em->wrapInTransaction(function () use ($user, $chat, $client, $requestId, $request, $response, $language, $at, $summary): Chat {
            $chat ??= $this->newChat($user, $client);
            $retitled = ApiSessionClient::DESKTOP === $client ? ApiSessionClient::retitleDesktop((string) $chat->getTitle()) : null;
            if (null !== $retitled) {
                $chat->setTitle($retitled);
            }
            foreach (['IN' => $request, 'OUT' => $response] as $direction => $text) {
                if ('' !== $text) {
                    $this->em->persist($this->message($chat, $direction, self::TURN_TOPIC, $requestId, $language, $at)->setText($text)->setStatus('complete'));
                }
            }
            if (null !== $summary) {
                $this->putLast($summary);
            }
            $chat->updateTimestamp();

            return $chat;
        });
    }

    /** @param string $model what the client calls the model it talks to */
    public function writeSummary(int $chatId, string $summary, string $model, string $language): void
    {
        $chat = $this->chats->find($chatId);
        if (null === $chat) {
            return;
        }
        $message = $this->summaryOf($chat);
        if (null === $message) {
            $message = $this->message($chat, 'OUT', self::SUMMARY_TOPIC, $this->now(), $language, $this->now());
            $this->em->persist($message);
            // Flush to get the message ID — MessageMeta rows need it.
            $this->em->flush();
        }
        $message->setText(self::SUMMARY_LABEL.' '.$summary);
        $message->setLanguage($language);
        $message->setMeta('api_session.model', $model);
        $this->putLast($message);
        $this->em->flush();
    }

    private function newChat(User $user, string $client): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $user->getId());
        $chat->setSource(self::CHAT_SOURCE);
        $chat->setTitle(sprintf('%s · %s', ApiSessionClient::label($client), ApiSessionClient::localStamp($user)));
        $this->em->persist($chat);
        // Flush to get the chat ID — the messages keep a copy of it.
        $this->em->flush();

        return $chat;
    }

    /** Messages of the same second stand in the order of their ids. */
    private function message(Chat $chat, string $direction, string $topic, int $trackingId, string $language, int $at): Message
    {
        $message = new Message();
        $message->setUserId($chat->getUserId());
        $message->setTrackingId($trackingId);
        $message->setMessageType(self::MESSAGE_TYPE);
        $message->setTopic($topic);
        $message->setDirection($direction);
        $message->setLanguage($language);
        $message->setChat($chat);
        $this->stamp($message, $at);

        return $message;
    }

    /** List previews show the last message, which is the compact trail of the session. */
    private function putLast(Message $summary): void
    {
        $this->stamp($summary, $this->now() + 1);
    }

    private function stamp(Message $message, int $timestamp): void
    {
        $message->setUnixTimestamp($timestamp);
        $message->setDateTime(date('YmdHis', $timestamp));
    }

    private function summaryOf(Chat $chat): ?Message
    {
        return $this->messages->findOneBy(['chatId' => $chat->getId(), 'direction' => 'OUT', 'topic' => self::SUMMARY_TOPIC]);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
