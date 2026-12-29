<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTask;
use App\Repository\SavedTaskRepository;
use Psr\Log\LoggerInterface;

/**
 * Starts the Saved Tasks of a mailbox for one mail.
 *
 * Each task starts on its own. One that refuses (its agent is paused or
 * archived, its account may not run tasks) or breaks is logged with its id
 * and skipped: the tasks after it still run, and the caller goes on with
 * the mail. A throw from here would end the handling of the whole mail
 * before it is marked as read, and the mail would come back on every run.
 */
final readonly class MailTaskStarter
{
    public function __construct(
        private SavedTaskRepository $tasks,
        private SavedTaskRunner $runner,
        private SavedTaskConfig $config,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string                                                  $text the instruction of this run: the mail, or what the operator typed
     * @param array{from: string, subject: string, body: string}|null $mail what each task's filter is matched against; null starts every task of the mailbox
     *
     * @return int how many tasks started
     */
    public function start(int $ownerId, int $accountId, string $text, ?array $mail): int
    {
        if ($accountId < 1 || !$this->config->isEnabled($ownerId)) {
            return 0;
        }
        $started = 0;
        foreach ($this->tasks->findEnabledInboundEmailTasks($ownerId, $accountId) as $task) {
            $id = $task->getId();
            if (null === $id) {
                continue;
            }
            $filter = $task->getTriggerConfig()['filter'] ?? null;
            if (null !== $mail && !InboundEmailFilter::matches(is_array($filter) ? $filter : null, $mail['from'], $mail['subject'], $mail['body'])) {
                continue;
            }
            try {
                $this->runner->run($ownerId, $id, $text, SavedTask::TRIGGER_INBOUND_EMAIL);
                ++$started;
            } catch (SavedTaskDisabledException|SavedTaskNotFoundException $e) {
                $this->logger->info('Mail did not start a Saved Task', ['task_id' => $id, 'mailbox_id' => $accountId, 'reason' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->logger->error('A Saved Task broke when a mail started it', ['task_id' => $id, 'mailbox_id' => $accountId, 'error' => $e->getMessage()]);
            }
        }

        return $started;
    }
}
