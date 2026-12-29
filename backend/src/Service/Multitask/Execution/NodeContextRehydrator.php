<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Entity\Message;
use App\Entity\SavedTaskRun;
use App\Repository\MessageRepository;
use App\Service\Chat\Shared\SharedChats;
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
        private SharedChats $shared,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification what the caller knows of the run's classification besides its topic
     */
    public function fromRun(SavedTaskRun $run, array $options = [], array $classification = []): NodeContext
    {
        $message = $this->messageOf($run);

        // The steps check the topic the run was sorted into (an MCP step may
        // run only under a topic that allows MCP); the run's message keeps it.
        $topic = $message->getTopic();

        return $this->fromMessage($message, $options, $classification + ('' !== $topic ? ['topic' => $topic] : []));
    }

    /** The message a run's steps were stored under. */
    public function messageOf(SavedTaskRun $run): Message
    {
        $messageId = $run->getMessageId();
        $message = null !== $messageId ? $this->messages->find($messageId) : null;
        if (!$message instanceof Message) {
            throw new \RuntimeException('This run has no saved step results to resume from.');
        }

        return $message;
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
            Message::personOf($message),
            $classification,
            // Asked again: another person may have joined the chat since the plan paused.
            $this->shared->turnOptions($message) + $options,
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
                $result = StepOutput::restore(NodeResult::ok($text, $files), $row['output'] ?? []);
                $context->setResult($nodeId, NodeResult::ok($result->text, $result->files, $result->metadata + $this->doneMetadata($row['capability'], (string) $result->text, $message)));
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
                $context->setResult($nodeId, StepOutput::restore(NodeResult::failed($error ?? 'This step failed'), $row['output'] ?? []));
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
     * A file analysis or a text extraction that read the turn's uploads says
     * so again, or a document step resumed after an approval attaches them a
     * second time. An extraction counts only when the text of every upload is
     * in its stored output, as {@see Runner\ExtractTextRunner} decides.
     *
     * @return array<string, mixed>
     */
    private function doneMetadata(string $capability, string $text, Message $message): array
    {
        $readUploads = match ($capability) {
            Capability::FileAnalysis->value => !$message->getFiles()->isEmpty() || $message->getFile() > 0,
            Capability::ExtractText->value => $this->holdsEveryUpload($text, $message),
            default => false,
        };

        return $readUploads ? [FileAnalysisRunner::META_READ_UPLOADS => true] : [];
    }

    private function holdsEveryUpload(string $text, Message $message): bool
    {
        $uploads = [];
        foreach ($message->getFiles() as $file) {
            $uploads[] = $file->getFileText();
        }
        if ([] === $uploads && $message->getFile() > 0) {
            $uploads[] = (string) $message->getFileText();
        }
        if ([] === $uploads) {
            return false;
        }
        foreach ($uploads as $uploadText) {
            $uploadText = trim($uploadText);
            if ('' === $uploadText || !str_contains($text, $uploadText)) {
                return false;
            }
        }

        return true;
    }
}
