<?php

declare(strict_types=1);

namespace App\Service\Multitask\Plan;

use App\Entity\Message;
use App\Service\Message\Classification\AttachedDocumentRequest;

/**
 * Sends an attached-document rebuild to `document_generation`.
 *
 * The planner treats "straighten, white background" as an image edit and
 * "extract the text into a PDF" as file work. An image model cannot write a
 * PDF, and the file-work sandbox cannot typeset one. A chart, stamp, or an
 * explicit script that does not ask to rebuild the form stays where it is.
 */
final class AttachedDocumentPlan
{
    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function adjust(array $payload, Message $message): array
    {
        $text = (string) $message->getText();
        if (!AttachedDocumentRequest::rewrites($message, $text)) {
            return $payload;
        }
        $tasks = $payload['tasks'] ?? null;
        if (!is_array($tasks)) {
            return $payload;
        }

        $hasDocumentNode = $this->hasCapability($tasks, 'document_generation');
        $changed = false;
        foreach ($tasks as $i => $task) {
            if (!is_array($task) || !$this->shouldRewrite($task, $text, $hasDocumentNode)) {
                continue;
            }
            $inputs = is_array($task['inputs'] ?? null) ? $task['inputs'] : [];
            if (!isset($inputs['prompt']) || !is_string($inputs['prompt']) || '' === trim($inputs['prompt'])) {
                $inputs['prompt'] = $text;
            }
            $tasks[$i]['capability'] = 'document_generation';
            $tasks[$i]['inputs'] = $inputs;
            $tasks[$i]['params'] = [];
            $changed = true;
        }
        if (!$changed) {
            return $payload;
        }
        $payload['tasks'] = $tasks;

        return $payload;
    }

    /**
     * @param array<mixed> $task
     */
    private function shouldRewrite(array $task, string $text, bool $hasDocumentNode): bool
    {
        $capability = (string) ($task['capability'] ?? '');
        if ('image_generation' === $capability && $hasDocumentNode) {
            return false;
        }
        if (!in_array($capability, ['image_generation', 'code_run', 'document_export'], true)) {
            return false;
        }

        return 'code_run' !== $capability || !AttachedDocumentRequest::keepsCodeRun($text);
    }

    /**
     * @param list<mixed> $tasks
     */
    private function hasCapability(array $tasks, string $capability): bool
    {
        foreach ($tasks as $task) {
            if (is_array($task) && $capability === ($task['capability'] ?? '')) {
                return true;
            }
        }

        return false;
    }
}
