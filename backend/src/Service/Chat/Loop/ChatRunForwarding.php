<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Message\ForwardRunAnswerCommand;
use App\Service\Message\MessageForwardingService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hands the posted answer of a run to the channel its chat comes from
 * (WhatsApp). The stream that started the run may have stopped following it
 * long before it answered, so the stream sends nothing itself. Sending takes
 * seconds, and the page waits for the run to be settled, so a job does it
 * ({@see \App\MessageHandler\ForwardRunAnswerCommandHandler}).
 *
 * What a stopped run had said stays in the app, like the text of a stopped
 * stream.
 *
 * The step never throws: it runs inside the run's one delivery, and a
 * failure there would hand the posted answer to the next caller again.
 */
final readonly class ChatRunForwarding
{
    public function __construct(
        private MessageForwardingService $channel,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function afterAnswer(ChatRunState $state, Chat $chat, Message $reply): void
    {
        if (ChatRunEnd::StoppedByUser === $state->end || !$this->channel->isLinked($chat)) {
            return;
        }
        try {
            $this->bus->dispatch(new ForwardRunAnswerCommand(
                $state->runId,
                (int) $reply->getId(),
                ChatRunDelivery::text($state),
                mb_strlen(ChatRunSpeaker::cap(ChatRunDelivery::kept($state))),
            ));
        } catch (\Throwable $e) {
            $this->logger->warning('The answer of a chat run was not queued for its channel', ['run_id' => $state->runId, 'exception' => $e]);
        }
    }
}
