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
    /** A step's own error can be a whole answer of the other system. */
    private const MAX_REASON_LENGTH = 500;

    /** An address with its host as the first group. Punctuation that ends the sentence around it is not part of it. */
    private const ADDRESS = <<<'REGEX'
        ~\bhttps?:(?:\\?/){2}(?:[^\s/?#"<>\\]*@)?(\[[^\s\]]*\]|[^\s/?#"'<>()\[\],;\\]*)[^\s"<>]*?(?=[)\].,;:!?'’”]*(?:[\s"<>]|$))~iu
        REGEX;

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
     * That the approved step was not completed and why, in the owner's account
     * language. The reason is the step's own error. An address in it can carry
     * a key of the connection, so everything after its host is left out, up to
     * the next space, quote or angle bracket.
     */
    public function failedStep(User $owner, ?string $reason): string
    {
        $reason = preg_replace(self::ADDRESS, '$1', trim((string) $reason)) ?? '';
        if ('' === $reason) {
            return $this->refusal($owner, 'failed_after_approval');
        }

        return $this->executionGate->refusal('approved_step_failed', $owner->getLocale(), [
            '%reason%' => self::sentence(mb_strimwidth($reason, 0, self::MAX_REASON_LENGTH, '…')),
        ]);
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
     * Posts that the approved step failed, and nothing else: an answer built
     * on the failed step could read as if it had worked. What the other steps
     * wrote stays in the run.
     */
    public function postFailedStep(SavedTask $task, SavedTaskRun $run, string $sentence): void
    {
        $this->post($task, $run, ['content' => self::sentence($sentence)]);
    }

    /**
     * Posts what the steps after a pause produced, unless the chat shows it
     * already: the reply stored at the pause may be the whole answer, for
     * example a draft the approved step only passed on. Text only. A bare
     * media token without its file says nothing in a chat, so it is left out.
     *
     * @param array<string, mixed> $assembled the resumed plan's result
     * @param list<string>         $reports   reports of the run's research steps, which the chat shows on their own
     */
    public function post(SavedTask $task, SavedTaskRun $run, array $assembled, array $reports = []): void
    {
        $content = is_string($assembled['content'] ?? null) ? trim($assembled['content']) : '';
        if ('' === $content || GeneratedMediaTextRenderer::isBareMediaToken($content)) {
            return;
        }
        $question = $this->question($run);
        if (in_array($content, array_map(trim(...), [...$reports, ...$this->repliesTo($question)]), true)) {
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
                ->setTrackingId($question?->getTrackingId() ?? $now)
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

    private static function sentence(string $text): string
    {
        return 1 === preg_match('/[.!?…)]$/u', $text) ? $text : $text.'.';
    }

    private function question(SavedTaskRun $run): ?Message
    {
        $messageId = $run->getMessageId();

        return null !== $messageId ? $this->messages->find($messageId) : null;
    }

    /**
     * What the run has posted so far. All its replies carry the tracking id of
     * its question.
     *
     * @return list<string>
     */
    private function repliesTo(?Message $question): array
    {
        $texts = [];
        foreach (null !== $question ? $this->messages->findByTrackingId($question->getTrackingId()) : [] as $message) {
            if ('OUT' === $message->getDirection() && $message->getChatId() === $question->getChatId()) {
                $texts[] = $message->getText();
            }
        }

        return $texts;
    }
}
