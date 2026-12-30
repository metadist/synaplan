<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ExtractProjectItemsCommand;
use App\Message\ExtractProjectItemsFromTalkCommand;
use App\Message\ExtractProjectItemsWhileAskingCommand;
use App\Service\Project\Board\ProjectBoardExtractor;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads one exchange of a project chat for the board. The jobs of one chat
 * run one after the other, so two answers that finish close together
 * cannot both read the same exchange or add the same item. A failure is
 * logged and the job ends: a retry would pay for the model call again.
 */
#[AsMessageHandler]
final readonly class ExtractProjectItemsCommandHandler
{
    private const LOCK_PREFIX = 'project-board-chat-';

    /** Longer than one call of the small model and its write. */
    private const LOCK_SECONDS = 180;

    public function __construct(
        private ProjectBoardExtractor $extractor,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ExtractProjectItemsCommand $command): void
    {
        $this->locked($command->chatId, fn (): array => $this->extractor->afterAnswer($command->chatId, $command->userId, $command->answered));
    }

    /** The answer waits for the person: what they said is read now. */
    #[AsMessageHandler]
    public function whileAsking(ExtractProjectItemsWhileAskingCommand $command): void
    {
        $this->locked($command->chatId, fn (): array => $this->extractor->whileAsking($command->chatId, $command->userId, $command->runId, $command->asked, $command->answered));
    }

    /** No answer comes: the person spoke to the others in the chat. */
    #[AsMessageHandler]
    public function fromTalk(ExtractProjectItemsFromTalkCommand $command): void
    {
        $this->locked($command->chatId, fn (): array => $this->extractor->afterTalk($command->chatId, $command->userId, $command->messageId, $command->reworded));
    }

    /**
     * @param \Closure(): array<mixed> $read
     */
    private function locked(int $chatId, \Closure $read): void
    {
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$chatId, self::LOCK_SECONDS);
        try {
            $lock->acquire(true);
            $read();
        } catch (\Throwable $e) {
            $this->logger->error('ExtractProjectItemsCommandHandler: extraction failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }
    }
}
