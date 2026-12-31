<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTask;
use App\Entity\User;
use App\Repository\AgentRepository;
use App\Service\Email\InternalEmailService;
use Psr\Log\LoggerInterface;

/**
 * The mails a Saved Task sends its owner: the result of a run when the task
 * chose email, whether the run finished at once or after a pause, and the
 * notice that the task paused itself.
 */
final readonly class SavedTaskResultMail
{
    private SavedTaskDelivery $delivery;

    public function __construct(
        private InternalEmailService $mail,
        private LoggerInterface $logger,
        private SavedTaskWording $wording,
        private ?AgentRepository $agents = null,
    ) {
        $this->delivery = new SavedTaskDelivery();
    }

    /**
     * Mails the result when the task chose email. Returns the reason, in the
     * person's account language, when it should have gone out and did not.
     *
     * @param array<string, mixed>|null $searchResults what the run found on the web, for the marks in its text
     */
    public function deliver(SavedTask $task, User $user, string $content, ?array $searchResults = null): ?string
    {
        $content = MailedSources::linked(trim($content), $searchResults);
        if ('' === $content || !$this->delivery->runnerMailsTheReply($task)) {
            return null;
        }
        $address = $this->addressOf($user);
        if (null === $address) {
            return $this->wording->say('mail.no_address', $user->getLocale());
        }
        if (!$user->isEmailVerified()) {
            return $this->wording->say('mail.not_verified', $user->getLocale());
        }

        try {
            $this->mail->sendTaskResultEmail(
                $address,
                $this->sender($task),
                $this->mail->withAutomaticAgentNotice($content, $user->getLocale()),
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Saved task result mail failed', [
                'task_id' => $task->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->wording->say('mail.not_sent', $user->getLocale());
        }

        return null;
    }

    public function pauseNotice(SavedTask $task, User $user, string $reason): void
    {
        $address = $this->addressOf($user);
        if (null === $address) {
            return;
        }

        try {
            $this->mail->sendTaskResultEmail(
                $address,
                $this->wording->say('paused_mail.subject', $user->getLocale(), ['name' => $task->getName()]),
                $this->wording->say('paused_mail.body', $user->getLocale(), ['name' => $task->getName(), 'reason' => $reason]),
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Saved task pause notice failed', [
                'task_id' => $task->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Who the mail is from, which is its subject. The task of an agent is
     * named after what the agent is asked to do, cut short; the person knows
     * the agent by its name.
     */
    private function sender(SavedTask $task): string
    {
        $agentId = (int) ($task->getTriggerConfig()['agentId'] ?? 0);
        $name = $agentId > 0 ? trim((string) $this->agents?->findByIdAndOwner($agentId, $task->getOwnerId())?->getName()) : '';

        return '' !== $name ? $name : $task->getName();
    }

    private function addressOf(User $user): ?string
    {
        $address = trim($user->getMail());

        return '' === $address || str_ends_with(strtolower($address), '@synaplan.local') ? null : $address;
    }
}
