<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\Shared\SharedChatTurns;
use App\Service\Chat\Shared\TalkAmongPeople;
use App\Service\Media\MediaCancellationStore;
use App\Service\Message\AiResponseSanitizer;
use App\Service\RateLimitService;
use App\Service\Usage\FacadeMeteredChat;
use App\Service\Usage\LegacyUsageWriter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stopping a turn, and storing what it said until it stopped.
 *
 * Stop flags the turn in the cancellation store, so a worker blocked in a
 * media poll (Higgsfield video) aborts the provider call too — closing the
 * EventSource cannot interrupt a worker that produces no output. One media
 * step can be stopped alone. Only the caller's own turn can be flagged.
 *
 * What a stopped answer said comes from the client, which knows what it
 * showed. Where several people write in the chat, the others would read any
 * text it sends as an answer of the AI: there the server stores what it
 * streamed itself. A message that still waits for its answer there is taken
 * back.
 */
final readonly class CancelledTurns
{
    public function __construct(
        private EntityManagerInterface $em,
        private RateLimitService $rateLimitService,
        private MediaCancellationStore $cancellationStore,
        private LoggerInterface $logger,
        private ChatWriters $writers,
        private SharedChats $shared,
        private SharedChatTurns $turns,
    ) {
    }

    /**
     * Stores the partial answer of a cancelled turn as its reply. Nothing is
     * added to it, and a turn that wrote nothing gets no reply at all.
     *
     * @return array<string, mixed> the success payload
     *
     * @throws StreamRequestRejected
     */
    public function saveReply(User $user, mixed $data): array
    {
        $trackId = $data['trackId'] ?? null;
        $chatId = $data['chatId'] ?? null;
        if (!$trackId || !$chatId) {
            throw StreamRequestRejected::json(['error' => 'Missing trackId or chatId'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $chat = $this->em->getRepository(Chat::class)->find((int) $chatId);
            if (!$chat || !$this->writers->allows($user, $chat)) {
                throw StreamRequestRejected::json(['error' => 'Chat not found or access denied'], Response::HTTP_FORBIDDEN);
            }

            $incoming = $this->ownRow($user, $chat, $trackId, 'IN');
            if (null === $incoming) {
                $this->logger->warning('Incoming message not found for cancelled response', [
                    'user_id' => $user->getId(),
                    'track_id' => $trackId,
                ]);

                throw StreamRequestRejected::json(['error' => 'Incoming message not found'], Response::HTTP_NOT_FOUND);
            }

            // A Stop during the spoken reply comes after the turn stored its
            // answer: that answer stands, and neither a copy nor a second
            // message of the allowance is added. A repeated Stop finds its
            // own earlier save the same way.
            $stored = $this->ownRow($user, $chat, $trackId, 'OUT');
            if (null !== $stored) {
                return self::storedReply($stored);
            }
            if ($this->shared->counts($chat)) {
                return $this->closed($incoming, $data);
            }

            if ('' === trim(self::scalarField($data, 'content'))) {
                return $this->closeWithoutReply($user, $incoming, $data);
            }

            return $this->storeReply($user, $chat, $incoming, $data);
        } catch (StreamRequestRejected $rejected) {
            throw $rejected;
        } catch (\Exception $e) {
            $this->logger->error('Failed to save cancelled message', [
                'user_id' => $user->getId(),
                'track_id' => $trackId,
                'error' => $e->getMessage(),
            ]);

            throw StreamRequestRejected::json(['success' => false, 'error' => 'Failed to save message'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * The turn of this request ended because its person stopped it. It has
     * ended also when what it said cannot be stored.
     */
    public function end(StreamTurnRequest $turn, StreamTurnState $state): void
    {
        $user = $turn->caller->user;
        $this->logger->info('Stream stopped - cancelled by user', [
            'user_id' => $user->getId(),
            'track_id' => (string) $turn->trackId,
        ]);

        try {
            $this->keepStreamed($user, $state);
        } catch (\Exception $e) {
            $this->logger->error('Failed to store what a stopped turn said', [
                'user_id' => $user->getId(),
                'track_id' => (string) $turn->trackId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function keepStreamed(User $user, StreamTurnState $state): void
    {
        $chat = $state->chat;
        $incoming = $state->incoming;
        if (null === $chat || null === $incoming || null !== $state->continued || !$this->shared->counts($chat)
            || null !== $this->ownRow($user, $chat, $incoming->getTrackingId(), 'OUT')) {
            return;
        }

        $said = $state->relay->responseText ?? '';
        $data = [
            'trackId' => $incoming->getTrackingId(),
            'chatId' => (int) $chat->getId(),
            'content' => $said.(substr_count($said, '<think>') > substr_count($said, '</think>') ? '</think>' : ''),
            'provider' => $state->intendedChat['provider'],
            'model' => $state->intendedChat['name'],
        ];
        if ('' === AiResponseSanitizer::stripForDisplay($said)) {
            $this->closeWithoutReply($user, $incoming, $data);

            return;
        }
        $this->storeReply($user, $chat, $incoming, $data);
    }

    /**
     * The caller's own message of this turn, or the answer to it. In a chat
     * several people write in, the messages of all of them lie in the account
     * of its owner.
     */
    private function ownRow(User $user, Chat $chat, mixed $trackId, string $direction): ?Message
    {
        $rows = $this->em->getRepository(Message::class)->findBy([
            'userId' => $chat->getUserId(),
            'trackingId' => $trackId,
            'direction' => $direction,
        ]);
        foreach ($rows as $row) {
            if (Message::personOf($row) === $user->getId()
                && ($chat->getUserId() === $user->getId() || $row->getChatId() === $chat->getId())) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function storedReply(Message $reply): array
    {
        return [
            'success' => true,
            'messageId' => $reply->getId(),
            'topic' => $reply->getTopic(),
            'provider' => $reply->getMeta('ai_chat_provider'),
            'model' => $reply->getMeta('ai_chat_model'),
        ];
    }

    /**
     * A turn stopped before it wrote anything leaves no reply: the prompt is
     * closed and the chat says nothing more.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function closeWithoutReply(User $user, Message $incoming, array $data): array
    {
        $closed = $this->closed($incoming, $data);
        $this->recordUsage($user, $data);

        return $closed;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function closed(Message $incoming, array $data): array
    {
        // Words to the others in the chat have no answer to stop: a Stop that comes too late changes nothing.
        if (!TalkAmongPeople::isTalk($incoming)
            && (Message::STATUS_WAITING !== $incoming->getStatus() || !$this->turns->endWaiting($incoming, 'cancelled'))) {
            $incoming->setStatus('cancelled');
            $this->em->flush();
        }

        return [
            'success' => true,
            'messageId' => null,
            'topic' => $incoming->getTopic(),
            'provider' => $data['provider'] ?? $incoming->getMeta('ai_chat_provider'),
            'model' => $data['model'] ?? $incoming->getMeta('ai_chat_model'),
        ];
    }

    /**
     * @throws StreamRequestRejected
     */
    public function stop(User $user, mixed $data): void
    {
        $trackId = self::scalarField($data, 'trackId');

        $this->logger->info('Stop stream requested', [
            'user_id' => $user->getId(),
            'track_id' => $trackId,
        ]);

        if ('' !== $trackId) {
            $this->assertOwnsTrack($user, $trackId, self::optionalChatId($data));
            $this->cancellationStore->requestCancel((int) $user->getId(), $trackId);
            $this->takeBack($user, $trackId);
        }
    }

    /** No stream runs for a message that waits, so nobody would ever read the flag. */
    private function takeBack(User $user, string $trackId): void
    {
        foreach ($this->em->getRepository(Message::class)->findBy(['trackingId' => (int) $trackId, 'status' => Message::STATUS_WAITING]) as $message) {
            if (Message::personOf($message) === $user->getId()) {
                $this->turns->endWaiting($message, 'cancelled');
            }
        }
    }

    /**
     * Stops one running media step of a multi-task turn; its siblings keep
     * running.
     *
     * @throws StreamRequestRejected
     */
    public function cancelNode(User $user, mixed $data): void
    {
        $trackId = self::scalarField($data, 'trackId');
        $nodeId = self::scalarField($data, 'nodeId');
        if ('' === $trackId || '' === $nodeId) {
            throw StreamRequestRejected::json(['error' => 'trackId and nodeId are required'], Response::HTTP_BAD_REQUEST);
        }

        $this->assertOwnsTrack($user, $trackId, self::optionalChatId($data));
        $this->cancellationStore->requestCancel((int) $user->getId(), $trackId, $nodeId);

        $this->logger->info('Cancel media node requested', [
            'user_id' => $user->getId(),
            'track_id' => $trackId,
            'node_id' => $nodeId,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function storeReply(User $user, Chat $chat, Message $incoming, array $data): array
    {
        $content = $data['content'] ?? '';
        $provider = $data['provider'] ?? null;
        $model = $data['model'] ?? null;
        $topic = $data['topic'] ?? null;

        // The reply must sort after the prompt even when the person switched
        // chats within the same second.
        $responseTimestamp = max(time(), $incoming->getUnixTimestamp() + 1);

        $outgoing = new Message();
        $outgoing->forTurnOf($incoming);
        $outgoing->setChat($chat);
        $outgoing->setTrackingId((int) $data['trackId']);
        $outgoing->setProviderIndex($incoming->getProviderIndex());
        $outgoing->setUnixTimestamp($responseTimestamp);
        $outgoing->setDateTime(date('YmdHis', $responseTimestamp));
        $outgoing->setMessageType($incoming->getMessageType());
        $outgoing->setFile(0);
        $outgoing->setTopic($incoming->getTopic());
        $outgoing->setLanguage($incoming->getLanguage());
        $outgoing->setText(is_scalar($content) ? (string) $content : '');
        $outgoing->setDirection('OUT');
        $outgoing->setStatus('cancelled');

        $this->em->persist($outgoing);
        $this->em->flush();

        $outgoing->setMeta('cancelled', 'true');
        $outgoing->setMeta('cancelled_at', date('Y-m-d H:i:s'));

        // The models the stream reported, else what the prompt recorded.
        $chatProvider = $provider ?? $incoming->getMeta('ai_chat_provider');
        $chatModel = $model ?? $incoming->getMeta('ai_chat_model');
        foreach ([
            'ai_chat_provider' => $chatProvider,
            'ai_chat_model' => $chatModel,
            'ai_sorting_provider' => $incoming->getMeta('ai_sorting_provider'),
            'ai_sorting_model' => $incoming->getMeta('ai_sorting_model'),
        ] as $key => $value) {
            if ($value) {
                $outgoing->setMeta($key, (string) $value);
            }
        }

        if ($topic) {
            $outgoing->setTopic((string) $topic);
        }
        $this->em->flush();

        $incoming->setStatus('cancelled');
        $this->em->flush();

        $this->recordUsage($user, $data);

        $this->logger->info('Cancelled message saved', [
            'user_id' => $user->getId(),
            'track_id' => $data['trackId'],
            'message_id' => $outgoing->getId(),
        ]);

        return [
            'success' => true,
            'messageId' => $outgoing->getId(),
            'topic' => $outgoing->getTopic(),
            'provider' => $chatProvider,
            'model' => $chatModel,
        ];
    }

    /**
     * #1146: a stopped turn still uses one message of the allowance. What it
     * cost is billed by the stream that stopped: the chat call writes its own
     * row at the model that streamed, from the tokens the provider had named
     * by then, else from the prompt it sent and the text it streamed
     * ({@see \App\Service\Usage\AiChatUsageMeter::recordStopped()}).
     * This row is only the allowance, as for a finished turn, so the call is
     * not billed twice. It is only accounting: a failure here must not turn a
     * stored cancellation into an error.
     *
     * @param array<string, mixed> $data
     */
    private function recordUsage(User $user, array $data): void
    {
        try {
            LegacyUsageWriter::record($this->rateLimitService, $user, 'MESSAGES', FacadeMeteredChat::messages(
                ['facade_metered' => true],
                'WEB',
                '',
                '',
                ['chat_id' => (int) $data['chatId'], 'status' => 'cancelled'],
            ));
        } catch (\Throwable $usageError) {
            $this->logger->warning('Failed to record usage for cancelled chat turn', [
                'user_id' => $user->getId(),
                'track_id' => $data['trackId'],
                'error' => $usageError->getMessage(),
            ]);
        }
    }

    /**
     * A persisted turn is proven by a message with this tracking id that the
     * caller wrote (the incoming message is stored before generation).
     * An incognito turn is never stored, and a Stop can come before the
     * message is: then the caller names a chat they may write in.
     */
    private function assertOwnsTrack(User $user, string $trackId, ?int $chatId): void
    {
        if ('' === $trackId || !ctype_digit($trackId)) {
            throw StreamRequestRejected::json(['error' => 'trackId is required'], Response::HTTP_BAD_REQUEST);
        }

        $messages = $this->em->getRepository(Message::class)->findBy(['trackingId' => (int) $trackId]);
        foreach ($messages as $message) {
            if (Message::personOf($message) === $user->getId()) {
                return;
            }
        }

        if ([] === $messages && null !== $chatId) {
            $chat = $this->em->getRepository(Chat::class)->find($chatId);
            if (null !== $chat && $this->writers->allows($user, $chat)) {
                return;
            }
        }

        throw StreamRequestRejected::json(['error' => 'Chat not found or access denied'], Response::HTTP_FORBIDDEN);
    }

    private static function scalarField(mixed $data, string $key): string
    {
        return is_array($data) && isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
    }

    private static function optionalChatId(mixed $data): ?int
    {
        if (!is_array($data) || !isset($data['chatId']) || !is_numeric($data['chatId'])) {
            return null;
        }

        $chatId = (int) $data['chatId'];

        return $chatId > 0 ? $chatId : null;
    }
}
