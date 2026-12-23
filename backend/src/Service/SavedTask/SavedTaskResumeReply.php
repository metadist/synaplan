<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Service\Message\GeneratedMediaTextRenderer;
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
        private MessageRepository $messages,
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
     * Posts what the steps after an approval produced. The reply stored at the
     * pause may already be the whole answer, for example a draft the approved
     * step only passed on.
     *
     * @param array<string, mixed> $assembled the resumed plan's result
     */
    public function postAfterApproval(SavedTask $task, SavedTaskRun $run, array $assembled): void
    {
        $this->post($task, $assembled, $this->shownAtThePause($run));
    }

    /**
     * Text only. A bare media token without its file says nothing in a chat,
     * so it is left out.
     *
     * @param array<string, mixed> $assembled     the resumed plan's result
     * @param string               $alreadyPosted text the chat already shows (the research report)
     */
    public function post(SavedTask $task, array $assembled, string $alreadyPosted): void
    {
        $content = is_string($assembled['content'] ?? null) ? trim($assembled['content']) : '';
        if ('' === $content || $content === trim($alreadyPosted) || GeneratedMediaTextRenderer::isBareMediaToken($content)) {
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
            $this->logger->warning('Saved task result after a pause was not posted to the chat', [
                'task_id' => $task->getId(),
                'chat_id' => $chatId,
                'exception' => $e,
            ]);
        }
    }

    private function shownAtThePause(SavedTaskRun $run): string
    {
        $messageId = $run->getMessageId();
        $question = null !== $messageId ? $this->messages->find($messageId) : null;
        if (!$question instanceof Message) {
            return '';
        }
        foreach ($this->messages->findByTrackingId($question->getTrackingId()) as $message) {
            if ('OUT' === $message->getDirection() && $message->getChatId() === $question->getChatId()) {
                return $message->getText();
            }
        }

        return '';
    }
}
