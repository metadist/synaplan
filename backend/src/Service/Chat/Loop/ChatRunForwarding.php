<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Service\Message\MessageForwardingService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends the posted answer of a run to the channel its chat comes from
 * (WhatsApp). The stream that started the run may have stopped following it
 * long before it answered, so the stream sends nothing itself.
 *
 * An answer goes out at most once: the message notes it before it is sent, so
 * another delivery of the same run sends nothing. A run that goes on where an
 * ended one stopped keeps that run's text at the start of its answer; only
 * what it added goes out. What a stopped run had said stays in the app, like
 * the text of a stopped stream.
 */
final readonly class ChatRunForwarding
{
    public function __construct(
        private MessageForwardingService $channel,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    public function afterAnswer(ChatRunState $state, Chat $chat, Message $reply): void
    {
        if (ChatRunEnd::StoppedByUser === $state->end || !$this->channel->isLinked($chat)) {
            return;
        }
        [$runId, $sent] = self::note($reply);
        if ($runId === $state->runId) {
            return;
        }
        $goesOn = mb_strlen(ChatRunSpeaker::cap(ChatRunDelivery::kept($state)));
        $reply->setMeta(MessageMeta::KEY_FORWARDED, $state->runId.':'.$goesOn);
        $this->em->flush();
        try {
            $this->channel->forwardIfNeeded($chat, ltrim(mb_substr(ChatRunDelivery::text($state), $sent)));
        } catch (\Throwable $e) {
            $this->logger->warning('The answer of a chat run was not forwarded', ['run_id' => $state->runId, 'exception' => $e]);
        }
    }

    /**
     * The run whose answer went out last, and how many characters of it a run
     * that goes on starts its own answer with.
     *
     * @return array{?string, int}
     */
    private static function note(Message $reply): array
    {
        $note = explode(':', $reply->getMeta(MessageMeta::KEY_FORWARDED) ?? '', 2);

        return 2 === \count($note) ? [$note[0], (int) $note[1]] : [null, 0];
    }
}
