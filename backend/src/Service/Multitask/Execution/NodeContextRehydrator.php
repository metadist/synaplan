<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Entity\Message;
use App\Entity\SavedTaskRun;
use App\Repository\MessageRepository;
use App\Service\Multitask\Execution\Runner\FileAnalysisRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\TaskPlanStore;

/**
 * Rebuilds a {@see NodeContext} from persisted BMESSAGE_TASKS rows so a
 * resume is a fresh job, not an in-memory suspension.
 */
final readonly class NodeContextRehydrator
{
    public function __construct(
        private TaskPlanStore $planStore,
        private MessageRepository $messages,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function fromRun(SavedTaskRun $run, array $options = []): NodeContext
    {
        $messageId = $run->getMessageId();
        if (null === $messageId) {
            throw new \RuntimeException('This run has no saved step results to resume from.');
        }
        $message = $this->messages->find($messageId);
        if (!$message instanceof Message) {
            throw new \RuntimeException('This run has no saved step results to resume from.');
        }

        // The steps check the topic the run was sorted into (an MCP step may
        // run only under a topic that allows MCP); the run's message keeps it.
        $topic = $message->getTopic();

        return $this->fromMessage($message, $options, '' !== $topic ? ['topic' => $topic] : []);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     * @param list<string>         $planCapabilities
     */
    public function fromMessage(Message $message, array $options = [], array $classification = [], array $planCapabilities = []): NodeContext
    {
        $messageId = $message->getId();
        if (null === $messageId) {
            throw new \RuntimeException('This message has no saved step results to resume from.');
        }

        $context = new NodeContext(
            $message,
            [],
            $message->getUserId(),
            $classification,
            $options,
            $planCapabilities,
        );

        foreach ($this->planStore->loadRows($messageId) as $row) {
            $nodeId = $row['nodeId'];
            $status = $row['status'];
            $text = $row['text'];
            $error = $row['error'];
            if ('done' === $status) {
                $files = [];
                $url = $row['url'] ?? null;
                if (is_string($url) && '' !== $url) {
                    $files[] = [
                        'path' => $url,
                        'type' => is_string($row['type'] ?? null) && '' !== $row['type'] ? $row['type'] : 'file',
                    ];
                }
                $context->setResult($nodeId, NodeResult::ok($text, $files, $this->doneMetadata($row['capability'], $message)));
                continue;
            }
            if ('running' === $status) {
                $meta = [];
                $jobKey = $row['jobKey'] ?? null;
                if (is_string($jobKey) && '' !== $jobKey) {
                    $meta['media_job'] = ['job_id' => $jobKey, 'state' => 'running'];
                }
                $context->setResult($nodeId, NodeResult::running($meta));
                continue;
            }
            if ('failed' === $status) {
                $context->setResult($nodeId, NodeResult::failed($error ?? 'This step failed'));
                continue;
            }
            if ('skipped' === $status) {
                $context->setResult($nodeId, NodeResult::skipped($error ?? 'Skipped'));
                continue;
            }
            if ('waiting_approval' === $status) {
                $context->setResult($nodeId, NodeResult::waitingApproval(0));
            }
        }

        return $context;
    }

    /**
     * A file analysis that read the turn's uploads says so again, or a
     * document step resumed after an approval attaches them a second time.
     *
     * @return array<string, mixed>
     */
    private function doneMetadata(string $capability, Message $message): array
    {
        $readUploads = Capability::FileAnalysis->value === $capability
            && (!$message->getFiles()->isEmpty() || $message->getFile() > 0);

        return $readUploads ? [FileAnalysisRunner::META_READ_UPLOADS => true] : [];
    }
}
