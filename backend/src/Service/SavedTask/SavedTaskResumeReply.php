<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\SavedTask;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Service\Tool\ToolExecutionGate;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Hands what the steps after a pause produced to the person. The person may
 * have closed the window long ago, so the result goes into the task's chat,
 * and by mail when the task chose email, as it does for a run that never
 * paused. A failed chat post is logged and never undoes the run.
 */
final readonly class SavedTaskResumeReply
{
    public function __construct(
        private ChatRepository $chats,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private SavedTaskResultMail $resultMail,
        private ToolExecutionGate $executionGate,
    ) {
    }

    /**
     * Why an approved step did not run, in the owner's account language. The
     * run and the approval both keep this sentence and show it.
     */
    public function refusal(User $owner, string $key): string
    {
        return $this->executionGate->refusal($key, $owner->getLocale());
    }

    /**
     * Mails the result when the task chose email. Returns why it should have
     * gone out and did not.
     *
     * @param array<string, mixed> $assembled the resumed plan's result
     * @param string               $report    the research report, when the pause was a research step
     */
    public function mail(SavedTask $task, User $user, array $assembled, string $report = ''): ?string
    {
        $content = is_string($assembled['content'] ?? null) ? trim($assembled['content']) : '';

        return $this->resultMail->deliver($task, $user, '' !== $content ? $content : $report);
    }

    /**
     * @param array<string, mixed> $assembled     the resumed plan's result
     * @param string               $alreadyPosted text the chat already shows (the research report)
     */
    public function post(SavedTask $task, array $assembled, string $alreadyPosted): void
    {
        $content = is_string($assembled['content'] ?? null) ? trim($assembled['content']) : '';
        if ('' === $content || $content === trim($alreadyPosted)) {
            return;
        }
        $chatId = $task->getChatId();
        $chat = null !== $chatId ? $this->chats->find($chatId) : null;
        if (!$chat instanceof Chat || $chat->getUserId() !== $task->getOwnerId()) {
            return;
        }

        try {
            $now = time();
            $message = (new Message())
                ->setUserId($task->getOwnerId())
                ->setChat($chat)
                ->setTrackingId($now)
                ->setProviderIndex('WEB')
                ->setUnixTimestamp($now)
                ->setDateTime(date('YmdHis', $now))
                ->setMessageType('WEB')
                ->setFile(0)
                ->setTopic('CHAT')
                ->setText($content)
                ->setDirection('OUT')
                ->setStatus('complete');
            $this->em->persist($message);
            $chat->updateTimestamp();
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->logger->warning('Saved task result after research was not posted to the chat', [
                'task_id' => $task->getId(),
                'chat_id' => $chatId,
                'exception' => $e,
            ]);
        }
    }
}
