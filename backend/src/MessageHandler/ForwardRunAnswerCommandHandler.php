<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Message\ForwardRunAnswerCommand;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Service\Message\MessageForwardingService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An answer goes out at most once. The message notes the run before anything
 * is sent, under a lock on its row, so a job that comes twice, or two workers
 * with the same answer, send it once. The price: an answer is not sent again
 * when its sending fails, or when the worker dies between the note and the
 * request. The chat in the app has it.
 *
 * A run that goes on where an ended one stopped writes below that run's text
 * in the same message. Only what the channel does not have yet goes out: the
 * note says how much of the answer that is. Run ids sort by the time a run
 * started, so once a later run is noted, an earlier one has nothing to add.
 */
#[AsMessageHandler]
final readonly class ForwardRunAnswerCommandHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageRepository $messages,
        private ChatRepository $chats,
        private MessageForwardingService $channel,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ForwardRunAnswerCommand $command): void
    {
        $claimed = $this->em->wrapInTransaction(fn (): ?array => $this->claim($command));
        if (null === $claimed) {
            return;
        }
        [$chat, $new] = $claimed;
        try {
            $this->channel->forwardIfNeeded($chat, $new);
        } catch (\Throwable $e) {
            $this->logger->warning('The answer of a chat run was not forwarded', ['run_id' => $command->runId, 'exception' => $e]);
        }
    }

    /** @return array{Chat, string}|null the chat and what its channel does not have yet; null when nothing is left to send */
    private function claim(ForwardRunAnswerCommand $command): ?array
    {
        $reply = $this->messages->find($command->messageId, LockMode::PESSIMISTIC_WRITE);
        $chat = $reply instanceof Message ? $this->chats->find($reply->getChatId()) : null;
        if (null === $reply || !$chat instanceof Chat) {
            return null;
        }
        [$lastRun, $sent] = explode(':', $reply->getMeta(MessageMeta::KEY_FORWARDED) ?? ':0', 2) + [1 => '0'];
        if (strcmp($lastRun, $command->runId) >= 0) {
            return null;
        }
        $reply->setMeta(MessageMeta::KEY_FORWARDED, $command->runId.':'.$command->goesOn);

        return [$chat, ltrim(mb_substr($command->text, (int) $sent))];
    }
}
