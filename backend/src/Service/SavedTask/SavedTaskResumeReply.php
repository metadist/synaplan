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
use App\Service\Multitask\Execution\HostOnlyAddresses;
use App\Service\Multitask\Execution\NodeStatus;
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

    /** The kind of file each media token stands for. */
    private const TOKEN_FILE = [
        GeneratedMediaTextRenderer::MARKER_IMAGE => 'image',
        GeneratedMediaTextRenderer::MARKER_VIDEO => 'video',
        GeneratedMediaTextRenderer::MARKER_AUDIO => 'audio',
    ];

    public function __construct(
        private ChatRepository $chats,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private SavedTaskResultMail $resultMail,
        private ToolExecutionGate $executionGate,
        private MessageRepository $messages,
        private SavedTaskReplyFiles $files,
        private SavedTaskWording $wording,
    ) {
    }

    /**
     * How a run that went on after its research ended, in the owner's account
     * language; English when the owner is gone.
     */
    public function afterResearch(?User $owner, string $sentence): string
    {
        return $this->wording->say('research.'.$sentence, $owner?->getLocale());
    }

    /**
     * Why an approved step did not run, in the owner's account language. The
     * run and the approval both keep this sentence and show it.
     */
    public function refusal(User $owner, string $key): string
    {
        return $this->executionGate->refusal($key, $owner->getLocale());
    }

    public function missingTool(User $owner, string $tool): string
    {
        return $this->executionGate->refusal('tool_missing', $owner->getLocale(), ['%tool%' => $tool]);
    }

    /**
     * That the approved step was not completed and why, in the owner's account
     * language. The reason is the step's own error.
     */
    public function failedStep(User $owner, ?string $reason): string
    {
        $reason = HostOnlyAddresses::in(trim((string) $reason));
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

        if ('' === $content) {
            return $this->resultMail->deliver($task, $user, $report);
        }
        $metadata = is_array($assembled['metadata'] ?? null) ? $assembled['metadata'] : [];

        return $this->resultMail->deliver($task, $user, $content, RunWebSearch::found($metadata));
    }

    /**
     * Posts why the run ended without the step that waited, and nothing else:
     * an answer built on that step could read as if it had worked. What the
     * other steps wrote stays on their cards.
     */
    public function postFailedStep(SavedTask $task, SavedTaskRun $run, string $sentence): void
    {
        $this->post($task, $run, ['content' => self::sentence($sentence)]);
    }

    /**
     * Posts what the steps after a pause produced, text and files, without
     * what the chat shows already: the reply stored at the pause may be the
     * whole answer, for example a draft the approved step only passed on.
     *
     * @param array<string, mixed> $assembled the resumed plan's result
     * @param list<string>         $reports   reports of the run's research steps, which the chat shows on their own
     */
    public function post(SavedTask $task, SavedTaskRun $run, array $assembled, array $reports = []): void
    {
        try {
            $this->store($task, $this->question($run), $assembled, $reports);
        } catch (\Throwable $e) {
            $this->logger->warning('Saved task result after a pause did not fully reach the chat', [
                'task_id' => $task->getId(),
                'chat_id' => $task->getChatId(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $assembled
     * @param list<string>         $reports
     */
    private function store(SavedTask $task, ?Message $question, array $assembled, array $reports): void
    {
        $replies = $this->repliesTo($question);
        $files = $this->files->unseen(
            $task->getOwnerId(),
            is_array($assembled['files'] ?? null) ? $assembled['files'] : [],
            $replies,
            self::isTheReplyOfThePlan($assembled),
        );
        $content = is_string($assembled['content'] ?? null) ? trim($assembled['content']) : '';
        $shown = [...$reports, ...array_map(static fn (Message $reply): string => $reply->getText(), $replies)];
        // A bare media token without its file says nothing in a chat.
        if (GeneratedMediaTextRenderer::isBareMediaToken($content)
            ? !in_array(self::TOKEN_FILE[$content] ?? '', array_column($files, 'type'), true)
            : in_array($content, array_map(trim(...), $shown), true)) {
            $content = '';
        }
        if ('' === $content && [] === $files) {
            return;
        }
        $chatId = $task->getChatId();
        $chat = null !== $chatId ? $this->chats->find($chatId) : null;
        if (!$chat instanceof Chat || $chat->getUserId() !== $task->getOwnerId()) {
            return;
        }

        $now = time();
        $message = (new Message())
            ->setUserId($task->getOwnerId())
            ->setChat($chat)
            ->setTrackingId($question?->getTrackingId() ?? $now)
            ->setProviderIndex('WEB')
            ->setUnixTimestamp($now)
            ->setDateTime(date('YmdHis', $now))
            ->setMessageType('WEB')
            ->setTopic('CHAT')
            ->setText($content)
            ->setDirection('OUT')
            ->setStatus('complete');
        $this->files->putOn($message, $files[0] ?? null);
        $this->em->persist($message);
        $chat->updateTimestamp();
        $this->em->flush();
        if ([] !== $files) {
            // The rows point at the message, so it needs its id first.
            $this->files->attach($message, $files, is_string($assembled['metadata']['provider'] ?? null) ? $assembled['metadata']['provider'] : null);
            $this->em->flush();
        }
    }

    /**
     * Without a finished reply step the result lists the files of every step,
     * also those a step only fetched to read them.
     *
     * @param array<string, mixed> $assembled
     */
    private static function isTheReplyOfThePlan(array $assembled): bool
    {
        $statuses = is_array($assembled['node_statuses'] ?? null) ? $assembled['node_statuses'] : [];

        return true !== ($assembled['metadata']['multitask']['partial_failure'] ?? false)
            && !in_array(NodeStatus::WaitingApproval->value, $statuses, true);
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
     * @return list<Message>
     */
    private function repliesTo(?Message $question): array
    {
        if (null === $question) {
            return [];
        }

        return array_values(array_filter(
            $this->messages->findByTrackingId($question->getTrackingId()),
            static fn (Message $message): bool => 'OUT' === $message->getDirection() && $message->getChatId() === $question->getChatId(),
        ));
    }
}
